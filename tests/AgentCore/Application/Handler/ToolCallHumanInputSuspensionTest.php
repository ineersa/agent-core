<?php

declare(strict_types=1);

namespace Ineersa\AgentCore\Tests\Application\Handler;

use Ineersa\AgentCore\Application\Handler\CoordinationActionValidator;
use Ineersa\AgentCore\Application\Handler\ExecuteToolCallWorker;
use Ineersa\AgentCore\Application\Handler\HookDispatcher;
use Ineersa\AgentCore\Application\Handler\RunLockManager;
use Ineersa\AgentCore\Application\Handler\RunTracer;
use Ineersa\AgentCore\Application\Handler\StepDispatcher;
use Ineersa\AgentCore\Application\Handler\ToolBatchCollector;
use Ineersa\AgentCore\Application\Handler\ToolCallResultFactory;
use Ineersa\AgentCore\Application\Handler\ToolExecutionResultStore;
use Ineersa\AgentCore\Application\Handler\ToolExecutor;
use Ineersa\AgentCore\Application\Pipeline\ApplyCommandHandler;
use Ineersa\AgentCore\Application\Pipeline\RunCommit;
use Ineersa\AgentCore\Application\Pipeline\RunMessageProcessor;
use Ineersa\AgentCore\Application\Pipeline\ToolCallExtractor;
use Ineersa\AgentCore\Application\Pipeline\ToolCallResultHandler;
use Ineersa\AgentCore\Application\Pipeline\ToolExecutionEndPayloadCodec;
use Ineersa\AgentCore\Application\Replay\ReplayAssistantMessageFactory;
use Ineersa\AgentCore\Application\Replay\RunStateReducer;
use Ineersa\AgentCore\Application\Tool\StackToolExecutionContextAccessor;
use Ineersa\AgentCore\Application\Tool\ToolResponseRegistry;
use Ineersa\AgentCore\Contract\History\HistoryTailDiscardInterface;
use Ineersa\AgentCore\Contract\Tool\ToolLaunchInputStoreInterface;
use Ineersa\AgentCore\Domain\Command\CoreCommandKind;
use Ineersa\AgentCore\Domain\Event\EventFactory;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Domain\Event\RunEventTypeEnum;
use Ineersa\AgentCore\Domain\Message\AgentMessageNormalizer;
use Ineersa\AgentCore\Domain\Message\ApplyCommand;
use Ineersa\AgentCore\Domain\Message\ExecuteToolCall;
use Ineersa\AgentCore\Domain\Message\ToolCallResult;
use Ineersa\AgentCore\Domain\Run\DTO\CurrentToolCallDTO;
use Ineersa\AgentCore\Domain\Run\HumanInputContinuationKindEnum;
use Ineersa\AgentCore\Domain\Run\PendingHumanInputRequestDTO;
use Ineersa\AgentCore\Domain\Run\RunOperationalToolCallStatusEnum;
use Ineersa\AgentCore\Domain\Run\RunState;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\AgentCore\Domain\Run\ToolBatchIdentity;
use Ineersa\AgentCore\Domain\Tool\ToolCallHumanInputAnswerDTO;
use Ineersa\AgentCore\Domain\Tool\ToolExecutionHumanInputSuspension;
use Ineersa\AgentCore\Domain\Tool\ToolResult;
use Ineersa\AgentCore\Tests\Support\AttributeSerializerValidatorTestFactory;
use Ineersa\AgentCore\Tests\Support\Builder\RunStateBuilder;
use Ineersa\AgentCore\Tests\Support\CoordinationActionTestRunner;
use Ineersa\AgentCore\Tests\Support\InMemoryCommandStore;
use Ineersa\AgentCore\Tests\Support\InMemoryDeferredToolCompletionRepository;
use Ineersa\AgentCore\Tests\Support\InMemoryEventStore;
use Ineersa\AgentCore\Tests\Support\NullRunOperationalStatusReader;
use Ineersa\AgentCore\Tests\Support\PlatformCollaborators;
use Ineersa\AgentCore\Tests\Support\TestActiveRunContext;
use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\AgentCore\Tests\Support\TestMessageBus;
use Ineersa\AgentCore\Tests\Support\TestToolBatchCoordination;
use Ineersa\AgentCore\Tests\Support\TestToolBatchRegistration;
use Ineersa\AgentCore\Tests\Support\TestToolBatchStore;
use Ineersa\AgentCore\Tests\Support\TestTransitionFinalizerFactory;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Agent\Toolbox\ToolResult as SymfonyToolResult;
use Symfony\AI\Platform\Result\ToolCall as SymfonyToolCall;
use Symfony\Component\Clock\MonotonicClock;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

