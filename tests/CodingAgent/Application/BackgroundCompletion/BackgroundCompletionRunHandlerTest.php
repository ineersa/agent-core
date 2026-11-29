<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Application\BackgroundCompletion;

use Ineersa\AgentCore\Application\Pipeline\AdvanceRunHandler;
use Ineersa\AgentCore\Application\Pipeline\ApplyCommandHandler;
use Ineersa\AgentCore\Application\Pipeline\CommandMailboxPolicy;
use Ineersa\AgentCore\Application\Pipeline\HandlerResult;
use Ineersa\AgentCore\Application\Pipeline\PendingTransitionRecovery;
use Ineersa\AgentCore\Application\Pipeline\RunMessageProcessor;
use Ineersa\AgentCore\Application\Replay\RunStateReducer;
use Ineersa\AgentCore\Contract\ActiveRunContextInterface;
use Ineersa\AgentCore\Contract\CommandStoreInterface;
use Ineersa\AgentCore\Contract\PreparedTransitionEventStoreInterface;
use Ineersa\AgentCore\Contract\Replay\RunStateRebuilderInterface;
use Ineersa\AgentCore\Domain\Command\CoreCommandKind;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Domain\Message\AdvanceRun;
use Ineersa\AgentCore\Domain\Message\ApplyCommand;
use Ineersa\AgentCore\Domain\Run\PendingHumanInputRequestDTO;
use Ineersa\AgentCore\Domain\Run\RunState;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\AgentCore\Tests\Support\PreparedEventStoreSeeder;
use Ineersa\CodingAgent\Application\BackgroundCompletion\BackgroundCompletionDispositionEnum;
use Ineersa\CodingAgent\Application\BackgroundCompletion\BackgroundCompletionRunHandler;
use Ineersa\CodingAgent\Application\Message\DTO\DeliverBackgroundCompletionDTO;
use Ineersa\CodingAgent\Application\Message\SelectHistoryEntry;
use Ineersa\CodingAgent\Application\Pipeline\SessionMaintenanceHandler;
use Ineersa\CodingAgent\Entity\BackgroundCompletionReceiptRepository;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlockKindEnum;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptProjectionState;
use Ineersa\CodingAgent\Runtime\ProjectionPipeline\TranscriptProjector;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventMapper;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventTypeEnum;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Session\Replay\SessionResumeMetadataProjection;
use Ineersa\CodingAgent\Session\SessionRunEventStore;
use Ineersa\CodingAgent\Tests\Support\SubmissionFixture;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;

final class BackgroundCompletionRunHandlerTest extends IsolatedKernelTestCase
{
    #[TestWith(['bash', RunStatus::WaitingHuman, true])]
    #[TestWith(['subagent', RunStatus::WaitingHuman, true])]
    #[TestWith(['bash', RunStatus::WaitingHuman, false])]
    #[TestWith(['subagent', RunStatus::Running, true])]
    public function testPassiveCompletionDefersForHumanWait(string $kind, RunStatus $status, bool $pendingRequest): void
    {
        $c = self::getContainer();
        $f = new SubmissionFixture($c);
        $question = PendingHumanInputRequestDTO::modelTurnFromInterruptPayload(['question_id' => 'pending-question']);
        $waiting = $f->parentState->with(['status' => $status, 'pendingToolCalls' => [], 'activeStepId' => null, 'pendingHumanInputRequests' => $pendingRequest ? [$question] : []]);
        $handler = $c->get(BackgroundCompletionRunHandler::class);
        $accepted = $handler->handle(new DeliverBackgroundCompletionDTO($f->parent, 'passive-result', 'Result', origin: ['kind' => $kind]), $waiting);
        $this->commit($waiting, $accepted);
        $advance = $c->get(AdvanceRunHandler::class)->handle(new AdvanceRun($f->parent, 1, 'boundary', 1, 'boundary'), $accepted->nextState);
        $this->assertNull($advance->nextState);
        $this->assertSame([], $advance->events);
        $this->assertCount(1, $c->get(CommandStoreInterface::class)->pending($f->parent));
        $this->assertSame(BackgroundCompletionDispositionEnum::Pending, $c->get(BackgroundCompletionReceiptRepository::class)->receipt('passive-result')->disposition);
    }

