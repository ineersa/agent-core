<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Session;

use Ineersa\AgentCore\Application\Handler\CommandMailboxCoordinationFactory;
use Ineersa\AgentCore\Application\Pipeline\ApplyCommandHandler;
use Ineersa\AgentCore\Application\Pipeline\CommandMailboxPolicy;
use Ineersa\AgentCore\Application\Pipeline\HandlerResult;
use Ineersa\AgentCore\Application\Pipeline\PendingTransitionRecovery;
use Ineersa\AgentCore\Application\Pipeline\RunCommit;
use Ineersa\AgentCore\Contract\ActiveRunContextInterface;
use Ineersa\AgentCore\Contract\ApplicationDbTransactionInterface;
use Ineersa\AgentCore\Contract\CommandStoreInterface;
use Ineersa\AgentCore\Contract\Exception\RunContextNotLoadedException;
use Ineersa\AgentCore\Contract\PreparedTransitionEventStoreInterface;
use Ineersa\AgentCore\Domain\Command\PendingCommand;
use Ineersa\AgentCore\Domain\Coordination\MarkCommandAppliedDTO;
use Ineersa\AgentCore\Domain\Event\EventFactory;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Domain\Message\ApplyCommand;
use Ineersa\AgentCore\Domain\Run\RunState;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\AgentCore\Tests\Support\PreparedEventStoreSeeder;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Process\Process;

final class PendingTransitionRecoveryTest extends IsolatedKernelTestCase
{
    /** Process exit is required to prove SQLite rollback and restart outside DAMA. */
    #[TestWith(['before-commit'])]
    #[TestWith(['committed'])]
    #[TestWith(['partial'])]
    #[TestWith(['published'])]
    public function testRestartAtCommitBoundaries(string $phase): void
    {
        $dir = TestDirectoryIsolation::createProjectTempDir('append-process');
        try {
            $this->assertSame($dir, realpath($dir));
            TestDirectoryIsolation::createHatfieldTree($dir, withSessions: true);
            $invoke = function (string $phase, ?string $run = null) use ($dir): string {
                $process = new Process([\PHP_BINARY, __DIR__.'/Support/InterruptTransition.php', $phase, ...(null === $run ? [] : [$run])], $dir, [
                    'HATFIELD_SESSION_ID' => false, 'HATFIELD_CWD' => $dir, 'APP_ENV' => 'test', 'APP_DEBUG' => '0',
                    'HATFIELD_CONTROLLER_TEST_DATABASE_PATH' => $dir.'/state.sqlite',
                ], timeout: 8.0);
                $this->assertSame('recover' === $phase ? 0 : 77, $process->run(), $process->getOutput().$process->getErrorOutput());

                return $process->getOutput();
            };
            $run = $invoke($phase);
            $this->assertMatchesRegularExpression('/^[0-9]+$/D', $run);
            $path = $dir.'/.hatfield/sessions/'.$run.'/events.jsonl';
            $this->assertSame($path, realpath($path));
            if ('before-commit' === $phase) {
                $this->assertSame([null, null, true, null, 0], json_decode($invoke('recover', $run), true, flags: \JSON_THROW_ON_ERROR));
                $this->assertFileDoesNotExist($path.'.append.pending.json');
                $this->assertSame('', file_get_contents($path));
                $invoke('retry', $run);
            }
            $published = 'published' === $phase;
            $bytes = file_get_contents($published ? $path : $path.'.append.staged');
            $last = 'before-commit' === $phase ? 4 : 2;
            if (!$published) {
                $this->assertSame('partial' === $phase ? substr($bytes, 0, 31) : '', file_get_contents($path));
                $manifest = json_decode(file_get_contents($path.'.append.pending.json'), true, flags: \JSON_THROW_ON_ERROR);
                $this->assertSame([$last - 1, $last], $manifest['sequences']);
                $invoke('interrupt-recovery', $run);
                $this->assertSame($bytes, file_get_contents($path));
                $this->assertFileExists($path.'.append.pending.json');
            }
            [$before, $after, $queued, $decision, $sent] = json_decode($invoke('recover', $run), true, flags: \JSON_THROW_ON_ERROR);
            $this->assertSame([$published ? $last : null, $last, false, 0], [$before, $after, $queued, $sent]);
            $this->assertNotNull($decision);
            if (!$published) {
                $this->assertSame($manifest['identity'], $decision);
            }
            $this->assertSame($bytes, file_get_contents($path));
            $this->assertFileDoesNotExist($path.'.append.pending.json');
            $this->assertFileDoesNotExist($path.'.append.staged');
        } finally {
            TestDirectoryIsolation::removeDirectory($dir);
        }
    }