/** Slice B: non-terminal tool-call human-input via existing ToolCallResult. */
final class ToolCallHumanInputSuspensionTest extends TestCase
{
    public function testWorkerDispatchesNonTerminalToolCallResultWithoutRemembering(): void
    {
        $toolbox = new class implements ToolboxInterface {
            public function getTools(): array
            {
                return [];
            }

            public function execute(SymfonyToolCall $toolCall): SymfonyToolResult
            {
                return new SymfonyToolResult($toolCall, new ToolExecutionHumanInputSuspension(
                    PendingHumanInputRequestDTO::toolCallFromPayload(
                        ['question_id' => 'req-1', 'prompt' => 'Allow?'],
                        ['run_id' => 'run-susp', 'turn_no' => 2, 'step_id' => 'turn-2-tools-1', 'tool_call_id' => $toolCall->getId()],
                    ),
                ));
            }
        };
        $store = new ToolExecutionResultStore();
        $envelope = (new ExecuteToolCallWorker(new TestMessageBus(), new TestLogger(),
            new ToolExecutor($store, toolbox: $toolbox, contextAccessor: new StackToolExecutionContextAccessor(), toolSetResolver: PlatformCollaborators::toolSetResolver(), clock: new MonotonicClock(), tracer: new RunTracer(new NullLogger()), toolResponses: new ToolResponseRegistry([])),
            new InMemoryDeferredToolCompletionRepository(),
            $store,
            new NullRunOperationalStatusReader(), tracer: new RunTracer(new NullLogger()), eventDispatcher: new EventDispatcher(), launchInputStore: $this->createStub(ToolLaunchInputStoreInterface::class),
            responses: new ToolResponseRegistry([]),
        ))(new ExecuteToolCall('run-susp', 2, 'turn-2-tools-1', 1, 'idemp', 'call-susp', 'bash', ['command' => 'env'], 0));

        $this->assertInstanceOf(ToolCallResult::class, $envelope);
        $this->assertNotNull($envelope->pendingHumanInput);
        $this->assertSame(HumanInputContinuationKindEnum::ToolCall, $envelope->pendingHumanInput->continuationKind);
        $this->assertNull($store->findByRunToolCall('run-susp', 'call-susp'));
    }

    public function testBatchAdmissionIsIdempotentAndFreesDispatchCapacity(): void
    {
        $collector = new ToolBatchCollector($store = new TestToolBatchStore(), new ToolResponseRegistry([]));
        TestToolBatchRegistration::register($collector, $store, 'run-b', 1, 'step-b', [
            $this->call('run-b', 'step-b', 'call-1', 0),
            $this->call('run-b', 'step-b', 'call-2', 1),
        ]);
        $this->assertSame('call-2', TestToolBatchCoordination::suspend($collector, $store, 'run-b', 1, 'step-b', 'call-1', 'q-1')[0]->toolCallId);
        $this->assertSame([], TestToolBatchCoordination::suspend($collector, $store, 'run-b', 1, 'step-b', 'call-1', 'q-1'));
        $this->expectException(\LogicException::class);
        TestToolBatchCoordination::suspend($collector, $store, 'run-b', 1, 'step-b', 'call-1', 'q-other');
    }

