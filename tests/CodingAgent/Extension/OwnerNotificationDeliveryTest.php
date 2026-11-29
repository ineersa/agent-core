<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Extension;

use Ineersa\AgentCore\Application\Pipeline\AdvanceRunHandler;
use Ineersa\AgentCore\Application\Pipeline\CommandMailboxPolicy;
use Ineersa\AgentCore\Application\Pipeline\HandlerResult;
use Ineersa\AgentCore\Application\Pipeline\PendingTransitionRecovery;
use Ineersa\AgentCore\Application\Pipeline\RunMessageProcessor;
use Ineersa\AgentCore\Contract\ActiveRunContextInterface;
use Ineersa\AgentCore\Contract\CommandStoreInterface;
use Ineersa\AgentCore\Contract\PreparedTransitionEventStoreInterface;
use Ineersa\AgentCore\Contract\Replay\RunStateRebuilderInterface;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Domain\Message\AdvanceRun;
use Ineersa\AgentCore\Domain\Message\ApplyCommand;
use Ineersa\AgentCore\Domain\Run\RunState;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\AgentCore\Tests\Support\PreparedEventStoreSeeder;
use Ineersa\CodingAgent\Application\Message\SelectHistoryEntry;
use Ineersa\CodingAgent\Application\Pipeline\SessionMaintenanceHandler;
use Ineersa\CodingAgent\Extension\DTO\DeliverOwnerNotificationDTO;
use Ineersa\CodingAgent\Extension\OwnerNotificationDelivery;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlockKindEnum;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptProjectionState;
use Ineersa\CodingAgent\Runtime\ProjectionPipeline\TranscriptProjector;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventMapper;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventTypeEnum;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Session\SessionRunEventStore;
use Ineersa\CodingAgent\Tests\Support\SubmissionFixture;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use Ineersa\Hatfield\ExtensionApi\Session\DTO\OwnerNotificationAttributionDTO;
use Ineersa\Hatfield\ExtensionApi\Session\OwnerNotificationDTO;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Messenger\Exception\RecoverableMessageHandlingException;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;

final class OwnerNotificationDeliveryTest extends IsolatedKernelTestCase
{
    /** @return iterable<string, array{bool}> */
    public static function notificationKinds(): iterable
    {
        yield 'peer mail' => [false];
        yield 'app delivery notice' => [true];
    }

