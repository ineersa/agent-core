<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Runtime\ProjectionPipeline;

use Ineersa\AgentCore\Application\Handler\ToolBatchCollector;
use Ineersa\AgentCore\Application\Pipeline\ApplyCommandHandler;
use Ineersa\AgentCore\Application\Pipeline\ToolExecutionEndPayloadCodec;
use Ineersa\AgentCore\Domain\Command\CoreCommandKind;
use Ineersa\AgentCore\Domain\Command\PendingCommand;
use Ineersa\AgentCore\Domain\Event\EventFactory;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Domain\Event\RunEventTypeEnum;
use Ineersa\AgentCore\Domain\Message\AgentMessage;
use Ineersa\AgentCore\Domain\Message\AgentMessageNormalizer;
use Ineersa\AgentCore\Domain\Message\ApplyCommand;
use Ineersa\AgentCore\Domain\Message\ApplyShellCommand;
use Ineersa\AgentCore\Domain\Run\RunState;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\AgentCore\Schema\EventPayloadNormalizer;
use Ineersa\AgentCore\Tests\Support\AttributeSerializerValidatorTestFactory;
use Ineersa\AgentCore\Tests\Support\InMemoryCommandStore;
use Ineersa\AgentCore\Tests\Support\InMemoryEventStore;
use Ineersa\AgentCore\Tests\Support\TestToolBatchStore;
use Ineersa\CodingAgent\Application\Pipeline\ApplyShellCommandHandler;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlockKindEnum;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptProjectionState;
use Ineersa\CodingAgent\Runtime\ProjectionPipeline\ModelNotificationProjectionSubscriber;
use Ineersa\CodingAgent\Runtime\ProjectionPipeline\TranscriptProjector;
use Ineersa\CodingAgent\Runtime\ProjectionPipeline\UserMessageProjectionSubscriber;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventMapper;
use Ineersa\CodingAgent\Session\Contract\RunHistorySourceProviderInterface;
use Ineersa\CodingAgent\Session\EventLogMaxSeqBootstrapReader;
use Ineersa\CodingAgent\Session\FileRunSequenceAllocator;
use Ineersa\CodingAgent\Session\JsonlRunEventLog;
use Ineersa\CodingAgent\Session\Replay\SessionResumeMetadataProjection;
use Ineersa\CodingAgent\Session\RunHistorySourceDTO;
use Ineersa\CodingAgent\Tests\Support\HistoryEventStoreFactory;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

final class UserMessageProjectionSubscriberTest extends TestCase
{
    private TranscriptProjector $projector;
    private RuntimeEventMapper $mapper;

