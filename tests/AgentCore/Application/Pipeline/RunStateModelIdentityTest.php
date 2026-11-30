<?php

declare(strict_types=1);

namespace Ineersa\AgentCore\Tests\Application\Pipeline;

use Ineersa\AgentCore\Application\Handler\RunTracer;
use Ineersa\AgentCore\Application\Pipeline\AdvanceRunHandler;
use Ineersa\AgentCore\Application\Pipeline\CommandMailboxPolicy;
use Ineersa\AgentCore\Application\Pipeline\RunContextAppender;
use Ineersa\AgentCore\Application\Pipeline\StartRunHandler;
use Ineersa\AgentCore\Application\Pipeline\ToolExecutionEndPayloadCodec;
use Ineersa\AgentCore\Application\Replay\ReplayAssistantMessageFactory;
use Ineersa\AgentCore\Application\Replay\RunStateReducer;
use Ineersa\AgentCore\Contract\Compaction\PreLlmCompactionGuardInterface;
use Ineersa\AgentCore\Domain\Event\EventFactory;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Domain\Event\RunEventTypeEnum;
use Ineersa\AgentCore\Domain\Message\AdvanceRun;
use Ineersa\AgentCore\Domain\Message\AgentMessageNormalizer;
use Ineersa\AgentCore\Domain\Message\CompactRun;
use Ineersa\AgentCore\Domain\Message\ExecuteLlmStep;
use Ineersa\AgentCore\Domain\Run\RunMetadata;
use Ineersa\AgentCore\Domain\Run\RunState;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\AgentCore\Tests\Support\AttributeSerializerValidatorTestFactory;
use Ineersa\AgentCore\Tests\Support\Builder\StartRunMessageBuilder;
use Ineersa\AgentCore\Tests\Support\InMemoryCommandStore;
use Ineersa\AgentCore\Tests\Support\InMemoryDeferredToolCompletionRepository;
use Ineersa\AgentCore\Tests\Support\TestSerializerFactory;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Execution identity is resolved at the provider boundary, not scheduled from
 * RunState.  RunState.model remains a run_started replay projection for resume
 * display and diagnostics, but AdvanceRun schedules
 * {@see ExecuteLlmStep} without any model snapshot: the current session
 * metadata wins for ordinary turns (session-41 regression: DB said Sol/high,
 * historical run_started said Grok/minimal — execution must use Sol/high).
 */
final class RunStateModelIdentityTest extends TestCase
{
    public function testRunStartedModelReplaysIntoStateButSchedulingCarriesNoModel(): void
    {
        $runId = 'run-model-1';
        $events = [
            new RunEvent(
                runId: $runId,
                seq: 1,
                turnNo: 0,
                type: RunEventTypeEnum::RunStarted->value,
                payload: [
                    'step_id' => 'start',
                    'payload' => [
                        'messages' => [],
                        'metadata' => ['model' => 'deepseek/deepseek-v4-flash'],
                    ],
                ],
            ),
        ];

        $state = (new RunStateReducer(AttributeSerializerValidatorTestFactory::denormalizer(), new ToolExecutionEndPayloadCodec(AttributeSerializerValidatorTestFactory::serializer()), messageNormalizer: new AgentMessageNormalizer(), assistantMessageFactory: new ReplayAssistantMessageFactory()))->replay(RunState::queued($runId), $events);
        $this->assertSame('deepseek/deepseek-v4-flash', $state->model, 'Historical model still replays for diagnostics.');
        $this->assertNull($state->parentRunId);

        $commandStore = new InMemoryCommandStore();
        $handler = new AdvanceRunHandler(new InMemoryDeferredToolCompletionRepository(),
            commandMailboxPolicy: new CommandMailboxPolicy(
                commandStore: $commandStore,
            ),
            eventFactory: new EventFactory(),
            tracer: new RunTracer(new NullLogger()),
            preLlmCompactionGuard: $this->createStub(PreLlmCompactionGuardInterface::class),
            contextAppender: new RunContextAppender(),
        );
        $result = $handler->handle(
            new AdvanceRun($runId, 0, 'adv-1', 1, 'ik-1'),
            $state,
        );

        $step = null;
        foreach ($result->effects as $effect) {
            if ($effect instanceof ExecuteLlmStep) {
                $step = $effect;
            }
        }
        $this->assertInstanceOf(ExecuteLlmStep::class, $step);
        $this->assertFalse(property_exists($step, 'model'), 'Scheduling must not snapshot RunState model.');
        $this->assertSame('deepseek/deepseek-v4-flash', $result->nextState?->model, 'Replay projection stays intact.');
    }