    #[DataProvider('notificationKinds')]
    public function testAttributedNotificationPreservesForwardHistoryUntilHumanContinues(bool $notice): void
    {
        $c = self::getContainer();
        $run = $c->get(HatfieldSessionStore::class)->createSession('selected history');
        $store = $c->get(SessionRunEventStore::class);
        $raw = static fn (string $role, string $text): array => ['role' => $role, 'content' => [['type' => 'text', 'text' => $text]]];
        PreparedEventStoreSeeder::appendMany($store, [
            RunEvent::forAppend($run, 0, 'run_started', ['payload' => ['metadata' => ['model' => 'test-model'], 'messages' => [$raw('user', 'First')]]]),
            RunEvent::forAppend($run, 1, 'turn_advanced', ['turn_no' => 1, 'step_id' => 'one']),
            RunEvent::forAppend($run, 1, 'llm_step_completed', ['assistant_message' => $raw('assistant', 'Earlier answer')]),
            RunEvent::forAppend($run, 1, 'agent_command_applied', ['kind' => 'follow_up', 'message' => $raw('user', 'Second')]),
            RunEvent::forAppend($run, 2, 'turn_advanced', ['turn_no' => 2, 'step_id' => 'two']),
            RunEvent::forAppend($run, 2, 'llm_step_completed', ['assistant_message' => $raw('assistant', 'Forward answer')]),
            RunEvent::forAppend($run, 2, 'agent_end', ['reason' => 'completed']),
        ]);
        $registry = $c->get(ActiveRunContextInterface::class);
        $registry->loadRecovered($c->get(RunStateRebuilderInterface::class)->rebuildIfStale(RunState::queued($run), $run)->rebuiltState);
        $c->get(SessionMaintenanceHandler::class)->select(new SelectHistoryEntry($run, 1, 'select-earlier', 'assistant'));
        $state = $registry->requireLoaded($run);
        Assert::assertSame(1, $state->turnNo);
        Assert::assertTrue($store->hasForwardTail($run, 1));

        $processor = $c->get(RunMessageProcessor::class);
        $control = $c->get('messenger.transport.run_control');
        $llm = $c->get('messenger.transport.llm');
        $beforeControl = \count($control->getSent());
        $beforeLlm = \count($llm->getSent());
        $mail = self::notification($run, 'mail-history', 'Deferred outside mail', $notice);
        $processor->process('test', $mail);
        $scheduled = \array_slice($control->getSent(), $beforeControl);
        // A previously queued same-turn advance may arrive after history selection.
        $processor->process('test', new AdvanceRun($run, 1, 'late-advance', 1, 'late-advance'));
        Assert::assertTrue($store->hasForwardTail($run, 1));
        Assert::assertNotContains('history_tail_discarded', array_column($store->allFor($run), 'type'));
        Assert::assertSame([], $scheduled);
        Assert::assertCount($beforeLlm, $llm->getSent());
        Assert::assertTrue($c->get(CommandStoreInterface::class)->has($run, $mail->idempotencyKey()));

        $processor->process('test', new ApplyCommand($run, 1, 'human-branch', 1, 'human-branch', 'follow_up', ['message' => $raw('user', 'Human chooses to continue')]));
        $processor->process('test', new AdvanceRun($run, 1, 'human-advance', 1, 'human-advance'));
        Assert::assertContains('history_tail_discarded', array_column($store->allFor($run), 'type'));
        Assert::assertFalse($c->get(CommandStoreInterface::class)->has($run, $mail->idempotencyKey()));
        Assert::assertCount($beforeLlm + 1, $llm->getSent());
        $messages = $llm->getSent()[$beforeLlm]->getMessage()->messages;
        Assert::assertStringContainsString('Deferred outside mail', json_encode($messages, \JSON_THROW_ON_ERROR));
        Assert::assertStringContainsString('Human chooses to continue', json_encode($messages, \JSON_THROW_ON_ERROR));
        Assert::assertStringNotContainsString('Forward answer', json_encode($messages, \JSON_THROW_ON_ERROR));
    }

    public static function notificationBoundaries(): iterable
    {
        yield 'idle' => [RunStatus::Completed, 2, false];
        yield 'busy' => [RunStatus::Running, 1, false];
        yield 'human wait' => [RunStatus::WaitingHuman, 1, true];
        yield 'compaction' => [RunStatus::Compacting, 1, false];
    }

    #[DataProvider('notificationBoundaries')]
    public function testAttributedNotificationUsesNativeBoundaryAndAttribution(RunStatus $status, int $actions, bool $deferred): void
    {
        $c = self::getContainer();
        $f = new SubmissionFixture($c);
        $message = self::notification($f->parent, 'mail-m2', 'Mailbox: heron · external agent');
        $state = $f->parentState->with(['status' => $status]);
        $result = $c->get(OwnerNotificationDelivery::class)->handle($message, $state);
        Assert::assertSame($status, $result->nextState->status);
        Assert::assertSame($state->pendingToolCalls, $result->nextState->pendingToolCalls);
        Assert::assertSame($state->pendingHumanInputRequests, $result->nextState->pendingHumanInputRequests);
        Assert::assertSame($state->currentOperation, $result->nextState->currentOperation);
        Assert::assertCount($actions, $result->postCommitActions);
        $this->commit($state, $result);

        $mailbox = $c->get(CommandMailboxPolicy::class);
        $atBoundary = $result->nextState->with(['activeStepId' => null, 'pendingToolCalls' => []]);
        if (RunStatus::Compacting === $status) {
            $atBoundary = $atBoundary->with(['status' => RunStatus::Running]);
        }
        $boundary = $mailbox->applyPendingTurnStartCommands($atBoundary);
        if ($deferred) {
            Assert::assertSame([], $boundary->eventSpecs);
            Assert::assertTrue($c->get(CommandStoreInterface::class)->has($f->parent, $message->idempotencyKey()));
            $boundary = $mailbox->applyPendingTurnStartCommands($atBoundary->with(['status' => RunStatus::Running]));
        }
        $payload = $boundary->eventSpecs[0]['payload'];
        Assert::assertSame('agent_communication', $payload['message']['role']);
        Assert::assertSame('heron', $payload['message']['metadata']['agent_communication']['sender']);
        Assert::assertSame($message->notification->text, $payload['text']);
        $event = RunEvent::forAppend($f->parent, 1, 'agent_command_applied', $payload);
        $runtime = $c->get(RuntimeEventMapper::class)->toRuntimeEvent($event);
        Assert::assertSame(RuntimeEventTypeEnum::ModelNotification->value, $runtime->type);
        $projector = new TranscriptProjector($c->get('event_dispatcher'), new TranscriptProjectionState());
        $projector->accept($runtime);
        $block = $projector->blocks()[0];
        Assert::assertSame(TranscriptBlockKindEnum::System, $block->kind);
        Assert::assertSame($message->notification->text, $block->text);
        Assert::assertSame('m2', $block->meta['producer_metadata']['agent_communication']['message_id']);
    }