    public function testHandlerAdmitsWaitingHumanAndReplayReconstructsToolCallRequest(): void
    {
        $collector = new ToolBatchCollector($store = new TestToolBatchStore(), new ToolResponseRegistry([]));
        TestToolBatchRegistration::register($collector, $store, 'run-h', 3, 'step-h', [$this->call('run-h', 'step-h', 'call-h', 0, 3)]);
        $request = PendingHumanInputRequestDTO::toolCallFromPayload(
            ['question_id' => 'q-h', 'prompt' => 'Allow id?'],
            ['run_id' => 'run-h', 'turn_no' => 3, 'step_id' => 'step-h', 'tool_call_id' => 'call-h'],
        );
        $initialState = RunStateBuilder::running('run-h')->withTurnNo(3)->withLastSeq(5)->withActiveStepId('step-h')->withPendingToolCalls(['call-h' => false])->build()->with([
            'currentToolCalls' => [new CurrentToolCallDTO(
                ToolBatchIdentity::fromTurnAndStep(3, 'step-h'),
                'call-h',
                0,
                RunOperationalToolCallStatusEnum::Running,
                1,
            )],
        ]);
        $result = (new ToolCallResultHandler($collector, new EventFactory(), new ToolCallExtractor(), new AgentMessageNormalizer(), AttributeSerializerValidatorTestFactory::denormalizer()))->handle(
            ToolCallResultFactory::fromExecuteToolCallAndHumanInputSuspension(
                $this->call('run-h', 'step-h', 'call-h', 0, 3),
                new ToolExecutionHumanInputSuspension($request),
            ),
            $initialState,
        );

        $this->assertSame(RunStatus::WaitingHuman, $result->nextState?->status);
        $this->assertSame(['call-h' => false], $result->nextState?->pendingToolCalls);
        $this->assertSame([], $result->nextState?->messages);
        $this->assertSame(HumanInputContinuationKindEnum::ToolCall, $result->nextState->pendingHumanInputRequests[0]->continuationKind);
        $this->assertArrayNotHasKey('continuation_kind', $result->nextState->pendingHumanInputRequests[0]->payload);
        $this->assertArrayNotHasKey('continuation_ref', $result->nextState->pendingHumanInputRequests[0]->payload);

        $waitingEvent = null;
        foreach ($result->events as $event) {
            if (RunEventTypeEnum::WaitingHuman->value === $event->type) {
                $waitingEvent = $event;
            }
        }
        $this->assertNotNull($waitingEvent);
        $this->assertSame('tool_call', $waitingEvent->payload['continuation_kind'] ?? null);
        $this->assertSame('call-h', $waitingEvent->payload['continuation_ref']['tool_call_id'] ?? null);
        $replayed = (new RunStateReducer(AttributeSerializerValidatorTestFactory::denormalizer(), new ToolExecutionEndPayloadCodec(AttributeSerializerValidatorTestFactory::serializer()), messageNormalizer: new AgentMessageNormalizer(), assistantMessageFactory: new ReplayAssistantMessageFactory()))->replay(RunState::queued('run-h'), [
            new RunEvent('run-h', 1, 0, RunEventTypeEnum::RunStarted->value, ['payload' => ['messages' => []]]),
            new RunEvent('run-h', 2, 3, RunEventTypeEnum::TurnAdvanced->value, ['turn_no' => 3, 'step_id' => 'step-h']),
            new RunEvent('run-h', 3, 3, RunEventTypeEnum::LlmStepCompleted->value, [
                'step_id' => 'step-h',
                'assistant_message' => [
                    'role' => 'assistant',
                    'content' => [],
                    'tool_calls' => [['id' => 'call-h', 'name' => 'ask', 'arguments' => [], 'order_index' => 0]],
                ],
            ]),
            new RunEvent('run-h', 4, 3, RunEventTypeEnum::ToolExecutionStart->value, ['tool_call_id' => 'call-h', 'tool_name' => 'ask', 'order_index' => 0, 'attempt' => 1]),
            $waitingEvent,
        ]);
        $this->assertSame(HumanInputContinuationKindEnum::ToolCall, $replayed->pendingHumanInputRequests[0]->continuationKind);
        $this->assertSame('q-h', $replayed->pendingHumanInputRequests[0]->questionId);
        $this->assertSame(RunOperationalToolCallStatusEnum::WaitingHuman, $replayed->currentToolCalls[0]->status);
    }