    public function testExplicitRunCancellationStillClearsQuestionWithPendingCompletion(): void
    {
        $c = self::getContainer();
        $f = new SubmissionFixture($c);
        $waiting = $f->parentState->with(['status' => RunStatus::WaitingHuman, 'pendingToolCalls' => [], 'activeStepId' => null, 'pendingHumanInputRequests' => [PendingHumanInputRequestDTO::modelTurnFromInterruptPayload(['question_id' => 'pending-question'])]]);
        $accepted = $c->get(BackgroundCompletionRunHandler::class)->handle(new DeliverBackgroundCompletionDTO($f->parent, 'passive-result', 'Result'), $waiting);
        $this->commit($waiting, $accepted);
        $cancelled = $c->get(ApplyCommandHandler::class)->handle(new ApplyCommand($f->parent, 1, 'cancel', 1, 'cancel', CoreCommandKind::Cancel), $accepted->nextState);
        $this->assertSame(RunStatus::Cancelled, $cancelled->nextState->status);
        $this->assertSame([], $cancelled->nextState->pendingHumanInputRequests);
    }

    #[TestWith(['bash'])]
    #[TestWith(['subagent'])]
    public function testFrozenOriginSurvivesForwardRetryCanonicalReplayAndConsumption(string $kind): void
    {
        $c = self::getContainer();
        $f = new SubmissionFixture($c);
        $f->append($f->child, 4, 1, 'agent_end', ['reason' => 'completed']);
        $child = $f->childState->with(['lastSeq' => 4, 'status' => RunStatus::Completed]);
        $origin = ['kind' => $kind, 'tool_call_id' => 'original-call'];
        $origin += 'bash' === $kind
            ? ['process_id' => 71, 'pid' => 1234]
            : ['lifecycle_id' => $f->lifecycle, 'children' => [['run_id' => 'grandchild', 'artifact_id' => 'original-artifact']]];
        $delivery = new DeliverBackgroundCompletionDTO($f->child, 'opaque-identity', 'Exact producer body', origin: $origin);
        $handler = $c->get(BackgroundCompletionRunHandler::class);
        $source = $handler->handle($delivery, $child);
        $this->commit($child, $source);
        $receipts = $c->get(BackgroundCompletionReceiptRepository::class);
        $this->assertSame($origin, $receipts->receipt($delivery->identity)->origin);
        $forward = $source->postCommitEffects[0];
        $this->assertInstanceOf(DeliverBackgroundCompletionDTO::class, $forward);
        $this->assertSame($f->parent, $forward->runId());
        $this->assertSame($f->child, $forward->sourceRunId);
        $this->assertSame($origin, $forward->origin);
        $this->assertStringEndsWith($delivery->text, $forward->text);

        // A resumed producer or transport retry cannot replace frozen attribution.
        $retry = $handler->handle(new DeliverBackgroundCompletionDTO($f->child, $delivery->identity, 'Different body', origin: ['kind' => 'other']), $child->with(['status' => RunStatus::Running]));
        $this->assertEquals($forward, $retry->postCommitEffects[0]);
        $accepted = $handler->handle($forward, $f->parentState);
        $this->commit($f->parentState, $accepted);
        $queued = $accepted->events[0];
        $this->assertSame('agent_command_queued', $queued->type);
        $mapper = $c->get(RuntimeEventMapper::class);
        $this->assertNull($mapper->toRuntimeEvent($queued), 'Presentation suppression must not prevent mailbox admission.');
        $this->assertCount(1, $c->get(CommandStoreInterface::class)->pending($f->parent));
        $resume = new SessionResumeMetadataProjection();
        $resume->observe($queued, $mapper->toRuntimeEvent($queued), true);
        $this->assertSame([], $resume->toArray()['queued_messages']);
        $advance = $c->get(AdvanceRunHandler::class)->handle(new AdvanceRun($f->parent, 1, 'boundary', 1, 'boundary'), $accepted->nextState->with(['pendingToolCalls' => [], 'activeStepId' => null]));
        $this->commit($accepted->nextState, $advance);
        $this->assertSame([], $c->get(CommandStoreInterface::class)->pending($f->parent));
        $receipt = $receipts->receipt($delivery->identity);
        $this->assertSame(BackgroundCompletionDispositionEnum::Consumed, $receipt->disposition);
        $this->assertSame($origin, $receipt->origin);
        $this->assertSame([], $handler->handle($delivery, $child)->events);

        $events = $c->get(SessionRunEventStore::class)->allFor($f->parent);
        $applied = array_find($events, static fn (RunEvent $event): bool => 'agent_command_applied' === $event->type && 'opaque-identity' === ($event->payload['idempotency_key'] ?? null));
        $this->assertInstanceOf(RunEvent::class, $applied);
        $this->assertSame('user', $applied->payload['message']['role']);
        $this->assertSame($forward->text, $applied->payload['text']);
        $runtime = $mapper->toRuntimeEvent($applied);
        $this->assertSame(RuntimeEventTypeEnum::ModelNotification->value, $runtime->type);
        $provenance = $runtime->payload['metadata']['background_completion'];
        $this->assertSame($f->child, $provenance['run_id']);
        $this->assertSame('opaque-identity', $provenance['identity']);
        foreach ($origin as $key => $value) {
            $this->assertSame($value, $provenance[$key]);
        }
        $projector = new TranscriptProjector($c->get('event_dispatcher'), new TranscriptProjectionState());
        $projector->accept($runtime);
        $block = $projector->blocks()[0];
        $this->assertSame(TranscriptBlockKindEnum::System, $block->kind);
        $this->assertSame($forward->text, $block->text);
        $this->assertSame($provenance, $block->meta['producer_metadata']['background_completion']);
        $replayed = $c->get(RunStateReducer::class)->replay(new RunState($f->parent, RunStatus::Running), $events);
        $message = $replayed->messages[array_key_last($replayed->messages)];
        $this->assertSame('user', $message->role);
        $this->assertSame($forward->text, $message->content[0]['text']);
        $this->assertSame($provenance, $message->metadata['background_completion']);
    }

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
        $mail = new DeliverBackgroundCompletionDTO($run, 'mail-history', 'Deferred outside mail', origin: self::attributedOrigin($notice));
        $processor->process('test', $mail);
        $scheduled = \array_slice($control->getSent(), $beforeControl);
        // A previously queued same-turn advance may arrive after history selection.
        $processor->process('test', new AdvanceRun($run, 1, 'late-advance', 1, 'late-advance'));
        Assert::assertTrue($store->hasForwardTail($run, 1));
        Assert::assertNotContains('history_tail_discarded', array_column($store->allFor($run), 'type'));
        Assert::assertSame([], $scheduled);
        Assert::assertCount($beforeLlm, $llm->getSent());
        Assert::assertTrue($c->get(CommandStoreInterface::class)->has($run, $mail->identity));