    protected function setUp(): void
    {
        $serializer = AttributeSerializerValidatorTestFactory::serializer();
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new UserMessageProjectionSubscriber());
        $dispatcher->addSubscriber(new ModelNotificationProjectionSubscriber($serializer));
        $this->projector = new TranscriptProjector($dispatcher, new TranscriptProjectionState());
        $this->mapper = new RuntimeEventMapper(new EventDispatcher(), new ToolExecutionEndPayloadCodec($serializer), $serializer);
    }

    public function testInitialMessagesRetainHostMetadataButExcludePrivateContext(): void
    {
        $task = ['agent_task' => ['artifact_id' => 'child-artifact']];
        $runtime = $this->mapper->toRuntimeEvent(new RunEvent('run', 1, 0, 'run_started', ['payload' => ['messages' => [
            ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'Delegated task']]],
            ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'Delegated task']], 'metadata' => $task],
            ['role' => 'user', 'content' => [['type' => 'text', 'text' => '!echo human']]],
            ['role' => 'user', 'content' => [['type' => 'text', 'text' => '<system-reminder>Host reminder</system-reminder>']], 'metadata' => ['system_reminder' => true]],
            ['role' => 'user-context', 'content' => [['type' => 'text', 'text' => 'Private context']], 'metadata' => ['source' => 'agents_context']],
        ]]]));
        $this->projector->accept($runtime);
        $blocks = $this->projector->blocks();
        $this->assertCount(4, $blocks);
        $this->assertSame('Delegated task', $blocks[0]->text);
        $this->assertSame([], $blocks[0]->meta);
        $this->assertSame($blocks[0]->text, $blocks[1]->text);
        $this->assertSame($task, $blocks[1]->meta['producer_metadata']);
        $this->assertSame('!echo human', $blocks[2]->text);
        $this->assertSame([], $blocks[2]->meta);
        $this->assertTrue($blocks[3]->meta['producer_metadata']['system_reminder']);
    }

    #[TestWith(['bash', '[BG_PROCESS_DONE] PID 42 finished'])]
    #[TestWith(['subagent', 'Subagent scout completed. Artifact: child'])]
    #[TestWith(['code_mode', 'Background code_mode result'])]
    public function testSameQuotedTextIsHumanUnlessItCarriesHostProvenance(string $kind, string $text): void
    {
        $origin = ['kind' => $kind, 'identity' => 'opaque-id', 'run_id' => 'original-source', 'tool_call_id' => 'call'];
        foreach ([[], ['background_completion' => $origin]] as $index => $metadata) {
            $runtime = $this->mapper->toRuntimeEvent(new RunEvent('run', $index + 1, 1, 'agent_command_applied', [
                'kind' => 'append_message', 'idempotency_key' => 'key-'.$index,
                'message' => ['role' => 'user', 'content' => [['type' => 'text', 'text' => $text]], 'metadata' => $metadata],
            ]));
            $this->projector->accept($runtime);
        }
        $blocks = $this->projector->blocks();
        $this->assertSame([TranscriptBlockKindEnum::UserMessage, TranscriptBlockKindEnum::System], array_column($blocks, 'kind'));
        $this->assertSame([$text, $text], array_column($blocks, 'text'));
        $this->assertSame([], $blocks[0]->meta);
        $this->assertSame($origin, $blocks[1]->meta['producer_metadata']['background_completion']);
    }

    public function testOnlyHostTaggedAutomaticMessagesAreOmittedFromTheDisplayQueue(): void
    {
        $resume = new SessionResumeMetadataProjection();
        foreach ([[], ['background_completion' => ['identity' => 'completion']], ['agent_communication' => ['identity' => 'notice']], ['agent_task' => ['artifact_id' => 'artifact']], ['system_reminder' => true]] as $index => $metadata) {
            $canonical = new RunEvent('run', $index + 1, 1, 'agent_command_queued', [
                'kind' => 'append_message', 'idempotency_key' => 'key-'.$index,
                'message' => ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'Subagent scout completed.']], 'metadata' => $metadata],
            ]);
            $runtime = $this->mapper->toRuntimeEvent($canonical);
            if (0 === $index) {
                $this->assertSame('user.message_queued', $runtime->type);
            } else {
                $this->assertNull($runtime);
            }
            $resume->observe($canonical, $runtime, true);
        }
        $this->assertSame(['key-0' => 'Subagent scout completed.'], $resume->toArray()['queued_messages']);
    }

    public function testSubmittedHostReminderKeepsProvenanceWithoutRelabelingAHumanQuote(): void
    {
        foreach ([[], ['system_reminder' => true]] as $index => $metadata) {
            $this->projector->accept($this->mapper->toRuntimeEvent(new RunEvent('run', $index + 1, 1, 'agent_command_applied', [
                'kind' => 'append_message', 'message' => ['role' => 'user', 'content' => [['type' => 'text', 'text' => '<system-reminder>Reminder</system-reminder>']], 'metadata' => $metadata],
            ])));
        }
        $blocks = $this->projector->blocks();
        $this->assertSame(TranscriptBlockKindEnum::UserMessage, $blocks[0]->kind);
        $this->assertSame('<system-reminder>Reminder</system-reminder>', $blocks[0]->text);
        $this->assertSame(TranscriptBlockKindEnum::System, $blocks[1]->kind);
        $this->assertTrue($blocks[1]->meta['producer_metadata']['system_reminder']);
    }

    #[TestWith([CoreCommandKind::FollowUp])]
    #[TestWith([CoreCommandKind::Steer])]
    public function testRejectedUserMessageProjectsErrorBlockLiveAndOnReopen(string $kind): void
    {
        $handler = $this->applyCommandHandler(new InMemoryCommandStore());
        $state = new RunState(
            runId: 'run',
            status: RunStatus::Failed,
            turnNo: 1,
            lastSeq: 3,
            messages: [
                new AgentMessage('user', [['type' => 'text', 'text' => 'Go.']]),
                new AgentMessage('assistant', [], metadata: ['tool_calls' => [['id' => 'call-1', 'name' => 'read', 'arguments' => ['path' => 'a']]]]),
            ],
            model: 'test/model',
        );
        $result = $handler->handle(
            new ApplyCommand('run', 1, 'step-1', 1, $kind.'-key', $kind, [
                'message' => ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'Please try again.']]],
            ]),
            $state,
        );

        $event = $result->events[0];
        $this->assertSame(RunEventTypeEnum::AgentCommandRejected->value, $event->type);
        $expectedText = "Message not sent: The last run failed before a tool call returned its result. Run /repair, then send the message again.\n\nPlease try again.";

        // Live projection
        $liveRuntime = $this->mapper->toRuntimeEvent($event);
        $this->assertNotNull($liveRuntime);
        $this->projector->accept($liveRuntime);
        $liveBlocks = $this->projector->blocks();
        $this->assertCount(1, $liveBlocks);
        $this->assertSame(TranscriptBlockKindEnum::Error, $liveBlocks[0]->kind);
        $this->assertSame('user_message_rejected_'.$liveBlocks[0]->seq, $liveBlocks[0]->id);
        $this->assertSame($expectedText, $liveBlocks[0]->text);

        // Reopen replay projection (JSON round-trip as stored in events.jsonl -> fresh projector)
        $normalizer = new EventPayloadNormalizer();
        $replayedEvent = $normalizer->denormalizeRunEvent(
            json_decode(json_encode($normalizer->normalizeRunEvent($event), \JSON_THROW_ON_ERROR), true, flags: \JSON_THROW_ON_ERROR),
        );
        $this->assertNotNull($replayedEvent);
        $reopenedDispatcher = new EventDispatcher();
        $reopenedDispatcher->addSubscriber(new UserMessageProjectionSubscriber());
        $reopenedProjector = new TranscriptProjector($reopenedDispatcher, new TranscriptProjectionState());
        $reopenedRuntime = $this->mapper->toRuntimeEvent($replayedEvent);
        $this->assertNotNull($reopenedRuntime);
        $reopenedProjector->accept($reopenedRuntime);
        $reopenedBlocks = $reopenedProjector->blocks();
        $this->assertCount(1, $reopenedBlocks);
        $this->assertSame(TranscriptBlockKindEnum::Error, $reopenedBlocks[0]->kind);
        $this->assertSame($expectedText, $reopenedBlocks[0]->text);
    }

    public function testRejectedShellCommandProjectsErrorBlockLiveAndOnReopen(): void
    {
        $log = new JsonlRunEventLog(new EventPayloadNormalizer(), new LockFactory(new InMemoryStore()), new FileRunSequenceAllocator(), new EventLogMaxSeqBootstrapReader(), new NullLogger(), presentations: HistoryEventStoreFactory::presentationFactory());
        $sources = $this->createStub(RunHistorySourceProviderInterface::class);
        $sources->method('historySource')->willReturn(new RunHistorySourceDTO($log, '/nonexistent/events.jsonl'));
        $handler = new ApplyShellCommandHandler(
            new EventFactory(),
            new InMemoryEventStore(),
            AttributeSerializerValidatorTestFactory::serializer(),
            $sources,
        );
        $state = new RunState(
            runId: 'run',
            status: RunStatus::Failed,
            turnNo: 1,
            lastSeq: 3,
            messages: [
                new AgentMessage('user', [['type' => 'text', 'text' => 'Go.']]),
                new AgentMessage('assistant', [], metadata: ['tool_calls' => [['id' => 'call-1', 'name' => 'read', 'arguments' => ['path' => 'a']]]]),
            ],
            model: 'test/model',
        );
        $result = $handler->handle(
            new ApplyShellCommand('run', 1, 'step-1', 1, 'shell-key', '!ls'),
            $state,
        );

        $event = $result->events[0];
        $this->assertSame(RunEventTypeEnum::AgentCommandRejected->value, $event->type);
        $expectedText = "Message not sent: The last run failed before a tool call returned its result. Run /repair, then send the message again.\n\n!ls";

        // Live projection
        $liveRuntime = $this->mapper->toRuntimeEvent($event);
        $this->assertNotNull($liveRuntime);
        $this->projector->accept($liveRuntime);
        $liveBlocks = $this->projector->blocks();
        $this->assertCount(1, $liveBlocks);
        $this->assertSame(TranscriptBlockKindEnum::Error, $liveBlocks[0]->kind);
        $this->assertSame($expectedText, $liveBlocks[0]->text);

        // Reopen replay projection (JSON round-trip as stored in events.jsonl -> fresh projector)
        $normalizer = new EventPayloadNormalizer();
        $replayedEvent = $normalizer->denormalizeRunEvent(
            json_decode(json_encode($normalizer->normalizeRunEvent($event), \JSON_THROW_ON_ERROR), true, flags: \JSON_THROW_ON_ERROR),
        );
        $this->assertNotNull($replayedEvent);
        $reopenedDispatcher = new EventDispatcher();
        $reopenedDispatcher->addSubscriber(new UserMessageProjectionSubscriber());
        $reopenedProjector = new TranscriptProjector($reopenedDispatcher, new TranscriptProjectionState());
        $reopenedRuntime = $this->mapper->toRuntimeEvent($replayedEvent);
        $this->assertNotNull($reopenedRuntime);
        $reopenedProjector->accept($reopenedRuntime);
        $reopenedBlocks = $reopenedProjector->blocks();
        $this->assertCount(1, $reopenedBlocks);
        $this->assertSame(TranscriptBlockKindEnum::Error, $reopenedBlocks[0]->kind);
        $this->assertSame($expectedText, $reopenedBlocks[0]->text);
    }

    public function testQueuedMessagesDroppedByCancelAndNonMessageRejectionsProduceNoBlock(): void
    {
        $store = new InMemoryCommandStore();
        $store->enqueue(new PendingCommand('run', CoreCommandKind::FollowUp, 'queued-follow-up', [
            'message' => ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'Queued follow-up.']]],
        ]));
        $store->enqueue(new PendingCommand('run', CoreCommandKind::Steer, 'queued-steer', [
            'message' => ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'Queued steer.']]],
        ]));

        $handler = $this->applyCommandHandler($store);
        $cancelResult = $handler->handle(
            new ApplyCommand('run', 1, 'cancel-step', 1, 'cancel-key', CoreCommandKind::Cancel, ['reason' => 'Stop.']),
            new RunState('run', RunStatus::Running, turnNo: 1, lastSeq: 3, model: 'test/model'),
        );

        $rejectedEvents = array_values(array_filter(
            $cancelResult->events,
            static fn (RunEvent $event): bool => RunEventTypeEnum::AgentCommandRejected->value === $event->type,
        ));
        $this->assertCount(2, $rejectedEvents);
        foreach ($rejectedEvents as $rejected) {
            $this->assertArrayNotHasKey('message', $rejected->payload);
            $runtime = $this->mapper->toRuntimeEvent($rejected);
            if (null !== $runtime) {
                $this->projector->accept($runtime);
            }
        }

        // Rejections without a message payload or for non-user kinds also stay invisible.
        foreach ([
            new RunEvent('run', 10, 1, RunEventTypeEnum::AgentCommandRejected->value, ['kind' => CoreCommandKind::AppendMessage, 'reason' => 'Mailbox full.', 'message' => ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'Host note']]]]),
            new RunEvent('run', 11, 1, RunEventTypeEnum::AgentCommandRejected->value, ['kind' => CoreCommandKind::FollowUp, 'reason' => 'Retired by policy.']),
            new RunEvent('run', 12, 1, RunEventTypeEnum::AgentCommandRejected->value, ['kind' => CoreCommandKind::Cancel, 'reason' => 'Already terminal.']),
            new RunEvent('run', 13, 1, RunEventTypeEnum::AgentCommandRejected->value, ['kind' => 'shell_command', 'reason' => 'Missing text.']),
        ] as $event) {
            $runtime = $this->mapper->toRuntimeEvent($event);
            if (null !== $runtime) {
                $this->projector->accept($runtime);
            }
        }

        $this->assertSame([], $this->projector->blocks());
    }

    private function applyCommandHandler(InMemoryCommandStore $store): ApplyCommandHandler
    {
        return new ApplyCommandHandler(
            commandStore: $store,
            eventFactory: new EventFactory(),
            messageNormalizer: new AgentMessageNormalizer(),
            toolBatchCollector: new ToolBatchCollector(new TestToolBatchStore()),
            logger: new NullLogger(),
            serializer: AttributeSerializerValidatorTestFactory::serializer(),
        );
    }
}