    public function testOrdinarySiblingResultWhileSuspendedPreservesWaitingHumanWithoutBatchCommit(): void
    {
        $collector = new ToolBatchCollector($store = new TestToolBatchStore(), new ToolResponseRegistry([]));
        TestToolBatchRegistration::register($collector, $store, 'run-par', 1, 'step-par', [
            $this->call('run-par', 'step-par', 'call-1', 0, mode: 'parallel'),
            $this->call('run-par', 'step-par', 'call-2', 1, mode: 'parallel'),
        ]);

        $handler = new ToolCallResultHandler($collector, new EventFactory(), new ToolCallExtractor(), new AgentMessageNormalizer(), AttributeSerializerValidatorTestFactory::denormalizer());
        $state = RunStateBuilder::running('run-par')
            ->withTurnNo(1)
            ->withLastSeq(3)
            ->withActiveStepId('step-par')
            ->withPendingToolCalls(['call-1' => false, 'call-2' => false])
            ->build()
            ->with(['currentToolCalls' => [
                new CurrentToolCallDTO(ToolBatchIdentity::fromTurnAndStep(1, 'step-par'), 'call-1', 0, RunOperationalToolCallStatusEnum::Running, 1),
                new CurrentToolCallDTO(ToolBatchIdentity::fromTurnAndStep(1, 'step-par'), 'call-2', 1, RunOperationalToolCallStatusEnum::Running, 1),
            ]]);

        $suspend = $handler->handle(
            ToolCallResultFactory::fromExecuteToolCallAndHumanInputSuspension(
                $this->call('run-par', 'step-par', 'call-1', 0, mode: 'parallel'),
                new ToolExecutionHumanInputSuspension(PendingHumanInputRequestDTO::toolCallFromPayload(
                    ['question_id' => 'q-shared', 'prompt' => 'Allow call-1?'],
                    ['run_id' => 'run-par', 'turn_no' => 1, 'step_id' => 'step-par', 'tool_call_id' => 'call-1'],
                )),
            ),
            $state,
        );
        $this->assertSame(RunStatus::WaitingHuman, $suspend->nextState?->status);
        $this->assertSame(['call-1' => false, 'call-2' => false], $suspend->nextState?->pendingToolCalls);
        $this->assertSame([RunOperationalToolCallStatusEnum::WaitingHuman, RunOperationalToolCallStatusEnum::Running], array_map(static fn (CurrentToolCallDTO $toolCall): RunOperationalToolCallStatusEnum => $toolCall->status, $suspend->nextState?->currentToolCalls ?? []));

        $sibling = $handler->handle(
            new ToolCallResult(
                runId: 'run-par',
                turnNo: 1,
                stepId: 'step-par',
                attempt: 1,
                idempotencyKey: 'res-call-2',
                toolCallId: 'call-2',
                orderIndex: 1,
                result: new ToolResult('call-2', 'bash', [['type' => 'text', 'text' => 'ok-2']]),
                toolName: 'bash',
            ),
            $suspend->nextState,
        );

        $this->assertSame(RunStatus::WaitingHuman, $sibling->nextState?->status);
        $this->assertSame(['call-1' => false, 'call-2' => true], $sibling->nextState?->pendingToolCalls);
        $this->assertSame([RunOperationalToolCallStatusEnum::WaitingHuman, RunOperationalToolCallStatusEnum::Completed], array_map(static fn (CurrentToolCallDTO $toolCall): RunOperationalToolCallStatusEnum => $toolCall->status, $sibling->nextState?->currentToolCalls ?? []));
        $this->assertCount(1, $sibling->nextState?->pendingHumanInputRequests ?? []);
        $this->assertSame('q-shared', $sibling->nextState?->pendingHumanInputRequests[0]->questionId);
        $this->assertSame([], $sibling->nextState?->messages);
        $eventTypes = array_map(static fn (RunEvent $e): string => $e->type, $sibling->events);
        $this->assertSame(['tool_execution_end'], $eventTypes);
        $this->assertNotContains(RunEventTypeEnum::ToolBatchCommitted->value, $eventTypes);
    }

