<?php

declare(strict_types=1);

namespace Ineersa\Tests\Tui\Runtime;

use Doctrine\ORM\EntityManagerInterface;
use Ineersa\AgentCore\Application\Pipeline\ToolExecutionEndPayloadCodec;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Tests\Support\AttributeSerializerValidatorTestFactory;
use Ineersa\CodingAgent\Config\Ai\AiConfig;
use Ineersa\CodingAgent\Config\Ai\HatfieldModelCatalog;
use Ineersa\CodingAgent\Config\AppConfig;
use Ineersa\CodingAgent\Config\LoggingConfig;
use Ineersa\CodingAgent\Config\ModelResolver;
use Ineersa\CodingAgent\Config\TuiConfig;
use Ineersa\CodingAgent\Runtime\Projection\SubagentProgressDisplayFormatter;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptProjectionState;
use Ineersa\CodingAgent\Runtime\ProjectionPipeline\AssistantStreamProjectionSubscriber;
use Ineersa\CodingAgent\Runtime\ProjectionPipeline\CancellationProjectionSubscriber;
use Ineersa\CodingAgent\Runtime\ProjectionPipeline\HitlProjectionSubscriber;
use Ineersa\CodingAgent\Runtime\ProjectionPipeline\RunLifecycleProjectionSubscriber;
use Ineersa\CodingAgent\Runtime\ProjectionPipeline\ToolProjectionSubscriber;
use Ineersa\CodingAgent\Runtime\ProjectionPipeline\TranscriptProjector;
use Ineersa\CodingAgent\Runtime\ProjectionPipeline\UserMessageProjectionSubscriber;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEvent;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventMapper;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventTypeEnum;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Tests\Support\SubagentProgressSerializerTestSupport;
use Ineersa\Tui\Runtime\RunActivityStateEnum;
use Ineersa\Tui\Runtime\TuiRuntimeEventApplier;
use Ineersa\Tui\Runtime\TuiSessionState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;

/**
 * @covers \Ineersa\Tui\Runtime\TuiRuntimeEventApplier
 */
final class TuiRuntimeEventApplierTest extends TestCase
{
    private string $projectDir = '';

    protected function tearDown(): void
    {
        if ('' !== $this->projectDir && is_dir($this->projectDir)) {
            $this->rmDir($this->projectDir);
        }
        parent::tearDown();
    }

    public function testAgentNotificationDoesNotSubmitHumanActivityOrAlterPendingHumanInput(): void
    {
        $mapper = new RuntimeEventMapper(new EventDispatcher(), new ToolExecutionEndPayloadCodec(AttributeSerializerValidatorTestFactory::serializer()), AttributeSerializerValidatorTestFactory::serializer());
        $applier = $this->buildApplier();
        foreach (['agent_steer', 'notify_parent'] as $tool) {
            $event = $mapper->toRuntimeEvent(new RunEvent('run-agent', 12, 1, 'agent_command_applied', [
                'kind' => 'append_message', 'idempotency_key' => 'submission',
                'message' => ['role' => 'agent_communication', 'content' => [['type' => 'text', 'text' => 'Agent-authored guidance']],
                    'metadata' => ['agent_communication' => ['identity' => 'submission', 'tool_name' => $tool, 'source_run_id' => 'source']]],
            ]));
            $this->assertNotNull($event);
            foreach ([RunActivityStateEnum::Completed, RunActivityStateEnum::WaitingHuman, RunActivityStateEnum::Running] as $activity) {
                $state = new TuiSessionState('run-agent', true);
                $state->activity = $activity;
                $state->queuedUserMessages = ['submission' => 'Real pending human text'];
                $applier->apply($state, $event);
                $this->assertSame($activity, $state->activity);
                $this->assertSame(['submission' => 'Real pending human text'], $state->queuedUserMessages);
            }
        }
    }

    public function testOnlyLiveSessionEvidenceSuppliesTheLastModel(): void
    {
        $applier = $this->buildApplier();
        $state = new TuiSessionState('1', true);
        $state->footerModel = 'one/chosen';
        $completed = new RuntimeEvent('assistant.message_completed', '1', 1, ['model' => 'two/chosen', 'reasoning' => 'medium']);
        $applier->apply($state, $completed, replayMode: true);
        $this->assertNull($state->footerInvocation);
        $applier->apply($state, new RuntimeEvent('assistant.message_started', 'child', 0, ['model' => 'child/model']));
        $this->assertNull($state->footerInvocation);
        $applier->apply($state, $completed);
        $this->assertSame('two/chosen', $state->footerInvocation?->model);
        $this->assertSame('medium', $state->footerInvocation->reasoning);
        $this->assertTrue($state->footerInvocation->completed);
        $this->assertSame('one/chosen', $state->footerModel);
        $applier->apply($state, new RuntimeEvent(RuntimeEventTypeEnum::RunHistoryPositionChanged->value, '1', 2));
        $this->assertNull($state->footerInvocation);
        $applier->apply($state, $completed);
        $state->beginBootstrapAttach();
        $this->assertNull($state->footerInvocation);
        $applier->apply($state, $completed);
        $this->assertNull($state->footerInvocation);
    }

