<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Application\Pipeline;

use Ineersa\AgentCore\Application\Handler\ToolBatchCollector;
use Ineersa\AgentCore\Application\Pipeline\RefreshRunContextHandler;
use Ineersa\AgentCore\Application\Pipeline\StartRunHandler;
use Ineersa\AgentCore\Application\Pipeline\ToolCallExtractor;
use Ineersa\AgentCore\Application\Pipeline\ToolCallResultHandler;
use Ineersa\AgentCore\Application\Pipeline\ToolExecutionEndPayloadCodec;
use Ineersa\AgentCore\Application\Replay\ReplayAssistantMessageFactory;
use Ineersa\AgentCore\Application\Replay\RunStateReducer;
use Ineersa\AgentCore\Contract\EventStoreInterface;
use Ineersa\AgentCore\Domain\Event\EventFactory;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Domain\Event\RunEventTypeEnum;
use Ineersa\AgentCore\Domain\Message\AgentMessage;
use Ineersa\AgentCore\Domain\Message\AgentMessageNormalizer;
use Ineersa\AgentCore\Domain\Message\ApplyShellCommand;
use Ineersa\AgentCore\Domain\Message\ExecuteShellToolCall;
use Ineersa\AgentCore\Domain\Message\RefreshRunContext;
use Ineersa\AgentCore\Domain\Run\DTO\CurrentOperationDTO;
use Ineersa\AgentCore\Domain\Run\RunOperationalToolCallStatusEnum;
use Ineersa\AgentCore\Domain\Run\RunState;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\AgentCore\Domain\Run\ToolBatchIdentity;
use Ineersa\AgentCore\Schema\EventPayloadNormalizer;
use Ineersa\AgentCore\Tests\Support\AttributeSerializerValidatorTestFactory;
use Ineersa\AgentCore\Tests\Support\Builder\StartRunMessageBuilder;
use Ineersa\AgentCore\Tests\Support\Builder\ToolCallResultBuilder;
use Ineersa\AgentCore\Tests\Support\InMemoryEventStore;
use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\AgentCore\Tests\Support\TestToolBatchStore;
use Ineersa\CodingAgent\Application\Pipeline\ApplyShellCommandHandler;
use Ineersa\CodingAgent\Session\Contract\RunHistorySourceProviderInterface;
use Ineersa\CodingAgent\Session\EventLogMaxSeqBootstrapReader;
use Ineersa\CodingAgent\Session\FileRunSequenceAllocator;
use Ineersa\CodingAgent\Session\JsonlRunEventLog;
use Ineersa\CodingAgent\Session\RunHistorySourceDTO;
use Ineersa\CodingAgent\Tests\Support\HistoryEventStoreFactory;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;

/**
 * Thesis: direct bang shells become canonical turn-owned command+effect
 * events under RunMessageProcessor semantics. Pre-conversation shells stay
 * turn 0, active shells attach to the current turn, and terminal conversational
 * shells seed a new turn so retained-history discard can abandon them.
 */