    public function testResumeRequeuesExactCallWithoutModelMessage(): void
    {
        $collector = new ToolBatchCollector($batchStore = new TestToolBatchStore(), new ToolResponseRegistry([]));
        $call = $this->call('run-r', 'step-r', 'call-r', 0, 1);
        TestToolBatchRegistration::register($collector, $batchStore, 'run-r', 1, 'step-r', [$call]);
        TestToolBatchCoordination::suspend($collector, $batchStore, 'run-r', 1, 'step-r', 'call-r', 'q-r');

        $answer = new ToolCallHumanInputAnswerDTO(
            questionId: 'q-r',
            answer: '✅ Allow',
            continuationRef: ['run_id' => 'run-r', 'turn_no' => 1, 'step_id' => 'step-r', 'tool_call_id' => 'call-r'],
            requestPayload: ['question_id' => 'q-r', 'prompt' => 'Allow?'],
        );
        $effects = TestToolBatchCoordination::resume($collector, $batchStore, 'run-r', 1, 'step-r', 'call-r', 'q-r', $answer);
        $this->assertCount(1, $effects);
        $this->assertSame('call-r', $effects[0]->toolCallId);
        $this->assertSame($call->args, $effects[0]->args);
        $this->assertNotNull($effects[0]->humanInputAnswer);

        $store = new InMemoryCommandStore();
        $collector2 = new ToolBatchCollector($batchStore2 = new TestToolBatchStore(), new ToolResponseRegistry([]));
        TestToolBatchRegistration::register($collector2, $batchStore2, 'run-h2', 2, 'step-h2', [$this->call('run-h2', 'step-h2', 'call-h2', 0, 2)]);
        TestToolBatchCoordination::suspend($collector2, $batchStore2, 'run-h2', 2, 'step-h2', 'call-h2', 'q-h2');
        $handler2 = new ApplyCommandHandler(
            commandStore: $store,
            eventFactory: new EventFactory(),
            messageNormalizer: new AgentMessageNormalizer(),
            toolBatchCollector: $collector2,
            logger: new NullLogger(),
            serializer: AttributeSerializerValidatorTestFactory::denormalizer(),
            maxPendingCommands: 10,
        );
        $state = RunStateBuilder::running('run-h2')
            ->withStatus(RunStatus::WaitingHuman)
            ->withTurnNo(2)
            ->withActiveStepId('step-h2')
            ->withPendingToolCalls(['call-h2' => false])
            ->withPendingHumanInputRequests([
                PendingHumanInputRequestDTO::toolCallFromPayload(
                    ['question_id' => 'q-h2', 'prompt' => 'Allow id?'],
                    ['run_id' => 'run-h2', 'turn_no' => 2, 'step_id' => 'step-h2', 'tool_call_id' => 'call-h2'],
                ),
            ])
            ->build()
            ->with(['currentToolCalls' => [new CurrentToolCallDTO(
                ToolBatchIdentity::fromTurnAndStep(2, 'step-h2'),
                'call-h2',
                0,
                RunOperationalToolCallStatusEnum::WaitingHuman,
                1,
            )]]);
        $result = $handler2->handle(new ApplyCommand(
            runId: 'run-h2',
            turnNo: 2,
            stepId: 'human-step',
            attempt: 1,
            idempotencyKey: 'human-q-h2',
            kind: CoreCommandKind::HumanResponse,
            payload: ['question_id' => 'q-h2', 'answer' => '✅ Allow'],
        ), $state);

        $this->assertSame(RunStatus::Running, $result->nextState?->status);
        $this->assertSame([], $result->nextState?->pendingHumanInputRequests);
        $this->assertSame(RunOperationalToolCallStatusEnum::Running, $result->nextState?->currentToolCalls[0]->status);
        $this->assertSame($state->messages, $result->nextState?->messages);
        $this->assertCount(1, $result->postCommitEffects);
        $this->assertInstanceOf(ExecuteToolCall::class, $result->postCommitEffects[0]);
        $this->assertSame('call-h2', $result->postCommitEffects[0]->toolCallId);
        $this->assertArrayNotHasKey('message', $result->events[0]->payload);
        $this->assertNotEmpty($result->postCommitActions, 'markApplied must wait for post-commit after effects');
        $this->assertFalse($store->has('run-h2', 'human-q-h2'));
        foreach ($result->postCommitActions as $callback) {
            CoordinationActionTestRunner::run($callback, null, collector: $collector2, store: $store, batches: $batchStore2);
        }
        $this->assertFalse($store->has('run-h2', 'human-q-h2'));

        // Identical resume while already inFlight returns the same effect (CAS retry safety).
        $same = TestToolBatchCoordination::resume($collector2, $batchStore2, 'run-h2',
            2,
            'step-h2',
            'call-h2',
            'q-h2',
            new ToolCallHumanInputAnswerDTO(
                questionId: 'q-h2',
                answer: '✅ Allow',
                continuationRef: ['run_id' => 'run-h2', 'turn_no' => 2, 'step_id' => 'step-h2', 'tool_call_id' => 'call-h2'],
                requestPayload: ['question_id' => 'q-h2', 'prompt' => 'Allow id?'],
            ),
        );
        $this->assertCount(1, $same);
        $this->assertSame('call-h2', $same[0]->toolCallId);

        // Durable redrive by question_id + answer after state already advanced.
        $redrive = TestToolBatchCoordination::redrive($collector2, $batchStore2, 'run-h2', 2, 'step-h2', 'q-h2', '✅ Allow');
        $this->assertCount(1, $redrive);
        $this->assertSame('call-h2', $redrive[0]->toolCallId);
    }