    public function testMissingInvocationReasoningDoesNotFabricateAClampedLevel(): void
    {
        $raw = [
            'ai' => [
                'default_model' => 'demo/thinker',
                'providers' => [
                    'demo' => [
                        'type' => 'generic',
                        'enabled' => true,
                        'base_url' => 'http://127.0.0.1:9000/v1',
                        'models' => [
                            'thinker' => [
                                'id' => 'thinker',
                                'name' => 'Thinker',
                                'context_window' => 128000,
                                'max_tokens' => 8192,
                                'input' => ['text'],
                                'reasoning' => true,
                                'thinking_level_map' => ['low' => 'low', 'high' => 'high'],
                            ],
                        ],
                    ],
                ],
            ],
        ];
        $ai = AiConfig::optionalFromArray($raw);
        $appConfig = new AppConfig(
            tui: new TuiConfig(theme: 'default'),
            logging: new LoggingConfig(),
            ai: $ai,
            raw: $raw,
            catalog: null !== $ai ? new HatfieldModelCatalog($ai) : null,
        );
        $sessionStore = new HatfieldSessionStore($appConfig, $this->createStub(EntityManagerInterface::class), new EventDispatcher(), new LockFactory(new FlockStore()));
        $resolver = new ModelResolver($appConfig, $sessionStore, new NullLogger());
        $applier = new TuiRuntimeEventApplier($this->buildProjector(), SubagentProgressSerializerTestSupport::denormalizer(), $resolver);
        $state = new TuiSessionState('1', true);

        $applier->apply($state, new RuntimeEvent('assistant.message_started', '1', 0, ['model' => 'demo/thinker', 'reasoning' => '']));
        $this->assertSame('', $state->footerInvocation?->reasoning, 'Missing/blank reasoning must stay unknown instead of clamping to the highest level.');

        $applier->apply($state, new RuntimeEvent('assistant.message_completed', '1', 1, ['model' => 'demo/thinker', 'reasoning' => 'xhigh']));
        $this->assertSame('high', $state->footerInvocation?->reasoning);
    }

    public function testAnInterruptedRequestDoesNotRemainActive(): void
    {
        foreach ([RuntimeEventTypeEnum::LlmRequestRetrying, RuntimeEventTypeEnum::RunCancelled, RuntimeEventTypeEnum::AssistantMessageFailed] as $end) {
            $applier = $this->buildApplier();
            $state = new TuiSessionState('1');
            $start = new RuntimeEvent('assistant.message_started', '1', 0, ['model' => 'one/active']);
            $applier->apply($state, $start);
            $this->assertSame('one/active', $state->footerInvocation?->model);
            $applier->apply($state, new RuntimeEvent($end->value, '1', 1));
            $this->assertNull($state->footerInvocation);
            if ($state->activity->isTerminal()) {
                $applier->apply($state, $start);
                $this->assertNull($state->footerInvocation);
            }
        }
    }

    public function testRunHistoryPositionChangedClearsStaleQueuedUserMessages(): void
    {
        // Thesis: without clearing queuedUserMessages on RunHistoryPositionChanged, history select/resume
        // leaves discarded-tail ⏳ pending lines visible above the editor.
        $applier = $this->buildApplier();
        $state = new TuiSessionState('run-history-position', true);
        $state->queuedUserMessages = ['ik-discarded' => 'Want to test bash in parallel'];

        $applier->apply($state, new RuntimeEvent(
            type: RuntimeEventTypeEnum::RunHistoryPositionChanged->value,
            runId: 'run-history-position',
            seq: 10,
            payload: ['turn_no' => 2],
        ), replayMode: true);

        $this->assertSame([], $state->queuedUserMessages);
        $this->assertSame(RunActivityStateEnum::Idle, $state->activity);
    }

