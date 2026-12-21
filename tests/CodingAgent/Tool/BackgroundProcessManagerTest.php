<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Tool;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DbalException;
use Doctrine\ORM\EntityManagerInterface;
use Ineersa\AgentCore\Application\Tool\StackToolExecutionContextAccessor;
use Ineersa\AgentCore\Application\Tool\ToolContext;
use Ineersa\AgentCore\Contract\Hook\CancellationTokenInterface;
use Ineersa\AgentCore\Contract\Hook\NullCancellationToken;
use Ineersa\AgentCore\Contract\Tool\ToolPayloadStoreInterface;
use Ineersa\AgentCore\Domain\Tool\ToolResult;
use Ineersa\CodingAgent\Agent\Artifact\AgentChildRunDirectory;
use Ineersa\CodingAgent\Config\BackgroundProcessConfig;
use Ineersa\CodingAgent\Config\BashToolConfig;
use Ineersa\CodingAgent\Kernel;
use Ineersa\CodingAgent\Repository\RunOperationalProjectionRepository;
use Ineersa\CodingAgent\Runtime\Controller\BackgroundProcessCompletionPoller;
use Ineersa\CodingAgent\Runtime\Controller\BackgroundProcessControllerSessionLifecycleListener;
use Ineersa\CodingAgent\Runtime\Controller\RuntimeEventEmitter;
use Ineersa\CodingAgent\Runtime\Stream\NativeExecutionObservationPublisher;
use Ineersa\CodingAgent\Session\Event\ControllerSessionShutdownEvent;
use Ineersa\CodingAgent\Session\Event\ControllerSessionStartingEvent;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Session\SessionScratchDirectory;
use Ineersa\CodingAgent\Tests\Support\BackgroundProcessFixture;
use Ineersa\CodingAgent\Tests\Support\RecordingRuntimeEventSink;
use Ineersa\CodingAgent\Tests\Support\SqlLoggingKernel;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\CodingAgent\Tests\Support\TestProcessRuntime;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use Ineersa\CodingAgent\Tool\Arguments\BashArgumentsDTO;
use Ineersa\CodingAgent\Tool\BackgroundProcess\ProcessLifecycle;
use Ineersa\CodingAgent\Tool\BackgroundProcess\ProcessStore;
use Ineersa\CodingAgent\Tool\BackgroundProcessManager;
use Ineersa\CodingAgent\Tool\BashTool;
use Ineersa\CodingAgent\Tool\Cli\HatfieldCliClient;
use Ineersa\CodingAgent\Tool\OutputCap;
use Ineersa\CodingAgent\Tool\ToolRuntime;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;