    public function testMalformedToolCallContinuationRefIsRejectedAtConstructionAndAnswer(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        PendingHumanInputRequestDTO::toolCallFromPayload(
            ['question_id' => 'q-bad'],
            ['run_id' => 'run-bad'], // missing turn/step/tool_call
        );
    }

    public function testCrossCorrelatedToolCallAnswerIsRejected(): void
    {
        $store = new InMemoryCommandStore();
        $collector = new ToolBatchCollector($batchStore = new TestToolBatchStore(), new ToolResponseRegistry([]));
        TestToolBatchRegistration::register($collector, $batchStore, 'run-x', 1, 'step-x', [$this->call('run-x', 'step-x', 'call-x', 0)]);
        TestToolBatchCoordination::suspend($collector, $batchStore, 'run-x', 1, 'step-x', 'call-x', 'q-x');
        $handler = new ApplyCommandHandler(
            commandStore: $store,
            eventFactory: new EventFactory(),
            messageNormalizer: new AgentMessageNormalizer(),
            toolBatchCollector: $collector,
            logger: new NullLogger(),
            serializer: AttributeSerializerValidatorTestFactory::denormalizer(),
            maxPendingCommands: 10,
        );
        $state = RunStateBuilder::running('run-x')
            ->withStatus(RunStatus::WaitingHuman)
            ->withTurnNo(1)
            ->withActiveStepId('step-x')
            ->withPendingToolCalls(['call-x' => false])
            ->withPendingHumanInputRequests([
                PendingHumanInputRequestDTO::toolCallFromPayload(
                    ['question_id' => 'q-x', 'prompt' => 'Allow?'],
                    // wrong tool_call_id vs pendingToolCalls keys / batch
                    ['run_id' => 'run-x', 'turn_no' => 1, 'step_id' => 'step-x', 'tool_call_id' => 'call-other'],
                ),
            ])
            ->build();
        $result = $handler->handle(new ApplyCommand(
            runId: 'run-x',
            turnNo: 1,
            stepId: 'human-step',
            attempt: 1,
            idempotencyKey: 'human-q-x',
            kind: CoreCommandKind::HumanResponse,
            payload: ['question_id' => 'q-x', 'answer' => '✅ Allow'],
        ), $state);
        $this->assertSame(RunStatus::WaitingHuman, $result->nextState?->status);
        $this->assertSame(RunEventTypeEnum::AgentCommandRejected->value, $result->events[0]->type ?? null);
        $this->assertStringContainsString('continuation_ref', (string) $result->nextState?->errorMessage);
    }