    public function testLlmRequestRetryingSetsWorkingMessageAndStreamStartClearsIt(): void
    {
        $applier = $this->buildApplier();
        $state = new TuiSessionState('run-retry', true);

        $applier->apply($state, new RuntimeEvent(
            type: RuntimeEventTypeEnum::LlmRequestRetrying->value,
            runId: 'run-retry',
            seq: 0,
            payload: [
                'attempt' => 2,
                'max_attempts' => 5,
                'delay_ms' => 1000,
                'reason' => 'LLM provider request timed out.',
            ],
        ));

        $this->assertSame(
            'Retrying LLM 2/5 in 1.0s — LLM provider request timed out.',
            $state->llmRetryWorkingMessage,
        );

        $applier->apply($state, new RuntimeEvent(
            type: RuntimeEventTypeEnum::AssistantMessageStarted->value,
            runId: 'run-retry',
            seq: 0,
            payload: [],
        ));

        $this->assertNull($state->llmRetryWorkingMessage);
    }

    public function testRunCancelledClearsPendingQueuedUserMessages(): void
    {
        // Thesis: cancel terminalizes the turn; still-queued commands must not linger as ⏳.
        $applier = $this->buildApplier();
        $state = new TuiSessionState('run-cancel', true);
        $state->queuedUserMessages = ['ik-pending' => 'queued during active run'];

        $applier->apply($state, new RuntimeEvent(
            type: RuntimeEventTypeEnum::RunCancelled->value,
            runId: 'run-cancel',
            seq: 5,
            payload: [],
        ), replayMode: true);

        $this->assertSame([], $state->queuedUserMessages);
        $this->assertSame(RunActivityStateEnum::Cancelled, $state->activity);
    }

    #[DataProvider('compactionTerminalEvents')]
    public function testCompactionBusyStateClearsOnFailureOrTermination(string $type, RunActivityStateEnum $expected): void
    {
        $state = new TuiSessionState('run-compaction-terminal');
        $state->isCompacting = true;
        $state->activity = RunActivityStateEnum::Compacting;

        $this->buildApplier()->apply($state, new RuntimeEvent(
            type: $type, runId: 'run-compaction-terminal', seq: 5,
        ));

        $this->assertFalse($state->isCompacting);
        $this->assertSame($expected, $state->activity);
    }

    /** @return iterable<string, array{string, RunActivityStateEnum}> */
    public static function compactionTerminalEvents(): iterable
    {
        yield 'compaction failed' => ['compaction.failed', RunActivityStateEnum::Completed];
        yield 'run cancelled' => ['run.cancelled', RunActivityStateEnum::Cancelled];
        yield 'run failed' => ['run.failed', RunActivityStateEnum::Failed];
    }

    public function testPostCancelSeqZeroToolCallDoesNotAddGhostTranscriptBlock(): void
    {
        $applier = $this->buildApplier();
        $state = new TuiSessionState('run-ghost', true);

        $applier->apply($state, new RuntimeEvent(
            type: RuntimeEventTypeEnum::RunCancelled->value,
            runId: 'run-ghost',
            seq: 10,
            payload: ['reason' => 'cancelled'],
        ));
        $this->assertSame(RunActivityStateEnum::Cancelled, $state->activity);
        $applier->drainProjectedChanges();

        $applier->apply($state, new RuntimeEvent(
            type: RuntimeEventTypeEnum::ToolCallStarted->value,
            runId: 'run-ghost',
            seq: 0,
            payload: [
                'tool_call_id' => 'call_ghost',
                'tool_name' => 'bash',
            ],
        ));

        $this->assertSame(RunActivityStateEnum::Cancelled, $state->activity);
        $changes = $applier->drainProjectedChanges();
        $this->assertSame([], $changes->upserts);
        $this->assertSame([], $changes->removals);
    }

    public function testRejectedShellCommandOnFailedRunKeepsFailedActivityWithoutStartingWait(): void
    {
        $serializer = AttributeSerializerValidatorTestFactory::serializer();
        $mapper = new RuntimeEventMapper(new EventDispatcher(), new ToolExecutionEndPayloadCodec($serializer), $serializer);
        $applier = $this->buildApplier();
        $state = new TuiSessionState('run-failed-shell', true);
        $state->activity = RunActivityStateEnum::Failed;

        // ShellCommandHandler emits a transient seq=0 run.started before ApplyShellCommandHandler rejects.
        $applier->apply($state, new RuntimeEvent(
            type: RuntimeEventTypeEnum::RunStarted->value,
            runId: 'run-failed-shell',
            seq: 0,
            payload: ['kind' => 'shell'],
        ));
        $rejected = $mapper->toRuntimeEvent(new RunEvent(
            runId: 'run-failed-shell',
            seq: 6,
            turnNo: 1,
            type: 'agent_command_rejected',
            payload: [
                'kind' => 'shell_command',
                'reason' => 'The last run failed before a tool call returned its result. Run /repair, then send the message again.',
                'idempotency_key' => 'shell-key',
                'text' => '!ls',
            ],
        ));
        $this->assertNotNull($rejected);
        $applier->apply($state, $rejected);

        $this->assertSame(RunActivityStateEnum::Failed, $state->activity);
        $this->assertNull($state->activeSince);
        $this->assertSame([], $state->queuedUserMessages);
        $changes = $applier->drainProjectedChanges();
        $this->assertCount(1, $changes->upserts);
        $this->assertStringContainsString('Message not sent:', $changes->upserts[0]->text);
        $this->assertStringContainsString('/repair', $changes->upserts[0]->text);
        $this->assertStringContainsString('!ls', $changes->upserts[0]->text);
    }