    public function testRunStartedChildParentRunIdReplaysIntoState(): void
    {
        $runId = 'child-model-1';
        $events = [
            new RunEvent(
                runId: $runId,
                seq: 1,
                turnNo: 0,
                type: RunEventTypeEnum::RunStarted->value,
                payload: [
                    'step_id' => 'start',
                    'payload' => [
                        'messages' => [],
                        'metadata' => [
                            'model' => 'deepseek/deepseek-v4-flash',
                            'session' => [
                                'kind' => 'agent_child',
                                'parent_run_id' => 'parent-9',
                                'agent_name' => 'scout',
                                'artifact_id' => 'agent_child1',
                            ],
                        ],
                    ],
                ],
            ),
        ];

        $state = (new RunStateReducer(AttributeSerializerValidatorTestFactory::denormalizer(), new ToolExecutionEndPayloadCodec(AttributeSerializerValidatorTestFactory::serializer()), messageNormalizer: new AgentMessageNormalizer(), assistantMessageFactory: new ReplayAssistantMessageFactory()))->replay(RunState::queued($runId), $events);
        $this->assertSame('parent-9', $state->parentRunId);
        $this->assertSame('deepseek/deepseek-v4-flash', $state->model);
    }

    public function testReplayRejectsChildWithoutParentRunId(): void
    {
        $event = new RunEvent(
            runId: 'child-replay-invalid',
            seq: 1,
            turnNo: 0,
            type: RunEventTypeEnum::RunStarted->value,
            payload: [
                'step_id' => 'start',
                'payload' => [
                    'messages' => [],
                    'metadata' => [
                        'model' => 'deepseek/deepseek-v4-flash',
                        'session' => ['kind' => 'agent_child'],
                    ],
                ],
            ],
        );
        $reducer = new RunStateReducer(
            AttributeSerializerValidatorTestFactory::denormalizer(),
            new ToolExecutionEndPayloadCodec(AttributeSerializerValidatorTestFactory::serializer()),
            messageNormalizer: new AgentMessageNormalizer(),
            assistantMessageFactory: new ReplayAssistantMessageFactory(),
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('agent_child session.parent_run_id is required and must be non-blank');

        $reducer->replay(RunState::queued('child-replay-invalid'), [$event]);
    }

    public function testLiveStartAndReplayAgreeOnChildParentRunId(): void
    {
        $handler = new StartRunHandler(
            eventFactory: new EventFactory(),
            normalizer: TestSerializerFactory::normalizer(),
        );
        $message = StartRunMessageBuilder::create('child-parity-1')
            ->withMetadata(new RunMetadata(
                session: [
                    'kind' => 'agent_child',
                    'parent_run_id' => 'parent-parity-9',
                    'agent_name' => 'scout',
                    'artifact_id' => 'agent_child1',
                ],
                model: 'deepseek/deepseek-v4-flash',
                reasoning: 'medium',
                toolsScope: ['allowed_tools' => ['read']],
            ))
            ->build();

        $live = $handler->handle($message, RunState::queued('child-parity-1'));
        $this->assertNotNull($live->nextState);
        $this->assertSame('parent-parity-9', $live->nextState->parentRunId);

        $replayed = (new RunStateReducer(
            AttributeSerializerValidatorTestFactory::denormalizer(),
            new ToolExecutionEndPayloadCodec(AttributeSerializerValidatorTestFactory::serializer()),
            messageNormalizer: new AgentMessageNormalizer(),
            assistantMessageFactory: new ReplayAssistantMessageFactory(),
        ))->replay(RunState::queued('child-parity-1'), $live->events);

        $this->assertSame($live->nextState->parentRunId, $replayed->parentRunId);
        $this->assertSame($live->nextState->model, $replayed->model);
    }

    public function testTurnAdvancedReplaysCommittedAdvanceToken(): void
    {
        $state = (new RunStateReducer(AttributeSerializerValidatorTestFactory::denormalizer(), new ToolExecutionEndPayloadCodec(AttributeSerializerValidatorTestFactory::serializer()), messageNormalizer: new AgentMessageNormalizer(), assistantMessageFactory: new ReplayAssistantMessageFactory()))->replay(
            RunState::queued('run-advance-replay'),
            [new RunEvent(
                runId: 'run-advance-replay',
                seq: 1,
                turnNo: 1,
                type: RunEventTypeEnum::TurnAdvanced->value,
                payload: [
                    'turn_no' => 1,
                    'step_id' => 'llm-step-1',
                    'operation_idempotency_key' => 'llm-key-1',
                    'advance_idempotency_key' => 'advance-key-1',
                ],
            )],
        );

        $this->assertSame('advance-key-1', $state->lastAppliedAdvanceKey);
    }

    public function testAutoCompactionRequestReplaysAdvanceTokenAndRejectsRedelivery(): void
    {
        $guard = $this->createStub(PreLlmCompactionGuardInterface::class);
        $guard->method('shouldCompactBeforeLlmStep')->willReturn(true);
        $handler = new AdvanceRunHandler(new InMemoryDeferredToolCompletionRepository(),
            commandMailboxPolicy: new CommandMailboxPolicy(new InMemoryCommandStore()),
            eventFactory: new EventFactory(),
            tracer: new RunTracer(new NullLogger()),
            preLlmCompactionGuard: $guard,
            contextAppender: new RunContextAppender(),
        );
        $state = new RunState(runId: 'run-auto-compact', status: RunStatus::Running);
        $advance = new AdvanceRun('run-auto-compact', 0, 'advance-1', 1, 'advance-key-1');

        $started = $handler->handle($advance, $state);
        $this->assertContainsOnlyInstancesOf(CompactRun::class, $started->effects);
        $replayed = (new RunStateReducer(AttributeSerializerValidatorTestFactory::denormalizer(), new ToolExecutionEndPayloadCodec(AttributeSerializerValidatorTestFactory::serializer()), messageNormalizer: new AgentMessageNormalizer(), assistantMessageFactory: new ReplayAssistantMessageFactory()))->replay($state, $started->events);

        $this->assertSame('advance-key-1', $replayed->lastAppliedAdvanceKey);
        $redelivery = $handler->handle($advance, $replayed);
        $this->assertNull($redelivery->nextState);
        $this->assertSame([], $redelivery->effects);
    }

    public function testHistoricalCompactionStartWithoutOperationKeyReplaysTerminalEventSafely(): void
    {
        $state = (new RunStateReducer(AttributeSerializerValidatorTestFactory::denormalizer(), new ToolExecutionEndPayloadCodec(AttributeSerializerValidatorTestFactory::serializer()), messageNormalizer: new AgentMessageNormalizer(), assistantMessageFactory: new ReplayAssistantMessageFactory()))->replay(
            RunState::queued('run-legacy-compaction'),
            [
                new RunEvent(
                    runId: 'run-legacy-compaction', seq: 1, turnNo: 0,
                    type: RunEventTypeEnum::ContextCompactionStarted->value,
                    payload: ['step_id' => 'compact-1'],
                ),
                new RunEvent(
                    runId: 'run-legacy-compaction', seq: 2, turnNo: 0,
                    type: RunEventTypeEnum::ContextCompacted->value,
                    payload: ['messages' => [], 'trigger' => 'manual'],
                ),
            ],
        );

        $this->assertSame(RunStatus::Completed, $state->status);
        $this->assertNull($state->lastAppliedCompactionKey);
    }

    public function testMissingRunModelSchedulesWithNoModelInsteadOfFailingClosed(): void
    {
        $runId = 'run-model-missing';
        $state = new RunState(runId: $runId, status: RunStatus::Running, model: null);
        $handler = new AdvanceRunHandler(new InMemoryDeferredToolCompletionRepository(),
            commandMailboxPolicy: new CommandMailboxPolicy(
                commandStore: new InMemoryCommandStore(),
            ),
            eventFactory: new EventFactory(),
            tracer: new RunTracer(new NullLogger()),
            preLlmCompactionGuard: $this->createStub(PreLlmCompactionGuardInterface::class),
            contextAppender: new RunContextAppender(),
        );
        $result = $handler->handle(new AdvanceRun($runId, 0, 'adv-missing', 1, 'ik-missing'), $state);

        $step = null;
        foreach ($result->effects as $effect) {
            if ($effect instanceof ExecuteLlmStep) {
                $step = $effect;
            }
        }
        $this->assertInstanceOf(ExecuteLlmStep::class, $step);
        $this->assertFalse(property_exists($step, 'model'), 'Missing RunState model is not a scheduling failure: the provider boundary resolves it.');
    }
}