        $processor->process('test', new ApplyCommand($run, 1, 'human-branch', 1, 'human-branch', 'follow_up', ['message' => $raw('user', 'Human chooses to continue')]));
        $processor->process('test', new AdvanceRun($run, 1, 'human-advance', 1, 'human-advance'));
        Assert::assertContains('history_tail_discarded', array_column($store->allFor($run), 'type'));
        Assert::assertFalse($c->get(CommandStoreInterface::class)->has($run, $mail->identity));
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
        $message = new DeliverBackgroundCompletionDTO($f->parent, 'mail-m2', 'Model context: Colleague text', origin: self::attributedOrigin());
        $state = $f->parentState->with(['status' => $status]);
        $result = $c->get(BackgroundCompletionRunHandler::class)->handle($message, $state);
        Assert::assertSame($status, $result->nextState->status);
        Assert::assertSame($state->pendingToolCalls, $result->nextState->pendingToolCalls);
        Assert::assertSame($state->pendingHumanInputRequests, $result->nextState->pendingHumanInputRequests);
        Assert::assertSame($state->currentOperation, $result->nextState->currentOperation);
        Assert::assertCount($actions + 1, $result->postCommitActions);
        $this->commit($state, $result);

        $mailbox = $c->get(CommandMailboxPolicy::class);
        $atBoundary = $result->nextState->with(['activeStepId' => null, 'pendingToolCalls' => []]);
        if (RunStatus::Compacting === $status) {
            $atBoundary = $atBoundary->with(['status' => RunStatus::Running]);
        }
        $boundary = $mailbox->applyPendingTurnStartCommands($atBoundary);
        if ($deferred) {
            Assert::assertSame([], $boundary->eventSpecs);
            Assert::assertTrue($c->get(CommandStoreInterface::class)->has($f->parent, $message->identity));
            $boundary = $mailbox->applyPendingTurnStartCommands($atBoundary->with(['status' => RunStatus::Running]));
        }
        $payload = $boundary->eventSpecs[0]['payload'];
        Assert::assertSame('agent_communication', $payload['message']['role']);
        Assert::assertSame(self::attributedOrigin()['message_attribution'], $payload['message']['metadata']['message_attribution']);
        Assert::assertSame('Model context: Colleague text', $payload['text']);
        $event = RunEvent::forAppend($f->parent, 1, 'agent_command_applied', $payload);
        $runtime = $c->get(RuntimeEventMapper::class)->toRuntimeEvent($event);
        Assert::assertSame(RuntimeEventTypeEnum::ModelNotification->value, $runtime->type);
        $projector = new TranscriptProjector($c->get('event_dispatcher'), new TranscriptProjectionState());
        $projector->accept($runtime);
        $block = $projector->blocks()[0];
        Assert::assertSame(TranscriptBlockKindEnum::System, $block->kind);
        Assert::assertSame('Colleague text', $block->text);
        Assert::assertSame('Mailbox: heron', $block->meta['producer_metadata']['message_attribution']['label']);
        Assert::assertArrayNotHasKey('display_body', $block->meta['producer_metadata']['message_attribution']);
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
        $message = new DeliverBackgroundCompletionDTO($f->parent, 'mail-m2', 'Colleague text', origin: self::attributedOrigin());
        $handler = $c->get(BackgroundCompletionRunHandler::class);
        $terminal = $handler->handle($message, $f->parentState->with(['status' => $status]));
        Assert::assertSame([], $terminal->events);
        Assert::assertCount(1, $terminal->postCommitActions);
        Assert::assertSame(BackgroundCompletionDispositionEnum::Consumed, $terminal->postCommitActions[0]->message->receipt->disposition);