    public function testIdleFollowUpQueuedEventDoesNotPopulatePendingQueue(): void
    {
        // Thesis: idle follow_up should not emit user.message_queued (no ⏳ flicker).
        $mapper = new RuntimeEventMapper(new EventDispatcher(), new ToolExecutionEndPayloadCodec(AttributeSerializerValidatorTestFactory::serializer()), AttributeSerializerValidatorTestFactory::serializer());
        $runEvent = new RunEvent(
            runId: 'run-fu',
            seq: 2,
            turnNo: 1,
            type: 'agent_command_queued',
            payload: [
                'kind' => 'follow_up',
                'idempotency_key' => 'ik-follow',
                'text' => 'Next prompt',
            ],
        );

        $this->assertNull($mapper->toRuntimeEvent($runEvent));
    }

    public function testPresentMalformedSubagentProgressPropagates(): void
    {
        $applier = $this->buildApplier();
        $state = new TuiSessionState('run-progress-bad', true);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('subagent_progress payload must be an array when present.');
        $applier->apply($state, new RuntimeEvent(
            type: RuntimeEventTypeEnum::ToolExecutionOutputDelta->value,
            runId: 'run-progress-bad',
            seq: 1,
            payload: [
                'tool_call_id' => 'call_bad',
                'tool_name' => 'subagent',
                'subagent_progress' => 'nope',
            ],
        ));
    }

    public function testPresentCanonicalProgressIngestsLiveCatalog(): void
    {
        $applier = $this->buildApplier();
        $state = new TuiSessionState('run-progress-ok', true);

        $applier->apply($state, new RuntimeEvent(
            type: RuntimeEventTypeEnum::ToolExecutionOutputDelta->value,
            runId: 'run-progress-ok',
            seq: 1,
            payload: [
                'tool_call_id' => 'call_ok',
                'tool_name' => 'subagent',
                'subagent_progress' => SubagentProgressSerializerTestSupport::canonicalSingleWire(
                    agentName: 'scout',
                    artifactId: 'agent_live',
                    agentRunId: 'child-live-1',
                    taskSummary: 'Live catalog',
                ),
            ],
        ));

        $items = $state->subagentLiveCatalog->all();
        $this->assertCount(1, $items);
        $this->assertSame('agent_live', $items[0]->artifactId);
        $this->assertSame('scout', $items[0]->agentName);
        $this->assertSame('test/model', $items[0]->model);
        $this->assertSame('medium', $items[0]->reasoning);
    }

    private function buildApplier(): TuiRuntimeEventApplier
    {
        return new TuiRuntimeEventApplier($this->buildProjector(), SubagentProgressSerializerTestSupport::denormalizer(), null);
    }

    private function buildProjector(): TranscriptProjector
    {
        $dispatcher = new EventDispatcher();
        $state = new TranscriptProjectionState();
        $dispatcher->addSubscriber(new UserMessageProjectionSubscriber());
        $dispatcher->addSubscriber(new AssistantStreamProjectionSubscriber());
        $dispatcher->addSubscriber(new ToolProjectionSubscriber(new SubagentProgressDisplayFormatter(), SubagentProgressSerializerTestSupport::denormalizer()));
        $dispatcher->addSubscriber(new HitlProjectionSubscriber());
        $dispatcher->addSubscriber(new CancellationProjectionSubscriber());
        $dispatcher->addSubscriber(new RunLifecycleProjectionSubscriber());

        return new TranscriptProjector($dispatcher, $state);
    }

    private function rmDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = scandir($dir);
        if (false === $items) {
            return;
        }
        foreach ($items as $item) {
            if ('.' === $item || '..' === $item) {
                continue;
            }
            $path = $dir.'/'.$item;
            if (is_dir($path)) {
                $this->rmDir($path);
            } else {
                unlink($path);
            }
        }
        rmdir($dir);
    }
}