    public function testMailboxPreparationAndRecoveryPreserveOnePendingCommand(): void
    {
        $container = self::getContainer();
        $run = $container->get(HatfieldSessionStore::class)->createSession('mailbox recovery');
        $commands = $container->get(CommandStoreInterface::class);
        $handler = $container->get(ApplyCommandHandler::class);
        $message = new ApplyCommand($run, 1, 'input', 1, 'original-mailbox-command', 'follow_up', ['message' => ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'original input']]]]);
        $state = new RunState(runId: $run, status: RunStatus::Running, turnNo: 1);
        $result = $handler->handle($message, $state);
        $this->assertFalse($commands->has($run, $message->idempotencyKey()), 'Failure before intent must not reserve or consume the source command.');
        $this->assertSame([], $commands->pending($run));
        $retry = $handler->handle($message, $state);
        $this->assertEquals($result->postCommitActions, $retry->postCommitActions);
        $store = $container->get(PreparedTransitionEventStoreInterface::class);
        $store->appendTransition($result->events, 0);
        $this->assertFalse($commands->has($run, $message->idempotencyKey()));
        $recovery = $container->get(PendingTransitionRecovery::class);
        $recovery->recover($run);
        $this->assertNull($store->latestSequenceFor($run));
        $this->assertFalse($commands->has($run, $message->idempotencyKey()));
        PreparedEventStoreSeeder::commitBeforePublication($container, $run, 0, $retry->events, $retry->postCommitActions);
        $recovery->recover($run);
        $this->assertNull($store->verifiedPendingTransition($run));
        $pending = $commands->pending($run);
        $this->assertCount(1, $pending);
        $this->assertSame($message->idempotencyKey(), $pending[0]->idempotencyKey);
        $this->assertSame($message->payload, $pending[0]->payload);
        $this->assertSame(2, $store->latestSequenceFor($run));
        $recovery->recover($run);
        $this->assertEquals($pending, $commands->pending($run));
    }

    public function testUnsupportedActionIsRejectedBeforeAnyMailboxFinalization(): void
    {
        $container = self::getContainer();
        $run = $container->get(HatfieldSessionStore::class)->createSession('unsupported coordination');
        $commands = $container->get(CommandStoreInterface::class);
        $store = $container->get(PreparedTransitionEventStoreInterface::class);
        $state = RunState::queued($run);
        $container->get(ActiveRunContextInterface::class)->loadRecovered($state);
        $commands->enqueue(new PendingCommand($run, 'steer', 'must-not-apply', []));
        try {
            $container->get(RunCommit::class)->commit($state, $state, [], postCommitActions: [new MarkCommandAppliedDTO($run, 'must-not-apply'), new \stdClass()]);
            $this->fail('Unsupported work must not finalize.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Owner transition requires coordination recovery for unsupported action.', $exception->getMessage());
        }
        $this->assertTrue($commands->has($run, 'must-not-apply'));
        $this->assertNull($store->verifiedPendingTransition($run));
    }

    public function testDatabaseReadFailureRetainsStageAndWarmRecoveryReleasesRegistry(): void
    {
        $container = self::getContainer();
        $run = $container->get(HatfieldSessionStore::class)->createSession('warm registry invalidation');
        $store = $container->get(PreparedTransitionEventStoreInterface::class);
        $registry = $container->get(ActiveRunContextInterface::class);
        $registry->loadRecovered(RunState::queued($run));
        PreparedEventStoreSeeder::commitBeforePublication($container, $run, 0, [new RunEvent($run, 0, 0, 'run_started', [])]);
        $transactions = $this->createStub(ApplicationDbTransactionInterface::class);
        $transactions->method('committedTransition')->willThrowException(new \RuntimeException('Database unavailable'));
        try {
            (new PendingTransitionRecovery($store, $registry, $transactions))->recover($run);
            $this->fail('Read errors are not rollback decisions.');
        } catch (\RuntimeException $error) {
            $this->assertSame('Database unavailable', $error->getMessage());
        }
        $this->assertNotNull($store->verifiedPendingTransition($run));
        $this->assertNull($store->latestSequenceFor($run));
        $container->get(PendingTransitionRecovery::class)->recover($run);
        $this->assertSame(1, $store->latestSequenceFor($run));
        $this->expectException(RunContextNotLoadedException::class);
        $registry->requireLoaded($run);
    }

    public static function mailboxDecisions(): iterable
    {
        yield 'applied' => [false];
        yield 'rejected' => [true];
    }

    #[DataProvider('mailboxDecisions')]
    public function testInterruptedMailboxDrainRetainsFifoCutoffAndFinishesDecisions(bool $rejected): void
    {
        $container = self::getContainer();
        $run = $container->get(HatfieldSessionStore::class)->createSession('mailbox drain recovery');
        $commands = $container->get(CommandStoreInterface::class);
        $payload = $rejected ? [] : ['message' => ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'queued input']]]];
        $commands->enqueue(new PendingCommand($run, 'steer', 'first', $payload));
        $commands->enqueue(new PendingCommand($run, 'steer', 'second', $payload));
        $state = new RunState(runId: $run, status: RunStatus::Running, turnNo: 1);
        $prepared = $container->get(CommandMailboxPolicy::class)->applyPendingTurnStartCommands($state);
        $this->assertSame(['first', 'second'], array_column($commands->pending($run), 'idempotencyKey'));
        $events = $container->get(EventFactory::class)->eventsFromSpecs($run, 1, 1, $prepared->eventSpecs);
        $decision = CommandMailboxCoordinationFactory::finalize(new HandlerResult(events: $events));
        $this->assertSame(['first', 'second'], array_map(static fn ($event): string => $event->payload['idempotency_key'], $events));
        $store = $container->get(PreparedTransitionEventStoreInterface::class);
        PreparedEventStoreSeeder::commitBeforePublication($container, $run, 0, $events, $decision->postCommitActions);
        $this->assertSame([], $commands->pending($run));
        // This later enqueue is outside the captured cutoff and must survive recovery.
        $commands->enqueue(new PendingCommand($run, 'steer', 'later', $payload));
        $recovery = $container->get(PendingTransitionRecovery::class);
        $recovery->recover($run);
        $this->assertSame(['later'], array_column($commands->pending($run), 'idempotencyKey'));
        $this->assertFalse($commands->has($run, 'first'));
        $this->assertFalse($commands->has($run, 'second'));
        $this->assertNull($store->verifiedPendingTransition($run));
        $this->assertSame(2, $store->latestSequenceFor($run));
        $recovery->recover($run);
        $this->assertSame(['later'], array_column($commands->pending($run), 'idempotencyKey'));
    }
}