/** Native execution/replay proofs. Socket barriers hold commands without scheduling races. */
final class BackgroundProcessManagerTest extends IsolatedKernelTestCase
{
    private string $directory;
    private string $runId;
    private ProcessStore $store;
    private BackgroundProcessManager $manager;
    private RecordingRuntimeEventSink $sink;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = TestDirectoryIsolation::createProjectTempDir('bash-native-replay');
        $this->assertSame($this->directory, realpath($this->directory));
        $this->runId = self::getContainer()->get(HatfieldSessionStore::class)->createSession('native replay');
        $container = self::getContainer();
        // Observations as a consumer worker publishes them: no open controller, the stdout gate on.
        $this->sink = new RecordingRuntimeEventSink();
        $this->store = new ProcessStore($container->get(EntityManagerInterface::class), new NativeExecutionObservationPublisher(
            $this->sink,
            true,
            $container->get(RuntimeEventEmitter::class),
            new NullLogger(),
            $container->get(HatfieldSessionStore::class),
            $container->get(RunOperationalProjectionRepository::class),
            $container->get(AgentChildRunDirectory::class),
        ));
        $this->manager = $this->newManager();
    }

    protected function tearDown(): void
    {
        // Stops go through the production grace (the config default): stopByRecordId() then returns
        // only once the wrapper's own exit marker or death has settled the row, which the zero-grace
        // managers this class tests do not wait for.
        $stopper = $this->newManager(config: new BackgroundProcessConfig(storageDir: $this->directory.'/bg'));
        foreach ($this->store->sessionSnapshots($this->runId) as $record) {
            $stopper->stopByRecordId($record->id, $this->runId);
            $this->assertTrue($stopper->cleanupFinishedRecord($record->id, $this->runId));
        }
        $this->manager->cleanupSessionSidecars([$this->runId]);
        TestDirectoryIsolation::removeDirectory($this->directory);
        parent::tearDown();
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testNativeBackgroundAcceptanceEmitsOnceAndNotAtLaunch(bool $initiallyBackgrounded): void
    {
        [$server, $command] = $this->blockedCommand();
        $peer = null;
        try {
            $sink = $this->sink;
            $launch = $this->manager->start($command, $this->runId, 'job', backgroundRequested: $initiallyBackgrounded, invocationKey: 'job');
            $peer = stream_socket_accept($server, 2);
            $this->assertIsResource($peer);
            $this->assertSame([], iterator_to_array($sink->drain($this->runId)));
            if (!$initiallyBackgrounded) {
                $this->assertTrue($this->manager->requestBackground($this->runId, $this->store->sessionSnapshots($this->runId)[0]->id, 'job'));
                $this->assertSame([], iterator_to_array($sink->drain($this->runId)));
            }
            $candidate = $this->manager->resolveBackgroundAcceptance($launch->statusPath, $this->runId);
            $this->assertNotNull($candidate);
            $this->assertTrue($this->manager->acceptResolvedBackground($candidate));
            $this->assertTrue($this->manager->acceptResolvedBackground($candidate));
            $events = iterator_to_array($sink->drain($this->runId));
            $this->assertCount(1, $events);
            $this->assertSame('background_job.started', $events[0]->type);
            $this->assertSame(0, $events[0]->seq);
            $this->assertSame(['job_id' => 'bash:'.$this->store->sessionSnapshots($this->runId)[0]->id, 'owner_run_id' => $this->runId], $events[0]->payload);
        } finally {
            if (\is_resource($peer)) {
                fclose($peer);
            }
            fclose($server);
        }
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testNativePollingRetainsIdentityButRefreshesAcceptance(bool $persisted): void
    {
        [$server, $command] = $this->blockedCommand();
        $peer = null;
        $launch = null;
        try {
            $launch = $this->manager->start($command, $this->runId, $persisted ? 'poll' : null, invocationKey: $persisted ? 'poll' : null);
            $peer = stream_socket_accept($server, 2);
            $this->assertIsResource($peer);
            $sql = self::getContainer()->get('test.sql_logger');
            $sql->records = [];
            for ($i = 0; $i < 8; ++$i) {
                $this->assertFalse($this->manager->observeNativeByStatusPath($launch->statusPath, $this->runId)?->accepted);
            }
            $queries = array_column(array_column($sql->records, 'context'), 'sql');
            $this->assertCount($persisted ? 8 : 0, $queries);
            foreach ($queries as $query) {
                $this->assertStringContainsString('WHERE id =', $query);
                $this->assertStringNotContainsString('status_path =', $query);
            }
            if ($persisted) {
                $record = $this->store->sessionSnapshots($this->runId)[0];
                $sql->records = [];
                $this->manager->refreshRecords([$record]);
                $selects = array_filter($sql->records, static fn (array $entry): bool => str_starts_with($entry['context']['sql'] ?? '', 'SELECT'));
                $this->assertCount(2, $selects, 'Observe and supervision read current state without a discarded final snapshot.');
                $this->assertTrue($this->store->acceptLocal($record->id, $this->runId));
                $this->assertTrue($this->manager->observeNativeByStatusPath($launch->statusPath, $this->runId)?->accepted);
            }
        } finally {
            if (null !== $launch) {
                $this->manager->releaseNativeInvocation($launch->statusPath);
            }
            if (\is_resource($peer)) {
                fclose($peer);
            }
            fclose($server);
        }
    }

    public function testOrdinaryOutputAndCompletedIntentReplay(): void
    {
        $marker = $this->directory.'/execution-count';
        $command = 'printf x >> '.escapeshellarg($marker).'; printf ordinary-output';
        $this->assertSame('ordinary-output', $this->invoke($this->manager, $command)->structuredContent['output']);
        $listener = $this->sessionListener();
        $listener->onSessionShutdown(new ControllerSessionShutdownEvent($this->runId));
        $listener->onSessionStarting(new ControllerSessionStartingEvent($this->runId));
        $this->assertSame('ordinary-output', $this->invoke($this->newManager(), $command)->structuredContent['output']);
        $this->assertSame('x', file_get_contents($marker));
        $records = $this->store->sessionSnapshots($this->runId);
        $this->assertCount(1, $records);
        $this->assertSame(0, $records[0]->exitCode);
        $this->assertFileExists($records[0]->logPath);
        $this->assertFileExists($records[0]->statusPath);
        // A crash before the SQL insert must retain the same native evidence too.
        $this->assertTrue(BackgroundProcessFixture::delete(self::getContainer(), $records[0]->id));
        $listener->onSessionShutdown(new ControllerSessionShutdownEvent($this->runId));
        $listener->onSessionStarting(new ControllerSessionStartingEvent($this->runId));
        $this->assertSame('ordinary-output', $this->invoke($this->newManager(), $command)->structuredContent['output']);
        $this->assertSame('x', file_get_contents($marker));

        $listener->onSessionShutdown(new ControllerSessionShutdownEvent($this->runId, permanentDeletion: true));
        $this->assertSame([], $this->store->sessionSnapshots($this->runId));
        $this->assertFileDoesNotExist($records[0]->logPath);
        $this->assertFileDoesNotExist($records[0]->statusPath);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testRunningIntentReattachesWithoutSecondLaunch(bool $aliasedDirectory): void
    {
        [$server, $command, $marker] = $this->blockedCommand();
        $peer = null;
        try {
            $deadline = hrtime(true) + 30_000_000_000;
            $first = $this->manager->start($command, $this->runId, 'call', $deadline, invocationKey: 'same-intent');
            $this->assertSame($deadline, $first->deadlineNanoseconds, 'Fresh launch retains the exact supplied deadline.');
            $peer = stream_socket_accept($server, 2);
            $this->assertIsResource($peer, 'The child connects after recording its launch.');
            $other = $this->newManager(storageDir: $aliasedDirectory ? $this->directory.'/./bg' : null);
            $second = $other->start($command, $this->runId, 'call', hrtime(true) + 60_000_000_000, invocationKey: 'same-intent');
            $this->assertSame($first->pid, $second->pid);
            $this->assertSame(ProcessLifecycle::canonicalSidecarPath($first->statusPath), ProcessLifecycle::canonicalSidecarPath($second->statusPath));
            $this->assertSame($first->deadlineNanoseconds, $second->deadlineNanoseconds);
            $this->assertSame('x', file_get_contents($marker));
            $this->assertCount(1, $this->store->sessionSnapshots($this->runId));
            $this->assertSame(1, $other->shutdownCleanup());
        } finally {
            if (\is_resource($peer)) {
                fclose($peer);
            }
            fclose($server);
        }
    }

    public function testBackgroundAcknowledgmentIsDurableWithoutOwnerReceipt(): void
    {
        [$server, $command, $marker] = $this->blockedCommand();
        $peer = null;
        try {
            $acknowledgment = $this->invoke($this->manager, $command, true);
            $peer = stream_socket_accept($server, 2);
            $this->assertIsResource($peer);
            $this->assertSame('backgrounded', $acknowledgment->structuredContent['state']);
            $records = $this->store->backgroundSnapshots($this->runId);
            $this->assertCount(1, $records, 'No owner bus or receipt is involved.');
            $this->assertNotNull($records[0]->backgroundedAt);
            $this->assertSame(0, $this->manager->shutdownCleanup());
            $other = $this->newManager();
            $this->assertSame($acknowledgment->structuredContent, $this->invoke($other, $command, true)->structuredContent);
            $this->assertSame(0, $other->shutdownCleanup(), 'Replayed acceptance never takes foreground ownership.');
            $this->assertSame('x', file_get_contents($marker));
            $this->sessionListener()->onSessionShutdown(new ControllerSessionShutdownEvent($this->runId));
            $stopped = $this->store->sessionSnapshots($this->runId);
            $this->assertCount(1, $stopped);
            $this->assertNotNull($stopped[0]->finishedAt);
            $this->assertFileExists($stopped[0]->logPath);
            $this->assertFileExists($stopped[0]->statusPath);
        } finally {
            if (\is_resource($peer)) {
                fclose($peer);
            }
            fclose($server);
        }
    }

    public function testLaunchWithoutSqlRowIsRecoveredFromItsNativeClaim(): void
    {
        [$server, $command, $marker] = $this->blockedCommand();
        $peer = null;
        try {
            $first = $this->manager->start($command, $this->runId, 'call', hrtime(true) + 30_000_000_000, invocationKey: 'same-intent');
            $peer = stream_socket_accept($server, 2);
            $this->assertIsResource($peer);
            $id = $this->store->recordIdForStatusPath($first->statusPath, $this->runId);
            $this->assertNotNull($id);
            $this->assertTrue(BackgroundProcessFixture::delete(self::getContainer(), $id));
            $other = $this->newManager();
            $recovered = $other->start($command, $this->runId, 'call', hrtime(true) + 30_000_000_000, invocationKey: 'same-intent');
            $this->assertSame($first->pid, $recovered->pid);
            $this->assertSame('x', file_get_contents($marker));
            $records = $this->store->sessionSnapshots($this->runId);
            $this->assertCount(1, $records);
            $this->assertSame(filemtime(substr($first->statusPath, 0, -7).'.pid'), $records[0]->startedAt?->getTimestamp());
            $other->shutdownCleanup();
        } finally {
            if (\is_resource($peer)) {
                fclose($peer);
            }
            fclose($server);
        }
    }

    #[TestWith(['cancel'])]
    #[TestWith(['timeout'])]
    #[TestWith(['release'])]
    #[TestWith(['reap'])]
    #[TestWith(['observe'])]
    public function testOverlappingDeliveryPreservesOtherDeliveryAcceptance(string $mode): void
    {
        [$server, $command, $marker] = $this->blockedCommand();
        $peer = null;
        $other = $this->newManager();
        $key = json_encode([1, 'step', 'call'], \JSON_THROW_ON_ERROR);
        try {
            $first = $this->manager->start($command, $this->runId, 'call', hrtime(true) - 1, invocationKey: $key);
            $peer = stream_socket_accept($server, 2);
            $this->assertIsResource($peer);
            $second = $other->start($command, $this->runId, 'call', invocationKey: $key);
            $this->assertSame($first->pid, $second->pid);
            $accept = function () use ($first): void {
                $candidate = $this->manager->resolveBackgroundAcceptance($first->statusPath, $this->runId);
                $this->assertNotNull($candidate);
                $this->assertTrue($this->manager->acceptResolvedBackground($candidate));
            };
            if (\in_array($mode, ['cancel', 'timeout'], true)) {
                $token = $this->createStub(CancellationTokenInterface::class);
                // Acceptance happens after the second delivery's observation but
                // before its foreground cancellation/timeout decision.
                $checks = 0;
                $token->method('isCancellationRequested')->willReturnCallback(static function () use ($accept, $mode, &$checks): bool {
                    if (1 === ++$checks) {
                        return false; // ToolRuntime's pre-start checkpoint.
                    }
                    $accept();

                    return 'cancel' === $mode;
                });
                $accessor = new StackToolExecutionContextAccessor();
                $tool = new BashTool($other, $accessor, new ToolRuntime($accessor), new NullLogger(), self::getContainer()->get(ToolPayloadStoreInterface::class), self::getContainer()->get(OutputCap::class), self::getContainer()->get(SessionScratchDirectory::class), self::getContainer()->get(HatfieldCliClient::class), new BashToolConfig());
                $ack = $accessor->with(new ToolContext($this->runId, 1, 'call', 'bash', $token, 30, stepId: 'step'), static fn () => $tool(new BashArgumentsDTO(command: $command)));
                $this->assertSame(['state' => 'backgrounded', 'pid' => $first->pid], $ack->structuredContent);
            } else {
                $accept();
                if ('release' === $mode) {
                    $other->releaseNativeInvocation($second->statusPath);
                } elseif ('reap' === $mode) {
                    $this->assertSame(0, $other->shutdownCleanup());
                } else {
                    $this->assertTrue($other->observeNativeByStatusPath($second->statusPath, $this->runId)?->accepted);
                }
            }
            $this->assertSame(0, $other->shutdownCleanup());
            $this->assertSame('x', file_get_contents($marker));
            $record = $this->manager->findByStatusPath($first->statusPath, $this->runId);
            $this->assertNotNull($record);
            $this->assertNotNull($record->backgroundedAt);
            $this->assertNull($record->finishedAt);
            $this->manager->stopByRecordId($record->id, $this->runId);
            $this->assertNotNull($this->manager->findByRecordId($record->id, $this->runId)?->finishedAt);
        } finally {
            if (\is_resource($peer)) {
                fclose($peer);
            }
            fclose($server);
            $other->shutdownCleanup();
            $this->manager->shutdownCleanup();
        }
    }

    public function testForegroundStopPreventsStaleCandidateAcceptance(): void
    {
        [$server, $command] = $this->blockedCommand();
        $peer = null;
        $other = $this->newManager();
        try {
            $first = $this->manager->start($command, $this->runId, 'call', invocationKey: 'stop-first');
            $peer = stream_socket_accept($server, 2);
            $this->assertIsResource($peer);
            $other->start($command, $this->runId, 'call', invocationKey: 'stop-first');
            $candidate = $this->manager->resolveBackgroundAcceptance($first->statusPath, $this->runId);
            $this->assertNotNull($candidate);
            $cancel = $this->createStub(CancellationTokenInterface::class);
            $cancel->method('isCancellationRequested')->willReturn(true);
            $this->assertFalse($this->manager->acceptResolvedBackground($candidate, $cancel));
            $this->assertTrue($other->stopForegroundByStatusPath($first->statusPath, $this->runId));
            $this->assertFalse($this->manager->acceptResolvedBackground($candidate));
            $this->assertNull($this->manager->findByStatusPath($first->statusPath, $this->runId)?->backgroundedAt);
        } finally {
            if (\is_resource($peer)) {
                fclose($peer);
            }
            fclose($server);
            $other->shutdownCleanup();
            $this->manager->shutdownCleanup();
        }
    }

    public function testSessionSweepFindsNestedLaunchWithoutOriginalManager(): void
    {
        [$server, $command] = $this->blockedCommand();
        $peers = [];
        $foreign = 'other-session';
        $child = 'owned-child';
        try {
            $local = $this->manager->start($command, $this->runId);
            $peers[] = stream_socket_accept($server, 2);
            $this->assertIsResource($peers[0]);
            $other = $this->manager->start($command, $foreign);
            $peers[] = stream_socket_accept($server, 2);
            $this->assertIsResource($peers[1]);
            $nested = $this->manager->start($command, $child);
            $peers[] = stream_socket_accept($server, 2);
            $this->assertIsResource($peers[2]);
            $this->assertSame([], $this->store->sessionSnapshots($this->runId));
            $this->assertSame([], $this->store->sessionSnapshots($foreign));
            $sweeper = $this->newManager();
            $this->assertSame(0, $sweeper->cleanupSessionSidecars([$this->runId, $child]));
            // Zero grace can return after signaling but before either wrapper exits.
            // A synthetic stop marker is not a terminal native observation.
            $deadline = hrtime(true) + 2_000_000_000;
            foreach ([[$local, $this->runId], [$nested, $child]] as [$owned, $sessionId]) {
                do {
                    $observation = $this->manager->observeNativeByStatusPath($owned->statusPath, $sessionId);
                    $this->assertNotNull($observation);
                    if (null !== $observation->finishedAt) {
                        break;
                    }
                    \Amp\delay(0.01);
                } while (hrtime(true) < $deadline);
                $this->assertNotNull($observation->finishedAt, 'Owned wrapper did not exit: '.$owned->pid);
            }
            $foreignObservation = $this->manager->observeNativeByStatusPath($other->statusPath, $foreign);
            $this->assertNotNull($foreignObservation);
            $this->assertNull($foreignObservation->finishedAt);
            $this->manager->releaseNativeInvocation($local->statusPath);
            $this->assertFileDoesNotExist($local->statusPath);
        } finally {
            foreach ($peers as $peer) {
                if (\is_resource($peer)) {
                    fclose($peer);
                }
            }
            fclose($server);
            $this->manager->shutdownCleanup();
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testBatchedSidecarSweepIsScopedAndContinuesAfterUnsafeEvidence(bool $permanentDeletion): void
    {
        $this->assertSame(0, $this->manager->cleanupSessionSidecars([]));
        $storage = $this->directory.'/bg';
        mkdir($storage);
        $prefixes = [];
        foreach ([$this->runId, 'owned-child', 'foreign-run'] as $runId) {
            $prefix = $storage.'/'.hash('sha256', $runId).'-'.hash('sha256', 'invocation');
            $prefixes[$runId] = $prefix;
            file_put_contents($prefix.'.log', 'completed output');
            file_put_contents($prefix.'.status', '0');
            file_put_contents($prefix.'.pid', $runId === $this->runId ? 'invalid' : '2147483647');
        }
        // This unrelated lookalike is not a native invocation name.
        $lookalike = $storage.'/'.hash('sha256', 'owned-child').'-invalid.pid';
        file_put_contents($lookalike, 'invalid');

        $this->assertSame(1, $this->manager->cleanupSessionSidecars([$this->runId, 'owned-child'], $permanentDeletion));

        $this->assertFileExists($prefixes[$this->runId].'.pid');
        $this->assertFileExists($prefixes['foreign-run'].'.pid');
        $this->assertFileExists($lookalike);
        foreach (['.pid', '.status', '.log'] as $suffix) {
            if ($permanentDeletion) {
                $this->assertFileDoesNotExist($prefixes['owned-child'].$suffix);
            } else {
                $this->assertFileExists($prefixes['owned-child'].$suffix);
            }
        }
    }

    public function testInsertFailureStopsOwnedLaunchAndRetainsReplayEvidence(): void
    {
        $fifo = $this->directory.'/insert-release';
        $this->assertTrue(posix_mkfifo($fifo, 0600));
        $command = 'read -r release < '.escapeshellarg($fifo);
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement("CREATE TEMP TRIGGER reject_bash_insert BEFORE INSERT ON background_process BEGIN SELECT RAISE(FAIL, 'injected launch insert failure'); END");
        try {
            try {
                $this->manager->start($command, $this->runId, 'call', invocationKey: 'failed-insert');
                $this->fail('The database trigger must reject insertion.');
            } catch (DbalException $error) {
                $this->assertStringContainsString('injected launch insert failure', $error->getMessage());
            }
        } finally {
            $connection->executeStatement('DROP TRIGGER reject_bash_insert');
        }
        $pidFiles = glob($this->directory.'/bg/*.pid');
        $this->assertIsArray($pidFiles);
        $this->assertCount(1, $pidFiles);
        $pid = (int) file_get_contents($pidFiles[0]);
        $status = substr($pidFiles[0], 0, -4).'.status';
        $lifecycle = new ProcessLifecycle(new BackgroundProcessConfig(storageDir: $this->directory.'/bg'), new NullLogger(), new LockFactory(new FlockStore()), TestProcessRuntime::source());
        $this->assertFalse($lifecycle->isAlive($pid), 'Failed storage must not leave an owned foreground process running.');
        $this->assertFileExists(substr($pidFiles[0], 0, -4).'.log');
        $this->assertSame([], $this->store->sessionSnapshots($this->runId));
        $replay = $this->newManager()->start($command, $this->runId, 'call', invocationKey: 'failed-insert');
        $this->assertSame($pid, $replay->pid, 'Retry must recover the stopped execution, never launch again.');
        $this->assertSame($status, $replay->statusPath);
        $this->assertCount(1, $this->store->sessionSnapshots($this->runId));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testAcceptedLaunchSurvivesThrowingLogger(bool $recordCandidate): void
    {
        [$server, $command, $marker] = $this->blockedCommand();
        $peer = null;
        $logger = $this->createStub(LoggerInterface::class);
        $logger->method('info')->willReturnCallback(static function (string $message): void {
            if ('background_process.marked_backgrounded' === $message) {
                throw new \RuntimeException('injected acceptance logging failure');
            }
        });
        $manager = $this->newManager($logger);
        try {
            $launch = $manager->start($command, $this->runId, 'call', invocationKey: 'accepted-logger');
            $peer = stream_socket_accept($server, 2);
            $this->assertIsResource($peer);
            $candidate = $manager->resolveBackgroundAcceptance($launch->statusPath, $this->runId);
            $this->assertNotNull($candidate);
            if ($recordCandidate) {
                $candidate['kind'] = 'record';
                $candidate['recordId'] = $this->store->recordIdForStatusPath($launch->statusPath, $this->runId);
                $this->assertNotNull($candidate['recordId']);
            }
            try {
                $manager->acceptResolvedBackground($candidate);
                $this->fail('Acceptance logging must throw.');
            } catch (\RuntimeException $error) {
                $this->assertSame('injected acceptance logging failure', $error->getMessage());
            }
            $manager->releaseNativeInvocation($launch->statusPath);
            $this->assertSame(0, $manager->shutdownCleanup());
            $other = $this->newManager();
            $replay = $other->start($command, $this->runId, 'call', invocationKey: 'accepted-logger');
            $this->assertTrue($replay->accepted);
            $this->assertSame($launch->pid, $replay->pid);
            $this->assertSame(0, $other->shutdownCleanup());
            $this->assertSame('x', file_get_contents($marker));
            $this->assertNull($this->store->sessionSnapshots($this->runId)[0]->finishedAt);
        } finally {
            foreach ($this->store->sessionSnapshots($this->runId) as $record) {
                $manager->stopByRecordId($record->id, $this->runId);
            }
            $manager->shutdownCleanup();
            if (\is_resource($peer)) {
                fclose($peer);
            }
            fclose($server);
        }
    }

    protected static function createKernel(array $options = []): Kernel
    {
        return new SqlLoggingKernel('test', false);
    }

    private function sessionListener(): BackgroundProcessControllerSessionLifecycleListener
    {
        return new BackgroundProcessControllerSessionLifecycleListener(self::getContainer()->get(BackgroundProcessCompletionPoller::class), $this->store, $this->manager, new NullLogger());
    }

    private function newManager(?LoggerInterface $logger = null, ?string $storageDir = null, ?BackgroundProcessConfig $config = null): BackgroundProcessManager
    {
        $config ??= new BackgroundProcessConfig(storageDir: $storageDir ?? $this->directory.'/bg', stopGraceSeconds: 0);
        $lifecycle = new ProcessLifecycle($config, new NullLogger(), new LockFactory(new FlockStore()), TestProcessRuntime::source());

        return new BackgroundProcessManager($this->store, $lifecycle, $config, $logger ?? new NullLogger());
    }

    private function invoke(BackgroundProcessManager $manager, string $command, bool $backgrounded = false): ToolResult
    {
        $accessor = new StackToolExecutionContextAccessor();
        $tool = new BashTool($manager, $accessor, new ToolRuntime($accessor), new NullLogger(), self::getContainer()->get(ToolPayloadStoreInterface::class), self::getContainer()->get(OutputCap::class), self::getContainer()->get(SessionScratchDirectory::class), self::getContainer()->get(HatfieldCliClient::class), new BashToolConfig(pollIntervalMicros: 1_000));

        return $accessor->with(
            new ToolContext($this->runId, 1, 'call', 'bash', new NullCancellationToken(), 30, stepId: 'step'),
            static fn () => $tool(new BashArgumentsDTO(command: $command, backgrounded: $backgrounded)),
        );
    }

    /** @return array{resource, string, string} */
    private function blockedCommand(): array
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertIsResource($server);
        $address = stream_socket_get_name($server, false);
        $this->assertIsString($address);
        $port = substr($address, strrpos($address, ':') + 1);
        $marker = $this->directory.'/execution-count';
        $command = 'printf x >> '.escapeshellarg($marker).'; exec 3<>/dev/tcp/127.0.0.1/'.$port.'; IFS= read -r release <&3; printf released';

        return [$server, $command, $marker];
    }
}