        $queued = $handler->handle($message, $f->parentState);
        $this->commit($f->parentState, $queued);
        $afterCancellation = $queued->nextState->with(['status' => $status, 'activeStepId' => null, 'pendingToolCalls' => []]);
        $result = $c->get(AdvanceRunHandler::class)->handle(new AdvanceRun($f->parent, $afterCancellation->turnNo, 'after-cancel', 1, 'after-cancel'), $afterCancellation);
        Assert::assertSame([], $result->effects);
        Assert::assertSame(RunStatus::Cancelling === $status ? RunStatus::Cancelled : $status, $result->nextState?->status ?? $status);
        $boundary = $c->get(CommandMailboxPolicy::class)->applyPendingTurnStartCommands($afterCancellation);
        Assert::assertSame('agent_command_rejected', $boundary->eventSpecs[0]['type']);
    }

    private static function attributedOrigin(bool $notice = false): array
    {
        return ['retire_on_owner_cancel' => true, 'message_attribution' => [
            'source' => 'Other application', 'sender' => $notice ? 'app' : 'heron',
            'message_id' => 'm2', 'reply_to' => 'm1', 'display_body' => 'Colleague text', 'label' => $notice ? 'Delivery notice' : 'Mailbox: heron', 'notice' => $notice,
        ]];
    }

    private function commit(RunState $state, HandlerResult $result): void
    {
        $c = self::getContainer();
        $c->get(PreparedTransitionEventStoreInterface::class)->appendTransition($result->events, ['run_id' => $state->runId, 'predecessor_seq' => $state->lastSeq, 'actions' => $result->postCommitActions]);
        $c->get(PendingTransitionRecovery::class)->recover($state->runId);
    }
}