    public static function terminalNotificationStatuses(): iterable
    {
        yield [RunStatus::Cancelling];
        yield [RunStatus::Cancelled];
        yield [RunStatus::Failed];
    }

    #[DataProvider('terminalNotificationStatuses')]
    public function testAttributedNotificationCannotContinueCancelledOrFailedRun(RunStatus $status): void
    {
        $c = self::getContainer();
        $f = new SubmissionFixture($c);
        $message = self::notification($f->parent, 'mail-m2', 'Colleague text');
        $handler = $c->get(OwnerNotificationDelivery::class);
        $terminal = $handler->handle($message, $f->parentState->with(['status' => $status]));
        Assert::assertSame([], $terminal->events);
        Assert::assertSame([], $terminal->postCommitActions);

        $queued = $handler->handle($message, $f->parentState);
        $this->commit($f->parentState, $queued);
        $afterCancellation = $queued->nextState->with(['status' => $status, 'activeStepId' => null, 'pendingToolCalls' => []]);
        $result = $c->get(AdvanceRunHandler::class)->handle(new AdvanceRun($f->parent, $afterCancellation->turnNo, 'after-cancel', 1, 'after-cancel'), $afterCancellation);
        Assert::assertSame([], $result->effects);
        Assert::assertSame(RunStatus::Cancelling === $status ? RunStatus::Cancelled : $status, $result->nextState?->status ?? $status);
        $boundary = $c->get(CommandMailboxPolicy::class)->applyPendingTurnStartCommands($afterCancellation);
        Assert::assertSame('agent_command_rejected', $boundary->eventSpecs[0]['type']);
    }

    public function testStartupDeliveryDefersWithoutCreatingHistory(): void
    {
        $container = self::getContainer();
        $run = $container->get(HatfieldSessionStore::class)->createSession('starting');
        try {
            $container->get('agent.command.bus')->dispatch(self::notification($run, 'early', 'Early notification'), [new ReceivedStamp('run_control')]);
            $this->fail('Prehistory delivery must be retried.');
        } catch (RecoverableMessageHandlingException $exception) {
            $this->assertTrue($exception->forceRetry());
        }
        $this->assertNull($container->get(SessionRunEventStore::class)->latestSequenceFor($run));
    }

    private static function notification(string $runId, string $id, string $text, bool $notice = false): DeliverOwnerNotificationDTO
    {
        return new DeliverOwnerNotificationDTO(new OwnerNotificationDTO($runId, $id, $text,
            attribution: new OwnerNotificationAttributionDTO('Fixture', $notice ? 'app' : 'heron', 'm2', 'm1', $notice),
        ));
    }

    private function commit(RunState $state, HandlerResult $result): void
    {
        $c = self::getContainer();
        $c->get(PreparedTransitionEventStoreInterface::class)->appendTransition($result->events, ['run_id' => $state->runId, 'predecessor_seq' => $state->lastSeq, 'actions' => $result->postCommitActions]);
        $c->get(PendingTransitionRecovery::class)->recover($state->runId);
    }
}