    public function testSuspensionThenTerminalToolCallResultsBothCommitDespiteSharedExecuteKey(): void
    {
        $activeRunContext = new TestActiveRunContext();
        $eventStore = new InMemoryEventStore();
        $collector = new ToolBatchCollector($batchStore = new TestToolBatchStore(), new ToolResponseRegistry([]));
        $execute = $this->call('run-seq', 'step-seq', 'call-seq', 0);
        TestToolBatchRegistration::register($collector, $batchStore, 'run-seq', 1, 'step-seq', [$execute]);

        $running = RunStateBuilder::running('run-seq')
            ->withVersion(1)
            ->withTurnNo(1)
            ->withLastSeq(1)
            ->withActiveStepId('step-seq')
            ->withPendingToolCalls(['call-seq' => false])
            ->build();
        $activeRunContext->loadRecovered($running);

        $handler = new ToolCallResultHandler($collector, new EventFactory(), new ToolCallExtractor(), new AgentMessageNormalizer(), AttributeSerializerValidatorTestFactory::denormalizer());
        $processor = new RunMessageProcessor(
            activeRunContext: $activeRunContext,
            runLockManager: new RunLockManager(new LockFactory(new InMemoryStore())),
            runCommit: new RunCommit(
                activeRunContext: $activeRunContext,
                eventStore: $eventStore,
                logger: new NullLogger(),
                finalizer: TestTransitionFinalizerFactory::create($eventStore, new StepDispatcher(new TestMessageBus(), new TestMessageBus(), new TestLogger(), events: new EventDispatcher()), batches: $batchStore),
                hookDispatcher: new HookDispatcher([]),
                tracer: new RunTracer(new NullLogger()),
                actionValidator: new CoordinationActionValidator(),
            ),
            handlers: [$handler],
            commands: new InMemoryCommandStore(),
            historyTailDiscard: $this->createStub(HistoryTailDiscardInterface::class),
        );

        $request = PendingHumanInputRequestDTO::toolCallFromPayload(
            ['question_id' => 'q-seq', 'prompt' => 'Allow?'],
            ['run_id' => 'run-seq', 'turn_no' => 1, 'step_id' => 'step-seq', 'tool_call_id' => 'call-seq'],
        );
        $suspension = ToolCallResultFactory::fromExecuteToolCallAndHumanInputSuspension(
            $execute,
            new ToolExecutionHumanInputSuspension($request),
        );
        $terminal = ToolCallResultFactory::fromExecuteToolCallAndToolResult(
            $execute,
            new ToolResult('call-seq', 'write', [['type' => 'text', 'text' => 'ok']], isError: false),
            new ToolResponseRegistry([]),
        );

        // Both outcomes retain the authorized invocation identity for this call.
        $this->assertSame($execute->idempotencyKey(), $suspension->idempotencyKey());
        $this->assertSame($execute->idempotencyKey(), $terminal->idempotencyKey());

        $processor->process('result.tool', $suspension);
        $afterSuspension = $activeRunContext->requireLoaded('run-seq');
        $this->assertNotNull($afterSuspension);
        $this->assertSame(RunStatus::WaitingHuman, $afterSuspension->status);
        $this->assertSame(['call-seq' => false], $afterSuspension->pendingToolCalls);

        // Duplicate suspension must dedup without state change.
        $processor->process('result.tool', $suspension);
        $this->assertSame($afterSuspension->version, $activeRunContext->requireLoaded('run-seq')?->version);

        // Answer path clears WaitingHuman before the resumed terminal ToolCallResult arrives.
        $resumed = RunStateBuilder::running('run-seq')
            ->withVersion($afterSuspension->version)
            ->withTurnNo(1)
            ->withLastSeq($afterSuspension->lastSeq)
            ->withActiveStepId('step-seq')
            ->withPendingToolCalls(['call-seq' => false])
            ->withPendingHumanInputRequests([])
            ->withStatus(RunStatus::Running)
            ->build();
        $activeRunContext->loadRecovered($resumed);

        // Resume requeues the exact call into a fresh batch (as resumeHumanInputAnswer does).
        TestToolBatchRegistration::register($collector, $batchStore, 'run-seq', 1, 'step-seq', [$execute]);

        $processor->process('result.tool', $terminal);
        $afterTerminal = $activeRunContext->requireLoaded('run-seq');
        $this->assertNotNull($afterTerminal);
        // Single-call batch finalizes to empty pendingToolCalls (complete path).
        $this->assertSame([], $afterTerminal->pendingToolCalls);
        $this->assertSame(RunStatus::Running, $afterTerminal->status);
        $this->assertGreaterThan($resumed->lastSeq, $afterTerminal->lastSeq);

        // Duplicate terminal must dedup (no further commit).
        $versionAfterTerminal = $afterTerminal->version;
        $processor->process('result.tool', $terminal);
        $this->assertSame($versionAfterTerminal, $activeRunContext->requireLoaded('run-seq')?->version);
    }

    // Deleted obsolete sync throw journeys:
    // testPostCommitEffectDispatchFailureRecoversExactPreparedCallAfterMailboxFinalization
    // testMultiRequestPostCommitRedriveWhileSiblingStillWaiting
    // Surviving proof: SessionRepairExecutionRecoveryTest::testRepairUsesOriginalAuthorizationAndFrozenDelivery
    // (broker failure retains Armed frozen row), ExecutionAuthorizationMiddlewareTest four-kind
    // redelivery without external repeat, and CommandMailboxPolicyTest FIFO/cutoff/one-consumption.

    private function call(
        string $runId,
        string $stepId,
        string $toolCallId,
        int $orderIndex,
        int $turnNo = 1,
        string $mode = 'sequential',
    ): ExecuteToolCall {
        return new ExecuteToolCall($runId, $turnNo, $stepId, 1, 'exec-'.$toolCallId, $toolCallId, 'bash', [], $orderIndex, mode: $mode);
    }
}