#[CoversClass(ApplyShellCommandHandler::class)]
final class ApplyShellCommandHandlerTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = TestDirectoryIsolation::createProjectTempDir();
    }

    protected function tearDown(): void
    {
        TestDirectoryIsolation::removeDirectory($this->directory);
    }

    /**
     * @return iterable<string, array{
     *     status: RunStatus,
     *     turnNo: int,
     *     lastSeq: int,
     *     expectedOwningTurn: int,
     *     expectedCommandTurn: int,
     *     expectedStandalone: bool,
     *     expectedEventTypes: list<string>,
     *     expectedStatus: RunStatus
     * }>
     */
    public static function ownershipCases(): iterable
    {
        yield 'pre_conversation_queued' => [
            'status' => RunStatus::Queued,
            'turnNo' => 0,
            'lastSeq' => 0,
            'expectedOwningTurn' => 0,
            'expectedCommandTurn' => 0,
            'expectedStandalone' => true,
            'expectedEventTypes' => [
                RunEventTypeEnum::AgentCommandApplied->value,
                RunEventTypeEnum::ToolExecutionStart->value,
            ],
            'expectedStatus' => RunStatus::Running,
        ];

        yield 'active_current_turn' => [
            'status' => RunStatus::Running,
            'turnNo' => 2,
            'lastSeq' => 9,
            'expectedOwningTurn' => 2,
            'expectedCommandTurn' => 2,
            'expectedStandalone' => false,
            'expectedEventTypes' => [
                RunEventTypeEnum::AgentCommandApplied->value,
                RunEventTypeEnum::ToolExecutionStart->value,
            ],
            'expectedStatus' => RunStatus::Running,
        ];

        yield 'terminal_child_turn' => [
            'status' => RunStatus::Completed,
            'turnNo' => 1,
            'lastSeq' => 5,
            'expectedOwningTurn' => 6,
            'expectedCommandTurn' => 1,
            'expectedStandalone' => true,
            'expectedEventTypes' => [
                RunEventTypeEnum::AgentCommandApplied->value,
                RunEventTypeEnum::TurnAdvanced->value,
                RunEventTypeEnum::HistoryPositionSet->value,
                RunEventTypeEnum::ToolExecutionStart->value,
            ],
            'expectedStatus' => RunStatus::Running,
        ];

        yield 'cancelled_child_turn' => [
            'status' => RunStatus::Cancelled,
            'turnNo' => 1,
            'lastSeq' => 5,
            'expectedOwningTurn' => 6,
            'expectedCommandTurn' => 1,
            'expectedStandalone' => true,
            'expectedEventTypes' => [
                RunEventTypeEnum::AgentCommandApplied->value,
                RunEventTypeEnum::TurnAdvanced->value,
                RunEventTypeEnum::HistoryPositionSet->value,
                RunEventTypeEnum::ToolExecutionStart->value,
            ],
            'expectedStatus' => RunStatus::Running,
        ];

        yield 'failed_without_unfinished_tool_call' => [
            'status' => RunStatus::Failed,
            'turnNo' => 1,
            'lastSeq' => 5,
            'expectedOwningTurn' => 6,
            'expectedCommandTurn' => 1,
            'expectedStandalone' => true,
            'expectedEventTypes' => [
                RunEventTypeEnum::AgentCommandApplied->value,
                RunEventTypeEnum::TurnAdvanced->value,
                RunEventTypeEnum::HistoryPositionSet->value,
                RunEventTypeEnum::ToolExecutionStart->value,
            ],
            'expectedStatus' => RunStatus::Running,
        ];
    }

    /**
     * @param list<string> $expectedEventTypes
     */
    #[DataProvider('ownershipCases')]
    public function testOwnershipAndCanonicalEvents(
        RunStatus $status,
        int $turnNo,
        int $lastSeq,
        int $expectedOwningTurn,
        int $expectedCommandTurn,
        bool $expectedStandalone,
        array $expectedEventTypes,
        RunStatus $expectedStatus,
    ): void {
        $handler = new ApplyShellCommandHandler(new EventFactory(), new InMemoryEventStore(), AttributeSerializerValidatorTestFactory::create()[0], $this->sources());
        $rawInput = '!printf BANG_OWNERSHIP';
        $message = new ApplyShellCommand(
            runId: 'run-shell-1',
            turnNo: 0,
            stepId: 'shell-step-1',
            attempt: 1,
            idempotencyKey: 'shell-idem-1',
            rawInput: $rawInput,
        );
        $state = new RunState(
            runId: 'run-shell-1',
            status: $status,
            turnNo: $turnNo,
            lastSeq: $lastSeq,
            messages: [],
            activeStepId: 'existing-step',
            model: 'test-model');

        $result = $handler->handle($message, $state);

        $this->assertNotNull($result->nextState);
        $this->assertSame($expectedStatus, $result->nextState->status);
        $this->assertSame($expectedOwningTurn, $result->nextState->turnNo);
        $this->assertSame($lastSeq + \count($expectedEventTypes), $result->nextState->lastSeq);
        $this->assertSame($state->messages, $result->nextState->messages, 'Shell must not pollute model messages');
        $this->assertCount(1, $result->nextState->currentToolCalls);
        $liveToolCall = $result->nextState->currentToolCalls[0];
        $this->assertSame(ToolBatchIdentity::fromTurnAndStep($expectedOwningTurn, 'shell-step-1'), $liveToolCall->batchId);
        $this->assertSame('sh_'.hash('sha256', 'shell-idem-1'), $liveToolCall->toolCallId);
        $this->assertSame(RunOperationalToolCallStatusEnum::Running, $liveToolCall->status);
        $this->assertSame(1, $liveToolCall->attempt);

        $this->assertCount(\count($expectedEventTypes), $result->events);
        foreach ($expectedEventTypes as $index => $type) {
            $this->assertSame($type, $result->events[$index]->type);
        }

        $commandEvent = $result->events[0];
        $this->assertSame($expectedCommandTurn, $commandEvent->turnNo);
        $this->assertSame('shell_command', $commandEvent->payload['kind'] ?? null);
        $this->assertSame($rawInput, $commandEvent->payload['text'] ?? null);
        $this->assertSame('shell-idem-1', $commandEvent->payload['idempotency_key'] ?? null);
        $this->assertSame($expectedStandalone, $commandEvent->payload['standalone'] ?? null);
        $this->assertSame([
            'turn_no' => $expectedOwningTurn,
            'step_id' => 'shell-step-1',
            'attempt' => 1,
            'idempotency_key' => 'shell-idem-1',
        ], $commandEvent->payload['current_operation'] ?? null);

        $startEvent = $result->events[array_key_last($result->events)];
        $this->assertSame(RunEventTypeEnum::ToolExecutionStart->value, $startEvent->type);
        $this->assertSame($expectedOwningTurn, $startEvent->turnNo);
        $this->assertSame('sh_'.hash('sha256', 'shell-idem-1'), $startEvent->payload['tool_call_id'] ?? null);
        $this->assertSame('bash', $startEvent->payload['tool_name'] ?? null);
        $this->assertSame(0, $startEvent->payload['order_index'] ?? null);
        $this->assertSame(1, $startEvent->payload['attempt'] ?? null);
        $this->assertSame(['command' => 'printf BANG_OWNERSHIP'], $startEvent->payload['arguments'] ?? null);

        if (\count($expectedEventTypes) > 2) {
            $this->assertSame($expectedOwningTurn, $result->events[1]->payload['turn_no'] ?? null);
            $this->assertSame(1, $result->events[1]->payload['operation_attempt'] ?? null);
            $this->assertSame('shell-idem-1', $result->events[1]->payload['operation_idempotency_key'] ?? null);
            $this->assertSame($expectedOwningTurn, $result->events[2]->payload['position_turn_no'] ?? null);
            $this->assertSame('shell_command', $result->events[2]->payload['reason'] ?? null);
        }

        $this->assertCount(1, $result->effects);
        $this->assertInstanceOf(ExecuteShellToolCall::class, $result->effects[0]);
        $effect = $result->effects[0];
        $this->assertSame($expectedOwningTurn, $effect->turnNo());
        $this->assertSame('printf BANG_OWNERSHIP', $effect->commandText);
        $this->assertSame($expectedStandalone, $effect->standalone);
        $this->assertSame('sh_'.hash('sha256', 'shell-idem-1'), $effect->toolCallId);

        $replayed = (new RunStateReducer(AttributeSerializerValidatorTestFactory::denormalizer(), new ToolExecutionEndPayloadCodec(AttributeSerializerValidatorTestFactory::serializer()), messageNormalizer: new AgentMessageNormalizer(), assistantMessageFactory: new ReplayAssistantMessageFactory()))->replay(RunState::queued('run-shell-1'), $result->events);
        $this->assertCount(1, $replayed->currentToolCalls);
        $replayedToolCall = $replayed->currentToolCalls[0];
        $this->assertSame($liveToolCall->batchId, $replayedToolCall->batchId);
        $this->assertSame($liveToolCall->toolCallId, $replayedToolCall->toolCallId);
        $this->assertSame($liveToolCall->status, $replayedToolCall->status);
        $this->assertSame($liveToolCall->attempt, $replayedToolCall->attempt);

        if ($expectedStandalone) {
            $this->assertNotNull($replayed->currentOperation);
            $this->assertTrue($replayed->currentOperation->matches($expectedOwningTurn,
                'shell-step-1',
                1,
                'shell-idem-1',
            ));
        }
    }

    /** @return iterable<string, array{bool}> */
    public static function shellPendingMapCases(): iterable
    {
        yield 'standalone shell' => [false];
        yield 'shell attached to ordinary batch' => [true];
    }

    #[DataProvider('shellPendingMapCases')]
    public function testShellLifecycleReplayPreservesOrdinaryPendingMap(bool $attached): void
    {
        $runId = 'run-shell-pending-parity';
        $ordinaryPending = $attached ? ['ordinary-pending' => false, 'ordinary-done' => true] : [];
        $codec = new ToolExecutionEndPayloadCodec(AttributeSerializerValidatorTestFactory::serializer());
        $reducer = new RunStateReducer(AttributeSerializerValidatorTestFactory::denormalizer(), $codec, messageNormalizer: new AgentMessageNormalizer(), assistantMessageFactory: new ReplayAssistantMessageFactory());
        $prefix = [];
        if ($attached) {
            $ordinaryResult = ToolCallResultBuilder::success($runId)
                ->withTurnNo(1)->withStepId('ordinary-step')->withToolCallId('ordinary-done')->build();
            $prefix = [
                new RunEvent($runId, 1, 1, RunEventTypeEnum::TurnAdvanced->value, ['turn_no' => 1, 'step_id' => 'ordinary-step']),
                new RunEvent($runId, 2, 1, RunEventTypeEnum::LlmStepCompleted->value, [
                    'step_id' => 'ordinary-step', 'assistant_message' => ['role' => 'assistant', 'content' => [], 'tool_calls' => [
                        ['id' => 'ordinary-pending', 'name' => 'read', 'arguments' => [], 'order_index' => 0],
                        ['id' => 'ordinary-done', 'name' => 'read', 'arguments' => [], 'order_index' => 1],
                    ]],
                ]),
                new RunEvent($runId, 3, 1, RunEventTypeEnum::ToolExecutionEnd->value, $codec->toEventPayload($ordinaryResult)),
            ];
        }
        $state = $reducer->replay(new RunState(runId: $runId, status: RunStatus::Queued, model: 'test-model'), $prefix);
        $this->assertSame($ordinaryPending, $state->pendingToolCalls);
        $ordinaryTools = $state->currentToolCalls;
        $handler = new ApplyShellCommandHandler(new EventFactory(), new InMemoryEventStore(), AttributeSerializerValidatorTestFactory::create()[0], $this->sources());
        $start = $handler->handle(new ApplyShellCommand(
            runId: $runId, turnNo: $state->turnNo, stepId: 'shell-step', attempt: 1,
            idempotencyKey: 'shell-parity', rawInput: '!printf shell',
        ), $state);
        $this->assertNotNull($start->nextState);
        $replayedStart = $reducer->replay($state, [...$prefix, ...$start->events]);
        $this->assertSame($ordinaryPending, $start->nextState->pendingToolCalls);
        $this->assertSame($start->nextState->pendingToolCalls, $replayedStart->pendingToolCalls);
        $this->assertSame($start->nextState->pendingShellToolCalls, $replayedStart->pendingShellToolCalls);
        $this->assertEquals($start->nextState->currentToolCalls, $replayedStart->currentToolCalls);
        $shellId = 'sh_'.hash('sha256', 'shell-parity');
        $completion = ToolCallResultBuilder::success($runId)
            ->withTurnNo($start->nextState->turnNo)->withStepId('shell-step')->withToolCallId($shellId)
            ->withResult(['tool_name' => 'bash', 'content' => [['type' => 'text', 'text' => 'shell']]])->build();
        $resultHandler = new ToolCallResultHandler(
            toolBatchCollector: new ToolBatchCollector(new TestToolBatchStore()),
            eventFactory: new EventFactory(), toolCallExtractor: new ToolCallExtractor(),
            messageNormalizer: new AgentMessageNormalizer(),
            serializer: AttributeSerializerValidatorTestFactory::denormalizer(),
        );
        $end = $resultHandler->handle($completion, $start->nextState);
        $this->assertNotNull($end->nextState);
        $this->assertSame(RunEventTypeEnum::ToolExecutionEnd->value, $end->events[0]->type);
        $this->assertSame($shellId, $codec->fromEventPayload($end->events[0]->payload)->toolCallId);
        $replayedEnd = $reducer->replay($state, [...$prefix, ...$start->events, ...$end->events]);
        $this->assertSame($ordinaryPending, $end->nextState->pendingToolCalls);
        $this->assertSame($end->nextState->pendingToolCalls, $replayedEnd->pendingToolCalls);
        $this->assertSame([], $end->nextState->pendingShellToolCalls);
        $this->assertSame($end->nextState->pendingShellToolCalls, $replayedEnd->pendingShellToolCalls);
        $this->assertEquals($ordinaryTools, $end->nextState->currentToolCalls);
        $this->assertEquals($end->nextState->currentToolCalls, $replayedEnd->currentToolCalls);
    }

    #[DataProvider('startMessagesAfterShellOnlySession')]
    public function testShellOnlySessionResumedAndPromptedReplaysTheLiveMessages(array $prompt, array $expectedRoles): void
    {
        $runId = 'run-shell-only-resume';
        $serializer = AttributeSerializerValidatorTestFactory::denormalizer();
        $reducer = new RunStateReducer($serializer, new ToolExecutionEndPayloadCodec(AttributeSerializerValidatorTestFactory::serializer()), messageNormalizer: new AgentMessageNormalizer(), assistantMessageFactory: new ReplayAssistantMessageFactory());
        $context = [
            new AgentMessage('system', [['type' => 'text', 'text' => 'system prompt']]),
            new AgentMessage('user-context', [['type' => 'text', 'text' => 'instructions']], metadata: ['source' => 'agents_context']),
        ];
        $live = RunState::queued($runId);
        $events = [];
        $steps = [
            [new ApplyShellCommandHandler(new EventFactory(), new InMemoryEventStore(), AttributeSerializerValidatorTestFactory::create()[0], $this->sources()), new ApplyShellCommand(
                runId: $runId, turnNo: 0, stepId: 'shell-step', attempt: 1, idempotencyKey: 'shell-only', rawInput: '!printf shell',
            )],
            [new ToolCallResultHandler(
                toolBatchCollector: new ToolBatchCollector(new TestToolBatchStore()), eventFactory: new EventFactory(), toolCallExtractor: new ToolCallExtractor(),
                messageNormalizer: new AgentMessageNormalizer(), serializer: $serializer,
            ), ToolCallResultBuilder::success($runId)->withTurnNo(0)->withStepId('shell-step')->withToolCallId(RunState::standaloneShellToolCallId('shell-only'))
                ->withResult(['tool_name' => 'bash', 'content' => [['type' => 'text', 'text' => 'shell']], 'standalone' => true])->build()],
            [new RefreshRunContextHandler(), new RefreshRunContext($runId, $context)],
            [new StartRunHandler(new EventFactory(), AttributeSerializerValidatorTestFactory::serializer()), StartRunMessageBuilder::create($runId)->withPayloadMessages([] === $prompt ? [] : [...$context, ...$prompt])->build()],
        ];
        foreach ($steps as [$handler, $message]) {
            $result = $handler->handle($message, $live);
            $this->assertNotNull($result->nextState);
            $live = $result->nextState;
            foreach ($result->events as $event) {
                $events[] = new RunEvent($runId, \count($events) + 1, $event->turnNo, $event->type, $event->payload);
            }
        }

        $replayed = $reducer->replay(RunState::queued($runId), $events);

        $this->assertSame($expectedRoles, array_map(static fn (AgentMessage $message): string => $message->role, $live->messages));
        $this->assertEquals($live->messages, $replayed->messages);
    }

    /** @return iterable<string, array{list<AgentMessage>, list<string>}> */
    public static function startMessagesAfterShellOnlySession(): iterable
    {
        yield 'start carries messages' => [[new AgentMessage('user', [['type' => 'text', 'text' => 'hello']])], ['system', 'user-context', 'user']];
        yield 'start carries none' => [[], ['system', 'user-context']];
    }

    public function testCommittedStandaloneShellRedeliveryIsANoOp(): void
    {
        $handler = new ApplyShellCommandHandler(new EventFactory(), new InMemoryEventStore(), AttributeSerializerValidatorTestFactory::create()[0], $this->sources());
        $message = new ApplyShellCommand(
            runId: 'run-shell-duplicate',
            turnNo: 0,
            stepId: 'shell-step-duplicate',
            attempt: 1,
            idempotencyKey: 'shell-idem-duplicate',
            rawInput: '!printf once',
        );
        $committed = $handler->handle(
            $message,
            new RunState(runId: 'run-shell-duplicate', status: RunStatus::Queued, model: 'test-model'),
        )->nextState;

        $this->assertNotNull($committed);
        $redelivery = $handler->handle($message, $committed);

        $this->assertNull($redelivery->nextState);
        $this->assertSame([], $redelivery->events);
        $this->assertSame([], $redelivery->effects);
    }

    public function testCommittedAttachedShellRedeliveryIsANoOpWithoutReplacingActiveLlm(): void
    {
        $handler = new ApplyShellCommandHandler(new EventFactory(), new InMemoryEventStore(), AttributeSerializerValidatorTestFactory::create()[0], $this->sources());
        $message = new ApplyShellCommand(
            runId: 'run-attached-shell-duplicate',
            turnNo: 4,
            stepId: 'shell-step-attached',
            attempt: 1,
            idempotencyKey: 'shell-attached-key',
            rawInput: '!printf once',
        );
        $llm = new CurrentOperationDTO(4, 'llm-step', 1, 'llm-key');
        $state = new RunState(
            runId: 'run-attached-shell-duplicate',
            status: RunStatus::Running,
            turnNo: 4,
            activeStepId: 'llm-step',
            currentOperation: $llm,
        );

        $committed = $handler->handle($message, $state)->nextState;
        $this->assertNotNull($committed);
        $this->assertSame($llm, $committed->currentOperation);
        $this->assertArrayHasKey('sh_'.hash('sha256', 'shell-attached-key'), $committed->pendingShellToolCalls);

        $replayed = (new RunStateReducer(AttributeSerializerValidatorTestFactory::denormalizer(), new ToolExecutionEndPayloadCodec(AttributeSerializerValidatorTestFactory::serializer()), messageNormalizer: new AgentMessageNormalizer(), assistantMessageFactory: new ReplayAssistantMessageFactory()))->replay(
            RunState::queued('run-attached-shell-duplicate'),
            [
                new RunEvent(
                    'run-attached-shell-duplicate', 1, 4, RunEventTypeEnum::TurnAdvanced->value,
                    ['turn_no' => 4, 'step_id' => 'llm-step', 'operation_idempotency_key' => 'llm-key'],
                ),
                ...$handler->handle($message, $state)->events,
            ],
        );
        $this->assertNotNull($replayed->currentOperation);
        $this->assertTrue($replayed->currentOperation->matches(4, 'llm-step', 1, 'llm-key'), 'Attached shell evidence must preserve the active LLM identity on replay.');

        $redelivery = $handler->handle($message, $committed);
        $this->assertNull($redelivery->nextState);
        $this->assertSame([], $redelivery->events);
        $this->assertSame([], $redelivery->effects);
    }

    public function testCompletedShellRedeliveryIsANoOpAfterLifecycleEnds(): void
    {
        $events = new InMemoryEventStore();
        $events->seed(new RunEvent(
            runId: 'run-completed-shell',
            seq: 7,
            turnNo: 4,
            type: RunEventTypeEnum::AgentCommandApplied->value,
            payload: ['kind' => 'shell_command', 'idempotency_key' => 'completed-shell-key', 'text' => '!printf once'],
        ));
        $this->appendHistory(new RunEvent('run-completed-shell', 7, 4, RunEventTypeEnum::AgentCommandApplied->value, ['kind' => 'shell_command', 'idempotency_key' => 'completed-shell-key']));
        $handler = new ApplyShellCommandHandler(new EventFactory(), $events, AttributeSerializerValidatorTestFactory::create()[0], $this->sources());
        $message = new ApplyShellCommand('run-completed-shell', 4, 'shell-step', 1, 'completed-shell-key', '!printf once');
        $state = new RunState(runId: 'run-completed-shell', status: RunStatus::Running, turnNo: 4, lastSeq: 9, activeStepId: 'llm-step');

        $result = $handler->handle($message, $state);

        $this->assertNull($result->nextState);
        $this->assertSame([], $result->events);
        $this->assertSame([], $result->effects);
    }

    public function testReplayRejectsMalformedStandaloneOperationEvidence(): void
    {
        $event = new RunEvent(
            runId: 'run-malformed-shell',
            seq: 1,
            turnNo: 0,
            type: RunEventTypeEnum::AgentCommandApplied->value,
            payload: [
                'kind' => 'shell_command',
                'idempotency_key' => 'shell-key',
                'standalone' => true,
                'current_operation' => ['turn_no' => 0],
            ],
        );

        $this->expectException(\UnexpectedValueException::class);
        (new RunStateReducer(AttributeSerializerValidatorTestFactory::denormalizer(), new ToolExecutionEndPayloadCodec(AttributeSerializerValidatorTestFactory::serializer()), messageNormalizer: new AgentMessageNormalizer(), assistantMessageFactory: new ReplayAssistantMessageFactory()))->replay(RunState::queued('run-malformed-shell'), [$event]);
    }

    public function testRejectsInvalidRawInput(): void
    {
        $handler = new ApplyShellCommandHandler(new EventFactory(), new InMemoryEventStore(), AttributeSerializerValidatorTestFactory::create()[0], $this->sources());
        $state = new RunState(runId: 'run-shell-2', status: RunStatus::Queued, turnNo: 0, lastSeq: 0, model: 'test-model');

        $this->expectException(\InvalidArgumentException::class);
        $handler->handle(new ApplyShellCommand(
            runId: 'run-shell-2',
            turnNo: 0,
            stepId: 'step',
            attempt: 1,
            idempotencyKey: 'bad',
            rawInput: 'ls',
        ), $state);
    }

    public function testFreshKeyDoesNotReadCanonicalArchive(): void
    {
        $events = $this->createMock(EventStoreInterface::class);
        $events->expects($this->never())->method('rangeFor');
        $events->expects($this->never())->method('reverseFor');
        $logger = new TestLogger();
        $handler = new ApplyShellCommandHandler(new EventFactory(), $events, AttributeSerializerValidatorTestFactory::create()[0], $this->sources($logger));
        foreach ([10, 1000] as $size) {
            for ($i = 1; $i <= $size; ++$i) {
                $this->appendHistory(new RunEvent('fresh-shell-'.$size, $i, 1, RunEventTypeEnum::AgentCommandApplied->value, ['kind' => 'shell_command', 'idempotency_key' => 'old-'.$i]));
            }
            $state = new RunState(runId: 'fresh-shell-'.$size, status: RunStatus::Running, turnNo: 1, lastSeq: $size);
            $call = new ApplyShellCommand($state->runId, 1, 'shell-step', 1, 'fresh', '!printf fresh');
            $this->assertCount(1, $handler->handle($call, $state)->effects);
            $logger->records = [];
            $this->assertCount(1, $handler->handle($call, $state)->effects);
            $counts = [];
            foreach ($logger->records as $record) {
                $reason = $record['context']['read_reason'] ?? null;
                if (\is_string($reason)) {
                    $counts[$reason] = ($counts[$reason] ?? 0) + ($record['context']['lines_yielded'] ?? 0);
                }
            }
            $this->assertSame(1, $counts['index_boundary_validation'] ?? 0);
            $this->assertSame(0, $counts['index_cold_rebuild'] ?? 0);
            $this->assertSame(0, $counts['sequence_range'] ?? 0);
        }
    }

    public function testLaterKindCollisionDoesNotHideAppliedShell(): void
    {
        $older = new RunEvent('collision-shell', 1, 1, RunEventTypeEnum::AgentCommandApplied->value, ['kind' => 'shell_command', 'idempotency_key' => 'key']);
        $newer = new RunEvent('collision-shell', 2, 1, RunEventTypeEnum::AgentCommandRejected->value, ['kind' => 'follow_up', 'idempotency_key' => 'key']);
        $events = new InMemoryEventStore();
        foreach ([$older, $newer] as $event) {
            $this->appendHistory($event);
            $events->seed($event);
        }
        $handler = new ApplyShellCommandHandler(new EventFactory(), $events, AttributeSerializerValidatorTestFactory::create()[0], $this->sources());
        $this->assertSame([], $handler->handle(new ApplyShellCommand('collision-shell', 1, 'step', 1, 'key', '!printf once'), new RunState(runId: 'collision-shell', status: RunStatus::Running, turnNo: 1, lastSeq: 2))->effects);
    }

    public function testDuplicateSuppressionRunsBeforeFailedRunRefusal(): void
    {
        $applied = new RunEvent('dup-failed', 1, 1, RunEventTypeEnum::AgentCommandApplied->value, ['kind' => 'shell_command', 'idempotency_key' => 'applied-key', 'text' => '!ls']);
        $events = new InMemoryEventStore();
        $this->appendHistory($applied);
        $events->seed($applied);
        $handler = new ApplyShellCommandHandler(new EventFactory(), $events, AttributeSerializerValidatorTestFactory::create()[0], $this->sources());
        $state = new RunState(
            runId: 'dup-failed',
            status: RunStatus::Failed,
            turnNo: 1,
            lastSeq: 3,
            messages: [
                new AgentMessage('user', [['type' => 'text', 'text' => 'Go.']]),
                new AgentMessage('assistant', [], metadata: ['tool_calls' => [['id' => 'call-1', 'name' => 'read', 'arguments' => []]]]),
            ],
        );

        $result = $handler->handle(new ApplyShellCommand('dup-failed', 1, 'step', 1, 'applied-key', '!ls'), $state);

        $this->assertNull($result->nextState);
        $this->assertSame([], $result->events);
        $this->assertSame([], $result->effects);
    }

    public function testRejectedShellCommandKeyIsNotTreatedAsApplied(): void
    {
        $rejected = new RunEvent('rejected-shell', 1, 1, RunEventTypeEnum::AgentCommandRejected->value, [
            'kind' => 'shell_command',
            'idempotency_key' => 'retry-key',
            'reason' => 'The last run failed before a tool call returned its result. Run /repair, then send the message again.',
            'text' => '!ls',
        ]);
        $events = new InMemoryEventStore();
        $this->appendHistory($rejected);
        $events->seed($rejected);
        $handler = new ApplyShellCommandHandler(new EventFactory(), $events, AttributeSerializerValidatorTestFactory::create()[0], $this->sources());
        $state = new RunState(
            runId: 'rejected-shell',
            status: RunStatus::Failed,
            turnNo: 1,
            lastSeq: 2,
            messages: [
                new AgentMessage('user', [['type' => 'text', 'text' => 'Go.']]),
                new AgentMessage('assistant', [], metadata: ['tool_calls' => [['id' => 'call-1', 'name' => 'read', 'arguments' => []]]]),
                new AgentMessage('tool', [['type' => 'text', 'text' => 'Repaired.']], toolCallId: 'call-1', isError: true),
            ],
        );

        $result = $handler->handle(new ApplyShellCommand('rejected-shell', 1, 'step', 1, 'retry-key', '!ls'), $state);

        $this->assertNotNull($result->nextState);
        $this->assertSame(RunStatus::Running, $result->nextState->status);
        $this->assertCount(1, $result->effects);
        $this->assertInstanceOf(ExecuteShellToolCall::class, $result->effects[0]);
    }

    public function testMissingIndexedEvidenceFailsClosed(): void
    {
        $this->appendHistory(new RunEvent('missing-shell', 1, 1, RunEventTypeEnum::AgentCommandApplied->value, ['kind' => 'shell_command', 'idempotency_key' => 'key']));
        $handler = new ApplyShellCommandHandler(new EventFactory(), new InMemoryEventStore(), AttributeSerializerValidatorTestFactory::create()[0], $this->sources());
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('missing from canonical history');
        $handler->handle(new ApplyShellCommand('missing-shell', 1, 'step', 1, 'key', '!printf once'), new RunState(runId: 'missing-shell', status: RunStatus::Running, turnNo: 1, lastSeq: 1));
    }

    private function sources(?TestLogger $logger = null): RunHistorySourceProviderInterface
    {
        $sources = $this->createStub(RunHistorySourceProviderInterface::class);
        $log = new JsonlRunEventLog(new EventPayloadNormalizer(), new LockFactory(new FlockStore()), new FileRunSequenceAllocator(), new EventLogMaxSeqBootstrapReader(), $logger ?? new TestLogger(), presentations: HistoryEventStoreFactory::presentationFactory());
        $sources->method('historySource')->willReturnCallback(fn (string $runId): RunHistorySourceDTO => new RunHistorySourceDTO($log, $this->directory.'/'.$runId.'/events.jsonl'));

        return $sources;
    }

    private function appendHistory(RunEvent $event): void
    {
        $path = $this->sources()->historySource($event->runId)->path;
        (new Filesystem())->mkdir(\dirname($path));
        $record = (new EventPayloadNormalizer())->normalize($event->runId, $event->seq, $event->turnNo, $event->type, $event->payload);
        file_put_contents($path, json_encode($record, \JSON_THROW_ON_ERROR)."\n", \FILE_APPEND);
    }
}
