<?php

declare(strict_types=1);

namespace Ineersa\AgentCore\Tests\Application\Orchestrator;

use Ineersa\AgentCore\Application\Handler\RunTracer;
use Ineersa\AgentCore\Application\Handler\ToolBatchCollector;
use Ineersa\AgentCore\Application\Pipeline\AdvanceRunHandler;
use Ineersa\AgentCore\Application\Pipeline\CommandMailboxPolicy;
use Ineersa\AgentCore\Application\Pipeline\HandlerResult;
use Ineersa\AgentCore\Application\Pipeline\ToolCallExtractor;
use Ineersa\AgentCore\Application\Pipeline\ToolCallResultHandler;
use Ineersa\AgentCore\Application\Pipeline\ToolExecutionEndPayloadCodec;
use Ineersa\AgentCore\Contract\Compaction\PreLlmCompactionGuardInterface;
use Ineersa\AgentCore\Contract\Tool\ToolBatchStoreInterface;
use Ineersa\AgentCore\Domain\Command\CoreCommandKind;
use Ineersa\AgentCore\Domain\Command\PendingCommand;
use Ineersa\AgentCore\Domain\Coordination\FinalizeToolBatchDTO;
use Ineersa\AgentCore\Domain\Event\EventFactory;
use Ineersa\AgentCore\Domain\Event\RunEventTypeEnum;
use Ineersa\AgentCore\Domain\Message\AgentMessage;
use Ineersa\AgentCore\Domain\Message\AgentMessageNormalizer;
use Ineersa\AgentCore\Domain\Message\ExecuteToolCall;
use Ineersa\AgentCore\Domain\Message\ToolCallResult;
use Ineersa\AgentCore\Domain\Run\DTO\CurrentOperationDTO;
use Ineersa\AgentCore\Domain\Run\DTO\CurrentToolCallDTO;
use Ineersa\AgentCore\Domain\Run\RunOperationalToolCallStatusEnum;
use Ineersa\AgentCore\Domain\Run\RunState;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\AgentCore\Domain\Run\ToolBatchIdentity;
use Ineersa\AgentCore\Domain\Tool\DTO\ToolBatchStateDTO;
use Ineersa\AgentCore\Domain\Tool\ToolLaunchInputReferenceDTO;
use Ineersa\AgentCore\Infrastructure\SymfonyAi\AgentMessageToolCallSequenceValidator;
use Ineersa\AgentCore\Tests\Support\AttributeSerializerValidatorTestFactory;
use Ineersa\AgentCore\Tests\Support\Builder\AdvanceRunMessageBuilder;
use Ineersa\AgentCore\Tests\Support\Builder\RunStateBuilder;
use Ineersa\AgentCore\Tests\Support\Builder\ToolCallResultBuilder;
use Ineersa\AgentCore\Tests\Support\InMemoryCommandStore;
use Ineersa\AgentCore\Tests\Support\InMemoryDeferredToolCompletionRepository;
use Ineersa\AgentCore\Tests\Support\TestToolBatchCoordination;
use Ineersa\AgentCore\Tests\Support\TestToolBatchRegistration;
use Ineersa\AgentCore\Tests\Support\TestToolBatchStore;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class ToolCallResultHandlerTest extends TestCase
{
    private string $toolBatchProjectDir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->toolBatchProjectDir = TestDirectoryIsolation::createOsTempDir('tool-call-result-handler-batch');
        TestDirectoryIsolation::createHatfieldTree($this->toolBatchProjectDir, withSessions: true);
    }

    protected function tearDown(): void
    {
        TestDirectoryIsolation::removeDirectory($this->toolBatchProjectDir);
        parent::tearDown();
    }

    public function testStandaloneShellCompletionPreservesAttachedShellAndWakesMailbox(): void
    {
        $handler = new ToolCallResultHandler(
            toolBatchCollector: new ToolBatchCollector(new TestToolBatchStore()),
            eventFactory: new EventFactory(),
            toolCallExtractor: new ToolCallExtractor(),
            messageNormalizer: new AgentMessageNormalizer(),
            serializer: AttributeSerializerValidatorTestFactory::denormalizer(),
        );
        $state = RunStateBuilder::running('run-shell')
            ->withVersion(3)
            ->withTurnNo(2)
            ->withLastSeq(4)
            ->withActiveStepId('shell-step')
            ->build()
            ->with([
                'pendingShellToolCalls' => ['shell-call-a' => true, 'shell-call-b' => true],
                'currentOperation' => new CurrentOperationDTO(2, 'shell-step', 2, 'shell-operation'),
                'currentToolCalls' => [
                    new CurrentToolCallDTO(
                        ToolBatchIdentity::fromTurnAndStep(2, 'shell-step'),
                        'shell-call-a',
                        0,
                        RunOperationalToolCallStatusEnum::Running,
                        2,
                    ),
                    new CurrentToolCallDTO(
                        ToolBatchIdentity::fromTurnAndStep(2, 'shell-step'),
                        'shell-call-b',
                        1,
                        RunOperationalToolCallStatusEnum::Running,
                        2,
                    ),
                ],
            ]);
        $standalone = ToolCallResultBuilder::success('run-shell')
            ->withTurnNo(2)
            ->withStepId('shell-step')
            ->withIdempotencyKey('shell-result-a')
            ->withToolCallId('shell-call-a')
            ->withOrderIndex(0)
            ->withResult([
                'tool_name' => 'bash',
                'content' => [['type' => 'text', 'text' => 'A done']],
                'arguments' => ['command' => 'echo A'],
                'standalone' => true,
            ])
            ->build();

        $completedStandalone = $handler->handle($standalone, $state);

        $this->assertSame(RunStatus::Completed, $completedStandalone->nextState?->status);
        $this->assertSame([], $completedStandalone->nextState?->pendingToolCalls);
        $this->assertSame(['shell-call-b' => true], $completedStandalone->nextState?->pendingShellToolCalls);
        $this->assertSame(['shell-call-b'], array_map(static fn (CurrentToolCallDTO $call): string => $call->toolCallId, $completedStandalone->nextState?->currentToolCalls ?? []));
        $this->assertNull($completedStandalone->nextState?->activeStepId);
        $this->assertNull($completedStandalone->nextState?->currentOperation);
        $this->assertSame(
            [RunEventTypeEnum::ToolExecutionEnd->value, RunEventTypeEnum::AgentEnd->value],
            array_map(static fn ($event): string => $event->type, $completedStandalone->events),
        );
        $this->assertSame([], $handler->handle($standalone, $completedStandalone->nextState)->events);

        $commandStore = new InMemoryCommandStore();
        $commandStore->enqueue(new PendingCommand(
            runId: 'run-shell',
            kind: CoreCommandKind::FollowUp,
            idempotencyKey: 'queued-during-shell',
            payload: ['message' => ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'follow up']]]],
        ));
        $advance = new AdvanceRunHandler(new InMemoryDeferredToolCompletionRepository(),
            commandMailboxPolicy: new CommandMailboxPolicy($commandStore),
            eventFactory: new EventFactory(),
            tracer: new RunTracer(new NullLogger()),
            preLlmCompactionGuard: $this->createStub(PreLlmCompactionGuardInterface::class),
        );
        $woken = $advance->handle(AdvanceRunMessageBuilder::create('run-shell')
            ->withTurnNo(2)
            ->withStepId('shell-follow-up-step')
            ->withIdempotencyKey('shell-standalone-advance')
            ->build(), $completedStandalone->nextState);

        $this->assertNotNull($woken->nextState, 'Standalone shell wake must be accepted to drain a command queued during execution.');
        $this->assertCount(1, $woken->nextState->messages);

        $attached = ToolCallResultBuilder::success('run-shell')
            ->withTurnNo(2)
            ->withStepId('shell-step')
            ->withIdempotencyKey('shell-result-b')
            ->withToolCallId('shell-call-b')
            ->withOrderIndex(1)
            ->withResult([
                'tool_name' => 'bash',
                'content' => [['type' => 'text', 'text' => 'B done']],
                'arguments' => ['command' => 'echo B'],
                'standalone' => false,
            ])
            ->build();
        $completedAttached = $handler->handle($attached, $completedStandalone->nextState);

        $this->assertSame([], $completedAttached->nextState?->pendingShellToolCalls);
        $this->assertSame([], $completedAttached->nextState?->currentToolCalls);
        $this->assertSame([RunEventTypeEnum::ToolExecutionEnd->value], array_map(static fn ($event): string => $event->type, $completedAttached->events));
        $typedAttachedResult = (new ToolExecutionEndPayloadCodec(AttributeSerializerValidatorTestFactory::serializer()))
            ->fromEventPayload($completedAttached->events[0]->payload);
        $this->assertSame($attached->result, $typedAttachedResult->result);
    }

    public function testHandleAcceptedPendingResultReturnsPostCommitEffectsForNextToolCall(): void
    {
        $collector = new ToolBatchCollector($store = new TestToolBatchStore());

        TestToolBatchRegistration::register($collector, $store,
            runId: 'run-tool-handler-1',
            turnNo: 1,
            stepId: 'turn-1-step',
            toolCalls: [
                new ExecuteToolCall(
                    runId: 'run-tool-handler-1',
                    turnNo: 1,
                    stepId: 'turn-1-step',
                    attempt: 1,
                    idempotencyKey: 'exec-tool-a',
                    toolCallId: 'tool-a',
                    toolName: 'alpha',
                    args: [],
                    orderIndex: 0,
                ),
                new ExecuteToolCall(
                    runId: 'run-tool-handler-1',
                    turnNo: 1,
                    stepId: 'turn-1-step',
                    attempt: 1,
                    idempotencyKey: 'exec-tool-b',
                    toolCallId: 'tool-b',
                    toolName: 'beta',
                    args: [],
                    orderIndex: 1,
                ),
            ],
        );

        $handler = new ToolCallResultHandler(
            toolBatchCollector: $collector,
            eventFactory: new EventFactory(),
            toolCallExtractor: new ToolCallExtractor(),
            messageNormalizer: new AgentMessageNormalizer(),
            serializer: AttributeSerializerValidatorTestFactory::denormalizer(),
        );

        $state = RunStateBuilder::running('run-tool-handler-1')
            ->withVersion(5)
            ->withTurnNo(1)
            ->withLastSeq(6)
            ->withPendingToolCalls([
                'tool-a' => false,
                'tool-b' => false,
            ])
            ->withActiveStepId('turn-1-step')
            ->build()
            ->with(['currentToolCalls' => [
                new CurrentToolCallDTO(ToolBatchIdentity::fromTurnAndStep(1, 'turn-1-step'), 'tool-a', 0, RunOperationalToolCallStatusEnum::Running, 1),
                new CurrentToolCallDTO(ToolBatchIdentity::fromTurnAndStep(1, 'turn-1-step'), 'tool-b', 1, RunOperationalToolCallStatusEnum::Running, 1),
            ]]);

        $message = ToolCallResultBuilder::success('run-tool-handler-1')
            ->withTurnNo(1)
            ->withStepId('turn-1-step')
            ->withIdempotencyKey('tool-result-a')
            ->withToolCallId('tool-a')
            ->withOrderIndex(0)
            ->withResult([
                'tool_name' => 'alpha',
                'content' => [['type' => 'text', 'text' => 'A']],
            ])
            ->build();

        $result = $handler->handle($message, $state);

        $this->assertNotNull($result->nextState);
        $this->assertSame(RunStatus::Running, $result->nextState->status);
        $this->assertSame(6, $result->nextState->version);
        $this->assertSame(7, $result->nextState->lastSeq);
        $this->assertSame([
            'tool-a' => true,
            'tool-b' => false,
        ], $result->nextState->pendingToolCalls);
        $this->assertSame([RunOperationalToolCallStatusEnum::Completed, RunOperationalToolCallStatusEnum::Running], array_map(static fn (CurrentToolCallDTO $toolCall): RunOperationalToolCallStatusEnum => $toolCall->status, $result->nextState->currentToolCalls));

        $this->assertCount(1, $result->events);
        $this->assertSame('tool_execution_end', $result->events[0]->type);
        $this->assertSame(['tool_result'], array_keys($result->events[0]->payload));
        [$serializer] = AttributeSerializerValidatorTestFactory::create();
        $typedResult = (new ToolExecutionEndPayloadCodec($serializer))
            ->fromEventPayload($result->events[0]->payload);
        $this->assertSame('run-tool-handler-1', $typedResult->runId());
        $this->assertSame('turn-1-step', $typedResult->stepId());
        $this->assertSame('tool-result-a', $typedResult->idempotencyKey());
        $this->assertSame('tool-a', $typedResult->toolCallId);
        $this->assertSame($message->result, $typedResult->result);
        $this->assertFalse($typedResult->isError);

        $this->assertSame([], $result->effects);
        $this->assertCount(1, $result->postCommitEffects);
        $this->assertInstanceOf(ExecuteToolCall::class, $result->postCommitEffects[0]);
        $this->assertSame('tool-b', $result->postCommitEffects[0]->toolCallId);
        $this->assertCount(1, $result->postCommitActions);
        $this->assertInstanceOf(FinalizeToolBatchDTO::class, $result->postCommitActions[0]);
    }

    public function testUntrackedCurrentTokenRedeliveryIsIdempotentNoOp(): void
    {
        $handler = new ToolCallResultHandler(
            toolBatchCollector: new ToolBatchCollector(new TestToolBatchStore()),
            eventFactory: new EventFactory(),
            toolCallExtractor: new ToolCallExtractor(),
            messageNormalizer: new AgentMessageNormalizer(),
            serializer: AttributeSerializerValidatorTestFactory::denormalizer(),
        );

        $state = RunStateBuilder::running('run-untracked-current-token')
            ->withTurnNo(1)
            ->withActiveStepId('step-1')
            ->build();
        $message = ToolCallResultBuilder::success('run-untracked-current-token')
            ->withTurnNo(1)
            ->withStepId('step-1')
            ->withIdempotencyKey('untracked-result')
            ->withToolCallId('unknown-call')
            ->withOrderIndex(0)
            ->withResult(['tool_name' => 'read', 'content' => [['type' => 'text', 'text' => 'ignored']]])
            ->build();

        foreach ([$handler->handle($message, $state), $handler->handle($message, $state)] as $result) {
            $this->assertNull($result->nextState);
            $this->assertSame([], $result->events);
            $this->assertSame([], $result->effects);
            $this->assertSame([], $result->postCommitEffects);
            $this->assertSame([], $result->postCommitActions);
        }
    }

    public function testCancellingWithPendingToolCallsSynthesizesToolMessages(): void
    {
        $handler = new ToolCallResultHandler(
            toolBatchCollector: new ToolBatchCollector(new TestToolBatchStore()),
            eventFactory: new EventFactory(),
            toolCallExtractor: new ToolCallExtractor(),
            messageNormalizer: new AgentMessageNormalizer(),
            serializer: AttributeSerializerValidatorTestFactory::denormalizer(),
        );

        $assistantMsg = new AgentMessage(
            role: 'assistant',
            content: [['type' => 'text', 'text' => 'Let me check']],
            metadata: [
                'tool_calls' => [
                    ['id' => 'tc-cat', 'name' => 'bash', 'arguments' => ['command' => 'ls'], 'order_index' => 0],
                ],
            ],
        );

        $state = RunStateBuilder::running('run-cancel-test')
            ->withStatus(RunStatus::Cancelling)
            ->withVersion(3)
            ->withTurnNo(1)
            ->withLastSeq(4)
            ->withPendingToolCalls(['tc-cat' => false])
            ->withActiveStepId('turn-step-1')
            ->withMessages([$assistantMsg])
            ->build();

        $message = ToolCallResultBuilder::success('run-cancel-test')
            ->withTurnNo(1)
            ->withStepId('turn-step-1')
            ->withIdempotencyKey('tool-result-arriving')
            ->withToolCallId('tc-cat')
            ->withOrderIndex(0)
            ->withResult(['tool_name' => 'bash', 'content' => [['type' => 'text', 'text' => 'results']]])
            ->build();

        $result = $handler->handle($message, $state);

        // Next state assertions
        $this->assertNotNull($result->nextState);
        $this->assertSame(RunStatus::Cancelled, $result->nextState->status);
        $this->assertSame(4, $result->nextState->version);
        $this->assertSame(7, $result->nextState->lastSeq);
        $this->assertSame([], $result->nextState->pendingToolCalls);
        $this->assertNull($result->nextState->activeStepId);
        $this->assertNull($result->nextState->currentOperation);

        // Messages: original assistant + synthetic tool
        $this->assertCount(2, $result->nextState->messages);
        $this->assertSame('assistant', $result->nextState->messages[0]->role);
        $this->assertSame('tool', $result->nextState->messages[1]->role);
        $this->assertSame('tc-cat', $result->nextState->messages[1]->toolCallId);
        $this->assertFalse($result->nextState->messages[1]->isError);
        $this->assertSame('bash', $result->nextState->messages[1]->toolName);

        $this->assertSame(
            ['tool_execution_end', 'tool_batch_committed', 'agent_end'],
            array_map(static fn ($event): string => $event->type, $result->events),
        );
        $this->assertSame('cancelled', $result->events[2]->payload['reason']);

        $this->assertSame([], $result->effects);
        $this->assertSame([], $result->postCommitEffects);
    }

    public function testCancellingWithEmptyPendingCallsDoesNotSynthesize(): void
    {
        $handler = new ToolCallResultHandler(
            toolBatchCollector: new ToolBatchCollector(new TestToolBatchStore()),
            eventFactory: new EventFactory(),
            toolCallExtractor: new ToolCallExtractor(),
            messageNormalizer: new AgentMessageNormalizer(),
            serializer: AttributeSerializerValidatorTestFactory::denormalizer(),
        );

        $assistantMsg = new AgentMessage(
            role: 'assistant',
            content: [['type' => 'text', 'text' => 'Okay']],
        );

        $state = RunStateBuilder::running('run-cancel-empty')
            ->withStatus(RunStatus::Cancelling)
            ->withVersion(3)
            ->withTurnNo(1)
            ->withLastSeq(4)
            ->withPendingToolCalls([])
            ->withActiveStepId('turn-step-1')
            ->withMessages([$assistantMsg])
            ->build();

        $message = ToolCallResultBuilder::success('run-cancel-empty')
            ->withTurnNo(1)
            ->withStepId('turn-step-1')
            ->withIdempotencyKey('tool-result-arriving')
            ->withToolCallId('tc-old')
            ->withOrderIndex(0)
            ->withResult(['tool_name' => 'read', 'content' => [['type' => 'text', 'text' => 'done']]])
            ->build();

        $result = $handler->handle($message, $state);

        // Discarded stale work is observable only in metrics; no canonical result event.
        $this->assertCount(1, $result->events);
        $this->assertSame('agent_end', $result->events[0]->type);
        $this->assertSame('cancelled', $result->events[0]->payload['reason']);

        // Messages unchanged
        $this->assertCount(1, $result->nextState->messages);
        $this->assertSame('assistant', $result->nextState->messages[0]->role);

        $this->assertSame(RunStatus::Cancelled, $result->nextState->status);
    }

    public function testCancellingWithMultiplePendingToolCallsSynthesizesAll(): void
    {
        $handler = new ToolCallResultHandler(
            toolBatchCollector: new ToolBatchCollector(new TestToolBatchStore()),
            eventFactory: new EventFactory(),
            toolCallExtractor: new ToolCallExtractor(),
            messageNormalizer: new AgentMessageNormalizer(),
            serializer: AttributeSerializerValidatorTestFactory::denormalizer(),
        );

        $assistantMsg = new AgentMessage(
            role: 'assistant',
            content: [['type' => 'text', 'text' => 'Checking both']],
            metadata: [
                'tool_calls' => [
                    ['id' => 'tc-read-1', 'name' => 'read', 'arguments' => ['path' => './a.txt'], 'order_index' => 0],
                    ['id' => 'tc-read-2', 'name' => 'read', 'arguments' => ['path' => './b.txt'], 'order_index' => 1],
                ],
            ],
        );

        $state = RunStateBuilder::running('run-cancel-multi')
            ->withStatus(RunStatus::Cancelling)
            ->withVersion(3)
            ->withTurnNo(1)
            ->withLastSeq(4)
            ->withPendingToolCalls(['tc-read-2' => false, 'tc-done' => true, 'tc-read-1' => false])
            ->withActiveStepId('turn-step-1')
            ->withMessages([$assistantMsg, new AgentMessage(role: 'tool', content: [['type' => 'text', 'text' => 'completed']], toolCallId: 'tc-done')])
            ->build();

        $message = ToolCallResultBuilder::success('run-cancel-multi')
            ->withTurnNo(1)
            ->withStepId('turn-step-1')
            ->withIdempotencyKey('tool-result-arriving')
            ->withToolCallId('tc-read-1')
            ->withOrderIndex(0)
            ->withResult(['tool_name' => 'read', 'content' => [['type' => 'text', 'text' => 'a content']]])
            ->build();

        $result = $handler->handle($message, $state);

        $this->assertSame(
            ['tool_execution_end', 'tool_execution_end', 'tool_batch_committed', 'agent_end'],
            array_map(static fn ($event): string => $event->type, $result->events),
        );
        [$serializer] = AttributeSerializerValidatorTestFactory::create();
        $this->assertSame('tc-read-1', (new ToolExecutionEndPayloadCodec($serializer))->fromEventPayload($result->events[0]->payload)->toolCallId);
        $this->assertTrue((new ToolExecutionEndPayloadCodec($serializer))->fromEventPayload($result->events[1]->payload)->isError);

        $this->assertSame([null, 'tc-done', 'tc-read-1', 'tc-read-2'], array_column($result->nextState->messages, 'toolCallId'));

        $this->assertSame(RunStatus::Cancelled, $result->nextState->status);
        $this->assertSame([], $result->nextState->pendingToolCalls);
    }

    public function testCancellingWithPartialCompleteClosesAll(): void
    {
        $collector = new ToolBatchCollector($store = new TestToolBatchStore());
        TestToolBatchRegistration::register($collector, $store,
            runId: 'run-cancel-partial',
            turnNo: 1,
            stepId: 'turn-step-1',
            toolCalls: [
                new ExecuteToolCall(
                    runId: 'run-cancel-partial',
                    turnNo: 1,
                    stepId: 'turn-step-1',
                    attempt: 1,
                    idempotencyKey: 'exec-tc-done',
                    toolCallId: 'tc-done',
                    toolName: 'bash',
                    args: [],
                    orderIndex: 0,
                    mode: 'parallel',
                ),
                new ExecuteToolCall(
                    runId: 'run-cancel-partial',
                    turnNo: 1,
                    stepId: 'turn-step-1',
                    attempt: 1,
                    idempotencyKey: 'exec-tc-pending',
                    toolCallId: 'tc-pending',
                    toolName: 'read',
                    args: ['path' => './f.txt'],
                    orderIndex: 1,
                    mode: 'parallel',
                ),
            ],
        );

        $handler = new ToolCallResultHandler(
            toolBatchCollector: $collector,
            eventFactory: new EventFactory(),
            toolCallExtractor: new ToolCallExtractor(),
            messageNormalizer: new AgentMessageNormalizer(),
            serializer: AttributeSerializerValidatorTestFactory::denormalizer(),
        );

        $assistantMsg = new AgentMessage(
            role: 'assistant',
            content: [['type' => 'text', 'text' => 'Running tools']],
            metadata: [
                'tool_calls' => [
                    ['id' => 'tc-done', 'name' => 'bash', 'arguments' => [], 'order_index' => 0],
                    ['id' => 'tc-pending', 'name' => 'read', 'arguments' => ['path' => './f.txt'], 'order_index' => 1],
                ],
            ],
        );

        // Exact race window: A accepted while Running (received+end, no projection),
        // then cancel transition, then a Cancelling-path result for A (stale) or B.
        $runningState = RunStateBuilder::running('run-cancel-partial')
            ->withVersion(3)
            ->withTurnNo(1)
            ->withLastSeq(4)
            ->withPendingToolCalls(['tc-done' => false, 'tc-pending' => false])
            ->withActiveStepId('turn-step-1')
            ->withMessages([$assistantMsg])
            ->build();

        $doneResult = ToolCallResultBuilder::success('run-cancel-partial')
            ->withTurnNo(1)
            ->withStepId('turn-step-1')
            ->withIdempotencyKey('tool-result-done')
            ->withToolCallId('tc-done')
            ->withOrderIndex(0)
            ->withResult(['tool_name' => 'bash', 'content' => [['type' => 'text', 'text' => 'done']]])
            ->build();

        $partial = $handler->handle($doneResult, $runningState);
        $this->assertNotNull($partial->nextState);
        $this->assertSame(RunStatus::Running, $partial->nextState->status);
        $this->assertTrue($partial->nextState->pendingToolCalls['tc-done']);
        $this->assertFalse($partial->nextState->pendingToolCalls['tc-pending']);
        $this->assertCount(1, $partial->nextState->messages, 'Incomplete batch must defer tool message projection');

        $cancellingState = $partial->nextState->with([
            'status' => RunStatus::Cancelling,
            'version' => $partial->nextState->version + 1,
        ]);

        // Cancelling branch entry: stale redelivery of A's result (already true).
        $staleA = ToolCallResultBuilder::success('run-cancel-partial')
            ->withTurnNo(1)
            ->withStepId('turn-step-1')
            ->withIdempotencyKey('tool-result-done-redeliver')
            ->withToolCallId('tc-done')
            ->withOrderIndex(0)
            ->withResult(['tool_name' => 'bash', 'content' => [['type' => 'text', 'text' => 'done']]])
            ->build();

        $result = $handler->handle($staleA, $cancellingState);

        $this->assertNotNull($result->nextState);
        $this->assertSame(RunStatus::Cancelled, $result->nextState->status);
        $this->assertSame([], $result->nextState->pendingToolCalls);
        $this->assertCount(3, $result->nextState->messages);
        $this->assertSame('tool', $result->nextState->messages[1]->role);
        $this->assertSame('tc-done', $result->nextState->messages[1]->toolCallId);
        $this->assertSame('tool', $result->nextState->messages[2]->role);
        $this->assertSame('tc-pending', $result->nextState->messages[2]->toolCallId);

        $types = array_map(static fn ($e) => $e->type, $result->events);
        $this->assertContains(RunEventTypeEnum::ToolBatchCommitted->value, $types);
        $batchCommitted = null;
        foreach ($result->events as $event) {
            if (RunEventTypeEnum::ToolBatchCommitted->value === $event->type) {
                $batchCommitted = $event;
            }
        }
        $this->assertNotNull($batchCommitted);
        $this->assertSame(2, $batchCommitted->payload['count'] ?? null);

        $agentEnds = array_values(array_filter(
            $result->events,
            static fn ($e) => RunEventTypeEnum::AgentEnd->value === $e->type,
        ));
        $this->assertCount(1, $agentEnds);
        $this->assertSame('cancelled', $agentEnds[0]->payload['reason'] ?? null);

        $validator = new AgentMessageToolCallSequenceValidator();
        $validator->validate($result->nextState->messages);
        $validator->validate(array_merge(
            $result->nextState->messages,
            [new AgentMessage(role: 'user', content: [['type' => 'text', 'text' => 'continue']])],
        ));
    }

    public function testCancellationLoadsCompletedSiblingsOnceBeforeFinalization(): void
    {
        $results = [];
        $calls = [];
        foreach (['a', 'b'] as $index => $id) {
            $results[$id] = ToolCallResultBuilder::success('cancel-batch')->withStepId('tools')->withToolCallId($id)->withOrderIndex($index)->build();
            $calls[] = ['id' => $id, 'name' => 'web_search', 'arguments' => [], 'order_index' => $index];
        }
        $calls[] = ['id' => 'c', 'name' => 'web_search', 'arguments' => [], 'order_index' => 2];
        $batch = new ToolBatchStateDTO(['a' => 0, 'b' => 1, 'c' => 2], [], [], ['c' => true], $results, false);
        $store = $this->createMock(ToolBatchStoreInterface::class);
        // One ordered sibling read; only finalization hydrates the full batch.
        $store->expects($this->once())->method('loadResults')->with('cancel-batch', 1, 'tools')->willReturn($results);
        $store->expects($this->once())->method('load')->with('cancel-batch', 1, 'tools')->willReturn($batch);
        $handler = new ToolCallResultHandler(
            toolBatchCollector: new ToolBatchCollector($store),
            eventFactory: new EventFactory(),
            toolCallExtractor: new ToolCallExtractor(),
            messageNormalizer: new AgentMessageNormalizer(),
            serializer: AttributeSerializerValidatorTestFactory::denormalizer(),
        );
        $state = RunStateBuilder::running('cancel-batch')->withTurnNo(1)->withActiveStepId('tools')
            ->withPendingToolCalls(['a' => true, 'b' => true, 'c' => false])
            ->withMessages([new AgentMessage('assistant', [], metadata: ['tool_calls' => $calls])])->build()
            ->with(['status' => RunStatus::Cancelling]);
        $incoming = ToolCallResultBuilder::error('cancel-batch', 'cancelled')->withStepId('tools')->withToolCallId('c')->withOrderIndex(2)->build();
        $outcome = $handler->handle($incoming, $state);
        $this->assertNotNull($outcome->nextState);
        $this->assertSame(RunStatus::Cancelled, $outcome->nextState->status);
        $this->assertSame(['a', 'b', 'c'], array_map(static fn (AgentMessage $message): ?string => $message->toolCallId, \array_slice($outcome->nextState->messages, 1)));
        new AgentMessageToolCallSequenceValidator()->validate($outcome->nextState->messages);
    }

    public function testCancellingPreserveIncomingProjectsDeferredSiblingMessageOnly(): void
    {
        $collector = new ToolBatchCollector($store = new TestToolBatchStore());
        TestToolBatchRegistration::register($collector, $store,
            runId: 'run-cancel-preserve',
            turnNo: 1,
            stepId: 'turn-step-1',
            toolCalls: [
                new ExecuteToolCall(
                    runId: 'run-cancel-preserve',
                    turnNo: 1,
                    stepId: 'turn-step-1',
                    attempt: 1,
                    idempotencyKey: 'exec-tc-done',
                    toolCallId: 'tc-done',
                    toolName: 'bash',
                    args: [],
                    orderIndex: 0,
                    mode: 'parallel',
                ),
                new ExecuteToolCall(
                    runId: 'run-cancel-preserve',
                    turnNo: 1,
                    stepId: 'turn-step-1',
                    attempt: 1,
                    idempotencyKey: 'exec-tc-pending',
                    toolCallId: 'tc-pending',
                    toolName: 'bash',
                    args: [],
                    orderIndex: 1,
                    mode: 'parallel',
                ),
            ],
        );

        $handler = new ToolCallResultHandler(
            toolBatchCollector: $collector,
            eventFactory: new EventFactory(),
            toolCallExtractor: new ToolCallExtractor(),
            messageNormalizer: new AgentMessageNormalizer(),
            serializer: AttributeSerializerValidatorTestFactory::denormalizer(),
        );

        $assistantMsg = new AgentMessage(
            role: 'assistant',
            content: [['type' => 'text', 'text' => 'Running tools']],
            metadata: [
                'tool_calls' => [
                    ['id' => 'tc-done', 'name' => 'bash', 'arguments' => [], 'order_index' => 0],
                    ['id' => 'tc-pending', 'name' => 'bash', 'arguments' => [], 'order_index' => 1],
                ],
            ],
        );

        $runningState = RunStateBuilder::running('run-cancel-preserve')
            ->withVersion(3)
            ->withTurnNo(1)
            ->withLastSeq(4)
            ->withPendingToolCalls(['tc-done' => false, 'tc-pending' => false])
            ->withActiveStepId('turn-step-1')
            ->withMessages([$assistantMsg])
            ->build();

        $doneResult = ToolCallResultBuilder::success('run-cancel-preserve')
            ->withTurnNo(1)
            ->withStepId('turn-step-1')
            ->withIdempotencyKey('tool-result-done')
            ->withToolCallId('tc-done')
            ->withOrderIndex(0)
            ->withResult(['tool_name' => 'bash', 'content' => [['type' => 'text', 'text' => 'done']]])
            ->build();

        $partial = $handler->handle($doneResult, $runningState);
        $this->assertNotNull($partial->nextState);
        $this->assertTrue($partial->nextState->pendingToolCalls['tc-done']);
        $this->assertFalse($partial->nextState->pendingToolCalls['tc-pending']);
        $this->assertCount(1, $partial->nextState->messages);

        $cancellingState = $partial->nextState->with([
            'status' => RunStatus::Cancelling,
            'version' => $partial->nextState->version + 1,
        ]);

        // Exact observed entry: B's fresh cancelled result while Cancelling (preserveIncoming).
        $cancelledB = ToolCallResultBuilder::error('run-cancel-preserve', 'Tool execution cancelled by user.')
            ->withTurnNo(1)
            ->withStepId('turn-step-1')
            ->withIdempotencyKey('tool-result-pending-cancel')
            ->withToolCallId('tc-pending')
            ->withOrderIndex(1)
            ->withResult([
                'tool_name' => 'bash',
                'content' => [['type' => 'text', 'text' => 'Tool execution cancelled by user.']],
            ])
            ->withError(['type' => 'cancelled', 'message' => 'Tool execution cancelled by user.'])
            ->build();

        $result = $handler->handle($cancelledB, $cancellingState);

        $this->assertNotNull($result->nextState);
        $this->assertSame(RunStatus::Cancelled, $result->nextState->status);
        $this->assertSame([], $result->nextState->pendingToolCalls);
        $this->assertCount(3, $result->nextState->messages);
        $this->assertSame('tc-done', $result->nextState->messages[1]->toolCallId);
        $this->assertSame('tc-pending', $result->nextState->messages[2]->toolCallId);

        $batchCommitted = array_values(array_filter(
            $result->events,
            static fn ($event): bool => RunEventTypeEnum::ToolBatchCommitted->value === $event->type,
        ));
        $ends = array_values(array_filter(
            $result->events,
            static fn ($event): bool => RunEventTypeEnum::ToolExecutionEnd->value === $event->type,
        ));
        $this->assertCount(1, $batchCommitted);
        $this->assertSame(2, $batchCommitted[0]->payload['count'] ?? null);
        $this->assertCount(1, $ends);
        [$serializer] = AttributeSerializerValidatorTestFactory::create();
        $this->assertSame('tc-pending', (new ToolExecutionEndPayloadCodec($serializer))->fromEventPayload($ends[0]->payload)->toolCallId);

        $agentEnds = array_values(array_filter(
            $result->events,
            static fn ($e) => RunEventTypeEnum::AgentEnd->value === $e->type,
        ));
        $this->assertCount(1, $agentEnds);
        $this->assertSame('cancelled', $agentEnds[0]->payload['reason'] ?? null);

        $validator = new AgentMessageToolCallSequenceValidator();
        $validator->validate($result->nextState->messages);
    }

    public function testCancellingSyntheticMessagesPassValidator(): void
    {
        $handler = new ToolCallResultHandler(
            toolBatchCollector: new ToolBatchCollector(new TestToolBatchStore()),
            eventFactory: new EventFactory(),
            toolCallExtractor: new ToolCallExtractor(),
            messageNormalizer: new AgentMessageNormalizer(),
            serializer: AttributeSerializerValidatorTestFactory::denormalizer(),
        );

        $assistantMsg = new AgentMessage(
            role: 'assistant',
            content: [['type' => 'text', 'text' => 'Let me check']],
            metadata: [
                'tool_calls' => [
                    ['id' => 'tc-cat', 'name' => 'bash', 'arguments' => [], 'order_index' => 0],
                ],
            ],
        );

        $state = RunStateBuilder::running('run-cancel-valid')
            ->withStatus(RunStatus::Cancelling)
            ->withVersion(3)
            ->withTurnNo(1)
            ->withLastSeq(4)
            ->withPendingToolCalls(['tc-cat' => false])
            ->withActiveStepId('turn-step-1')
            ->withMessages([$assistantMsg])
            ->build();

        $message = ToolCallResultBuilder::success('run-cancel-valid')
            ->withTurnNo(1)
            ->withStepId('turn-step-1')
            ->withIdempotencyKey('tool-result-arriving')
            ->withToolCallId('tc-cat')
            ->withOrderIndex(0)
            ->withResult(['tool_name' => 'bash', 'content' => [['type' => 'text', 'text' => 'results']]])
            ->build();

        $result = $handler->handle($message, $state);

        // Append a continue message to simulate the user continuing after cancel
        $continueMsg = new AgentMessage(
            role: 'user',
            content: [['type' => 'text', 'text' => 'Continue']],
        );
        $messagesAfterCancel = array_merge($result->nextState->messages, [$continueMsg]);

        // Validator should NOT throw: assistant(tool_calls) → tool → user
        $validator = new AgentMessageToolCallSequenceValidator();
        $validator->validate($messagesAfterCancel);

        $this->assertCount(3, $messagesAfterCancel,
            'Cancellation + Continue produces valid assistant()->tool()->user() sequence');
    }

    public function testCancellingPreservesRichIncomingToolCallResult(): void
    {
        $richMessage = implode('
', [
            'Subagent scout cancelled by parent run.',
            'Artifact: agent_41d4ca5566368a6b',
            'Status: cancelled',
            'Use agent_retrieve (metadata/events/history) for partial child details.',
        ]);

        $handler = new ToolCallResultHandler(
            toolBatchCollector: new ToolBatchCollector(new TestToolBatchStore()),
            eventFactory: new EventFactory(),
            toolCallExtractor: new ToolCallExtractor(),
            messageNormalizer: new AgentMessageNormalizer(),
            serializer: AttributeSerializerValidatorTestFactory::denormalizer(),
        );

        $assistantMsg = new AgentMessage(
            role: 'assistant',
            content: [['type' => 'text', 'text' => 'Delegating']],
            metadata: [
                'tool_calls' => [
                    ['id' => 'tc-sub', 'name' => 'subagent', 'arguments' => ['agent' => 'scout', 'task' => 'sleep'], 'order_index' => 0],
                ],
            ],
        );

        $state = RunStateBuilder::running('run-cancel-subagent')
            ->withStatus(RunStatus::Cancelling)
            ->withVersion(3)
            ->withTurnNo(1)
            ->withLastSeq(4)
            ->withPendingToolCalls(['tc-sub' => false])
            ->withActiveStepId('turn-step-1')
            ->withMessages([$assistantMsg])
            ->build();

        $message = ToolCallResultBuilder::create('run-cancel-subagent')
            ->withTurnNo(1)
            ->withStepId('turn-step-1')
            ->withIdempotencyKey('tool-result-arriving')
            ->withToolCallId('tc-sub')
            ->withOrderIndex(0)
            ->withIsError(true)
            ->withResult([
                'tool_name' => 'subagent',
                'content' => [['type' => 'text', 'text' => $richMessage]],
            ])
            ->withError(['type' => 'cancelled', 'message' => $richMessage])
            ->build();

        $result = $handler->handle($message, $state);

        $this->assertSame('tool_execution_end', $result->events[0]->type);
        [$serializer] = AttributeSerializerValidatorTestFactory::create();
        $typed = (new ToolExecutionEndPayloadCodec($serializer))->fromEventPayload($result->events[0]->payload);
        $this->assertSame($richMessage, $typed->error['message']);
        $this->assertSame('cancelled', $typed->error['type']);
        $this->assertSame('tool', $result->nextState->messages[1]->role);
        $this->assertStringContainsString('Artifact: agent_41d4ca5566368a6b', $result->nextState->messages[1]->content[0]['text'] ?? '');
    }

    public function testFinalizedRedeliveryAfterCanonicalCommitIsIdempotentNoOp(): void
    {
        $store = $this->createSessionToolBatchStore();
        $collector = new ToolBatchCollector($store);

        TestToolBatchRegistration::register($collector, $store, 'run-redeliver-post', 1, 'step-1', [
            new ExecuteToolCall(
                runId: 'run-redeliver-post',
                turnNo: 1,
                stepId: 'step-1',
                attempt: 1,
                idempotencyKey: 'exec-call-1',
                toolCallId: 'call-1',
                toolName: 'read',
                args: [],
                orderIndex: 0,
            ),
        ]);

        $handler = new ToolCallResultHandler(
            toolBatchCollector: $collector,
            eventFactory: new EventFactory(),
            toolCallExtractor: new ToolCallExtractor(),
            messageNormalizer: new AgentMessageNormalizer(),
            serializer: AttributeSerializerValidatorTestFactory::denormalizer(),
        );

        $message = ToolCallResultBuilder::success('run-redeliver-post')
            ->withTurnNo(1)
            ->withStepId('step-1')
            ->withIdempotencyKey('result-call-1')
            ->withToolCallId('call-1')
            ->withOrderIndex(0)
            ->withResult([
                'tool_name' => 'read',
                'content' => [['type' => 'text', 'text' => 'committed-body']],
            ])
            ->build();

        $pendingState = RunStateBuilder::running('run-redeliver-post')
            ->withVersion(3)
            ->withTurnNo(1)
            ->withLastSeq(6)
            ->withPendingToolCalls(['call-1' => false])
            ->withActiveStepId('step-1')
            ->build();

        $first = $handler->handle($message, $pendingState);
        $this->assertNotNull($first->nextState);
        $this->assertSame([], $first->nextState->pendingToolCalls);
        $this->assertCount(1, $first->nextState->messages);
        $this->assertSame('tool', $first->nextState->messages[0]->role);
        $this->assertSame('call-1', $first->nextState->messages[0]->toolCallId);

        $committedState = $first->nextState;
        $redelivery = $handler->handle($message, $committedState);

        $this->assertNull($redelivery->nextState);
        $this->assertSame([], $redelivery->events);
        $this->assertSame([], $redelivery->postCommitActions);
        $this->assertSame([], $redelivery->postCommitEffects);
    }

    public function testFinalizedRedeliveryBeforeCanonicalCommitRecoversOnce(): void
    {
        $store = $this->createSessionToolBatchStore();
        $collector = new ToolBatchCollector($store);

        TestToolBatchRegistration::register($collector, $store, 'run-redeliver-pre', 1, 'step-1', [
            new ExecuteToolCall(
                runId: 'run-redeliver-pre',
                turnNo: 1,
                stepId: 'step-1',
                attempt: 1,
                idempotencyKey: 'exec-call-pre',
                toolCallId: 'call-pre',
                toolName: 'read',
                args: [],
                orderIndex: 0,
            ),
        ]);

        $handler = new ToolCallResultHandler(
            toolBatchCollector: $collector,
            eventFactory: new EventFactory(),
            toolCallExtractor: new ToolCallExtractor(),
            messageNormalizer: new AgentMessageNormalizer(),
            serializer: AttributeSerializerValidatorTestFactory::denormalizer(),
        );

        $message = ToolCallResultBuilder::success('run-redeliver-pre')
            ->withTurnNo(1)
            ->withStepId('step-1')
            ->withIdempotencyKey('result-call-pre')
            ->withToolCallId('call-pre')
            ->withOrderIndex(0)
            ->withResult([
                'tool_name' => 'read',
                'content' => [['type' => 'text', 'text' => 'recover-body']],
            ])
            ->build();

        $pendingState = RunStateBuilder::running('run-redeliver-pre')
            ->withVersion(2)
            ->withTurnNo(1)
            ->withLastSeq(4)
            ->withPendingToolCalls(['call-pre' => false])
            ->withActiveStepId('step-1')
            ->build();

        $first = $handler->handle($message, $pendingState);
        $this->assertNotNull($first->nextState);
        $this->assertSame([], $first->nextState->pendingToolCalls);

        $recoveryState = RunStateBuilder::running('run-redeliver-pre')
            ->withVersion(2)
            ->withTurnNo(1)
            ->withLastSeq(4)
            ->withPendingToolCalls(['call-pre' => false])
            ->withActiveStepId('step-1')
            ->build();

        $recovery = $handler->handle($message, $recoveryState);
        $this->assertNotNull($recovery->nextState);
        $this->assertSame([], $recovery->nextState->pendingToolCalls);
        $this->assertCount(1, $recovery->nextState->messages);
        $eventTypes = array_map(static fn ($e) => $e->type, $recovery->events);
        $this->assertContains('tool_batch_committed', $eventTypes);
    }

    public function testAResultOfALaterTurnThatReusesACallIdAndItsDetailsIsCollectedForItsOwnStep(): void
    {
        [$handler, $awaiting, , $second] = $this->awaitingStepThatReusesTheCallIdOfTheFirst(2);

        $collected = $handler->handle($second, $awaiting);

        $this->assertNotNull($collected->nextState);
        $this->assertSame([RunEventTypeEnum::ToolExecutionEnd->value, RunEventTypeEnum::ToolBatchCommitted->value], array_map(static fn ($e) => $e->type, $collected->events));
        $this->assertSame([], $collected->nextState->pendingToolCalls);
        $this->assertCount(2, $collected->nextState->messages);
        $this->assertNotEmpty($collected->postCommitActions);
    }

    public function testARedeliveryOfAnEarlierTurnsResultIsDroppedThoughItsCallIdIsAwaitedAgain(): void
    {
        [$handler, $awaiting, $first, $second] = $this->awaitingStepThatReusesTheCallIdOfTheFirst(2);

        // The earlier turn's settled batch can outlive its commit, so admission can hand its result over once more.
        $stale = $handler->handle($first, $awaiting);

        $this->assertNull($stale->nextState);
        $this->assertSame([], $stale->events);
        $this->assertSame([], $stale->postCommitActions);
        $this->assertSame([], $stale->postCommitEffects);

        $collected = $handler->handle($second, $awaiting);

        $this->assertNotNull($collected->nextState);
        $this->assertSame([RunEventTypeEnum::ToolExecutionEnd->value, RunEventTypeEnum::ToolBatchCommitted->value], array_map(static fn ($e) => $e->type, $collected->events));
    }

    public function testAResultOfALaterStepOfTheSameTurnThatReusesACallIdAndItsDetailsIsCollectedForItsOwnStep(): void
    {
        [$handler, $awaiting, $first, $second] = $this->awaitingStepThatReusesTheCallIdOfTheFirst(1);

        // The turn is the same, so only the step tells the earlier result apart.
        $stale = $handler->handle($first, $awaiting);

        $this->assertNull($stale->nextState);
        $this->assertSame([], $stale->events);

        $collected = $handler->handle($second, $awaiting);

        $this->assertNotNull($collected->nextState);
        $this->assertSame([RunEventTypeEnum::ToolExecutionEnd->value, RunEventTypeEnum::ToolBatchCommitted->value], array_map(static fn ($e) => $e->type, $collected->events));
        $this->assertSame([], $collected->nextState->pendingToolCalls);
        $this->assertCount(2, $collected->nextState->messages);
    }

    public function testAParallelBatchWhoseEveryCallIdWasSeenInAnEarlierTurnIsCollectedInAnyOrder(): void
    {
        [$handler, $collector, $store] = $this->handlerOverASessionBatchStore();
        $result = [
            'tool_name' => 'read',
            'content' => [['type' => 'text', 'text' => 'same answer']],
            'details' => ['duration_ms' => 3],
        ];

        $this->registerReusedBatch($collector, $store, 'run-reused-batch', 1, 'step-1', ['call-1', 'call-2']);
        $first = $handler->handle(
            $this->reusedCallResult('run-reused-batch', 1, 'step-1', 'call-1', 0, $result),
            RunStateBuilder::running('run-reused-batch')->withVersion(3)->withTurnNo(1)->withLastSeq(6)
                ->withPendingToolCalls(['call-1' => false, 'call-2' => false])->withActiveStepId('step-1')->build(),
        );
        $this->assertSame(['call-1' => true, 'call-2' => false], $first->nextState->pendingToolCalls);
        $this->assertCount(0, $first->nextState->messages, 'An incomplete batch defers its tool messages');
        $this->acceptIntoTheStore($store, $first);
        $completed = $handler->handle($this->reusedCallResult('run-reused-batch', 1, 'step-1', 'call-2', 1, $result), $first->nextState);
        $this->assertSame(['call-1', 'call-2'], array_map(static fn ($message): string => $message->toolCallId, $completed->nextState->messages));

        $this->registerReusedBatch($collector, $store, 'run-reused-batch', 2, 'step-2', ['call-1', 'call-2']);
        $awaiting = RunStateBuilder::running('run-reused-batch')->withVersion(9)->withTurnNo(2)->withLastSeq(18)
            ->withPendingToolCalls(['call-1' => false, 'call-2' => false])->withActiveStepId('step-2')->withMessages($completed->nextState->messages)->build();
        // The result of the call that an earlier turn answered first arrives last.
        $second = $handler->handle($this->reusedCallResult('run-reused-batch', 2, 'step-2', 'call-2', 1, $result), $awaiting);
        $this->assertSame(['call-1' => false, 'call-2' => true], $second->nextState->pendingToolCalls);
        $this->assertCount(2, $second->nextState->messages);
        $this->acceptIntoTheStore($store, $second);

        $collected = $handler->handle($this->reusedCallResult('run-reused-batch', 2, 'step-2', 'call-1', 0, $result), $second->nextState);

        $this->assertNotNull($collected->nextState);
        $this->assertSame([RunEventTypeEnum::ToolExecutionEnd->value, RunEventTypeEnum::ToolBatchCommitted->value], array_map(static fn ($e) => $e->type, $collected->events));
        $this->assertSame([], $collected->nextState->pendingToolCalls);
        // Collected whatever the arrival order, and projected in the order the model asked for the calls.
        $this->assertSame(['call-1', 'call-2', 'call-1', 'call-2'], array_map(static fn ($message): string => $message->toolCallId, $collected->nextState->messages));
    }

    public function testACancelledTurnThatReusesTheCallIdsOfAnEarlierTurnProjectsItsOwnResults(): void
    {
        [$handler, $collector, $store] = $this->handlerOverASessionBatchStore();
        $runId = 'run-cancel-reused';
        $earlier = [
            new AgentMessage('assistant', [], metadata: ['tool_calls' => [
                ['id' => 'call-1', 'name' => 'read', 'arguments' => [], 'order_index' => 0],
                ['id' => 'call-2', 'name' => 'read', 'arguments' => [], 'order_index' => 1],
            ]]),
            new AgentMessage('tool', [['type' => 'text', 'text' => 'turn 1 first']], toolCallId: 'call-1', metadata: ['order_index' => 0]),
            new AgentMessage('tool', [['type' => 'text', 'text' => 'turn 1 second']], toolCallId: 'call-2', metadata: ['order_index' => 1]),
            new AgentMessage('assistant', [], metadata: ['tool_calls' => [
                ['id' => 'call-1', 'name' => 'read', 'arguments' => [], 'order_index' => 0],
                ['id' => 'call-2', 'name' => 'read', 'arguments' => [], 'order_index' => 1],
            ]]),
        ];
        $this->registerReusedBatch($collector, $store, $runId, 2, 'step-2', ['call-1', 'call-2']);
        $running = RunStateBuilder::running($runId)->withVersion(5)->withTurnNo(2)->withLastSeq(12)
            ->withPendingToolCalls(['call-1' => false, 'call-2' => false])->withActiveStepId('step-2')->withMessages($earlier)->build();
        $first = $handler->handle($this->reusedCallResult($runId, 2, 'step-2', 'call-1', 0, ['tool_name' => 'read', 'content' => [['type' => 'text', 'text' => 'turn 2 first']]]), $running);
        $this->acceptIntoTheStore($store, $first);

        // Cancelled with call-1 accepted but deferred, then call-2 answers while Cancelling.
        $cancelled = $handler->handle(
            $this->reusedCallResult($runId, 2, 'step-2', 'call-2', 1, ['tool_name' => 'read', 'content' => [['type' => 'text', 'text' => 'turn 2 second']]]),
            $first->nextState->with(['status' => RunStatus::Cancelling]),
        );

        $this->assertNotNull($cancelled->nextState);
        $this->assertSame(RunStatus::Cancelled, $cancelled->nextState->status);
        $this->assertSame(['turn 2 first', 'turn 2 second'], array_map(
            static fn (AgentMessage $message): ?string => $message->content[0]['text'] ?? null,
            \array_slice($cancelled->nextState->messages, 4),
        ));
        new AgentMessageToolCallSequenceValidator()->validate([...$cancelled->nextState->messages, new AgentMessage('user', [['type' => 'text', 'text' => 'Continue']])]);
    }

    public function testAnEarlierTurnsResultArrivingWhileCancellingIsNotRecordedAsTheAnswerOfTheReusedCallId(): void
    {
        [$handler] = $this->handlerOverASessionBatchStore();
        $runId = 'run-cancel-stale';
        $call = ['id' => 'call-1', 'name' => 'read', 'arguments' => [], 'order_index' => 0];
        $cancelling = RunStateBuilder::running($runId)->withStatus(RunStatus::Cancelling)->withVersion(5)->withTurnNo(2)->withLastSeq(12)
            ->withPendingToolCalls(['call-1' => false])->withActiveStepId('step-2')->withMessages([
                new AgentMessage('assistant', [], metadata: ['tool_calls' => [$call]]),
                new AgentMessage('tool', [['type' => 'text', 'text' => 'turn 1 answer']], toolCallId: 'call-1', metadata: ['order_index' => 0]),
                new AgentMessage('assistant', [], metadata: ['tool_calls' => [$call]]),
            ])->build();

        // Batch cleanup after a commit is best effort, so admission can still hand over the earlier turn's result.
        $stale = $this->reusedCallResult($runId, 1, 'step-1', 'call-1', 0, ['tool_name' => 'read', 'content' => [['type' => 'text', 'text' => 'turn 1 answer']]]);
        $cancelled = $handler->handle($stale, $cancelling);

        $this->assertNotNull($cancelled->nextState);
        $this->assertSame(RunStatus::Cancelled, $cancelled->nextState->status);
        $this->assertCount(4, $cancelled->nextState->messages);
        $this->assertSame('Tool execution cancelled by user.', $cancelled->nextState->messages[3]->content[0]['text'] ?? null);
        [$serializer] = AttributeSerializerValidatorTestFactory::create();
        $ends = array_values(array_filter($cancelled->events, static fn ($event): bool => RunEventTypeEnum::ToolExecutionEnd->value === $event->type));
        $this->assertCount(1, $ends);
        $end = (new ToolExecutionEndPayloadCodec($serializer))->fromEventPayload($ends[0]->payload);
        $this->assertSame([2, 'step-2', true], [$end->turnNo(), $end->stepId(), $end->isError]);
        $committed = array_values(array_filter($cancelled->events, static fn ($event): bool => RunEventTypeEnum::ToolBatchCommitted->value === $event->type));
        $this->assertSame(['count' => 1, 'turn_no' => 2, 'step_id' => 'step-2'], $committed[0]->payload ?? null);
    }

    public function testCancellingSyntheticUnresolvedToolExecutionEndHasResultAndCancellationMetadata(): void
    {
        $handler = new ToolCallResultHandler(
            toolBatchCollector: new ToolBatchCollector(new TestToolBatchStore()),
            eventFactory: new EventFactory(),
            toolCallExtractor: new ToolCallExtractor(),
            messageNormalizer: new AgentMessageNormalizer(),
            serializer: AttributeSerializerValidatorTestFactory::denormalizer(),
        );

        $assistantMsg = new AgentMessage(
            role: 'assistant',
            content: [['type' => 'text', 'text' => 'Running']],
            metadata: [
                'tool_calls' => [
                    ['id' => 'tc-only', 'name' => 'bash', 'arguments' => [], 'order_index' => 0],
                ],
            ],
        );

        $state = RunStateBuilder::running('run-cancel-synth-meta')
            ->withStatus(RunStatus::Cancelling)
            ->withVersion(1)
            ->withTurnNo(1)
            ->withLastSeq(2)
            ->withPendingToolCalls(['tc-only' => false])
            ->withActiveStepId('turn-step-1')
            ->withMessages([$assistantMsg])
            ->build();

        // Stale unrelated result triggers synthesis for unresolved pending only.
        $message = ToolCallResultBuilder::success('run-cancel-synth-meta')
            ->withTurnNo(1)
            ->withStepId('turn-step-1')
            ->withIdempotencyKey('stale')
            ->withToolCallId('tc-other')
            ->withOrderIndex(0)
            ->withResult(['tool_name' => 'read', 'content' => [['type' => 'text', 'text' => 'ignored']]])
            ->build();

        $result = $handler->handle($message, $state);

        $toolEnd = null;
        foreach ($result->events as $event) {
            if ('tool_execution_end' === $event->type) {
                $toolEnd = $event;
                break;
            }
        }

        $this->assertNotNull($toolEnd);
        [$serializer] = AttributeSerializerValidatorTestFactory::create();
        $typed = (new ToolExecutionEndPayloadCodec($serializer))->fromEventPayload($toolEnd->payload);
        $text = 'Tool execution cancelled by user.';
        $this->assertSame('run-cancel-synth-meta', $typed->runId());
        $this->assertSame(1, $typed->turnNo());
        $this->assertSame('turn-step-1', $typed->stepId());
        $this->assertSame(1, $typed->attempt());
        $this->assertSame(hash('sha256', 'cancel-run-cancel-synth-meta-tc-only'), $typed->idempotencyKey());
        $this->assertSame('tc-only', $typed->toolCallId);
        $this->assertSame(0, $typed->orderIndex);
        $this->assertTrue($typed->isError);
        $this->assertSame(['tool_name' => 'bash', 'content' => [['type' => 'text', 'text' => $text]]], $typed->result);
        $this->assertSame(['type' => 'cancelled', 'message' => $text], $typed->error);
        $this->assertSame('Tool execution cancelled by user.', $result->nextState->messages[1]->content[0]['text'] ?? null);
    }

    public function testMixedSubagentCancellationPreservesCompletedSiblingResult(): void
    {
        $store = $this->createSessionToolBatchStore();
        $collector = new ToolBatchCollector($store);
        $runId = 'run-cancel-subagent-retention';
        $subagent = new ExecuteToolCall(
            runId: $runId, turnNo: 1, stepId: 'tools', attempt: 1,
            idempotencyKey: 'subagent-execution', toolCallId: 'subagent-call', toolName: 'subagent', args: [],
            orderIndex: 1, mode: 'parallel',
            launchContext: new ToolLaunchInputReferenceDTO(
                producingRunId: $runId, producingTurnNo: 1, producingModel: 'test-model',
                producingStepId: 'tools', toolCallId: 'subagent-call', sha256: str_repeat('a', 64), bytes: 100,
            ),
        );
        TestToolBatchRegistration::register($collector, $store, $runId, 1, 'tools', [
            new ExecuteToolCall(
                runId: $runId, turnNo: 1, stepId: 'tools', attempt: 1,
                idempotencyKey: 'read-execution', toolCallId: 'read-call', toolName: 'read',
                args: ['path' => 'file.txt'], orderIndex: 0, mode: 'parallel',
            ),
            $subagent,
        ]);
        $read = ToolCallResultBuilder::success($runId)->withTurnNo(1)->withStepId('tools')
            ->withToolCallId('read-call')->withOrderIndex(0)
            ->withResult(['tool_name' => 'read', 'content' => [['type' => 'text', 'text' => 'saved read result']]])->build();
        $this->assertFalse(TestToolBatchCoordination::collect($collector, $store, $read)->complete);
        $handler = new ToolCallResultHandler(
            toolBatchCollector: $collector, eventFactory: new EventFactory(),
            toolCallExtractor: new ToolCallExtractor(), messageNormalizer: new AgentMessageNormalizer(),
            serializer: AttributeSerializerValidatorTestFactory::denormalizer(),
        );
        $state = RunStateBuilder::running($runId)->withTurnNo(1)->withActiveStepId('tools')
            ->withPendingToolCalls(['read-call' => true, 'subagent-call' => false])
            ->withMessages([new AgentMessage(role: 'assistant', content: [], metadata: ['tool_calls' => [
                ['id' => 'read-call', 'name' => 'read', 'arguments' => ['path' => 'file.txt'], 'order_index' => 0],
                ['id' => 'subagent-call', 'name' => 'subagent', 'arguments' => [], 'order_index' => 1],
            ]])])->build()->with(['status' => RunStatus::Cancelling]);
        $result = $handler->handle($read, $state);
        $this->assertNotNull($result->nextState);
        $this->assertSame(RunStatus::Cancelled, $result->nextState->status);
        $this->assertSame('saved read result', $result->nextState->messages[1]->content[0]['text']);
        $this->assertNotNull($subagent->launchContext);
        $this->assertSame('subagent-call', $subagent->launchContext->toolCallId);
    }

    /**
     * A model or an endpoint that numbers its call ids per request gives every turn the same id; the tool answers the same.
     *
     * @param int $secondTurnNo The turn of the step that awaits the id again: a later turn, or the same turn at a later step
     *
     * @return array{ToolCallResultHandler, RunState, ToolCallResult, ToolCallResult} The handler, the state of that step awaiting its call, and the result of each step
     */
    private function awaitingStepThatReusesTheCallIdOfTheFirst(int $secondTurnNo): array
    {
        [$handler, $collector, $store] = $this->handlerOverASessionBatchStore();
        $result = [
            'tool_name' => 'read',
            'content' => [['type' => 'text', 'text' => 'same answer']],
            'details' => ['duration_ms' => 3],
        ];
        $this->registerReusedBatch($collector, $store, 'run-reused-id', 1, 'step-1', ['call-1']);
        $first = $handler->handle(
            $this->reusedCallResult('run-reused-id', 1, 'step-1', 'call-1', 0, $result),
            RunStateBuilder::running('run-reused-id')->withVersion(3)->withTurnNo(1)->withLastSeq(6)
                ->withPendingToolCalls(['call-1' => false])->withActiveStepId('step-1')->build(),
        );
        $this->assertCount(1, $first->nextState->messages);
        $this->registerReusedBatch($collector, $store, 'run-reused-id', $secondTurnNo, 'step-2', ['call-1']);
        $awaiting = RunStateBuilder::running('run-reused-id')->withVersion(5)->withTurnNo($secondTurnNo)->withLastSeq(12)
            ->withPendingToolCalls(['call-1' => false])->withActiveStepId('step-2')->withMessages($first->nextState->messages)->build();

        return [$handler, $awaiting, $this->reusedCallResult('run-reused-id', 1, 'step-1', 'call-1', 0, $result), $this->reusedCallResult('run-reused-id', $secondTurnNo, 'step-2', 'call-1', 0, $result)];
    }

    /** @return array{ToolCallResultHandler, ToolBatchCollector, ToolBatchStoreInterface} */
    private function handlerOverASessionBatchStore(): array
    {
        $store = $this->createSessionToolBatchStore();
        $collector = new ToolBatchCollector($store);
        $handler = new ToolCallResultHandler(
            toolBatchCollector: $collector,
            eventFactory: new EventFactory(),
            toolCallExtractor: new ToolCallExtractor(),
            messageNormalizer: new AgentMessageNormalizer(),
            serializer: AttributeSerializerValidatorTestFactory::denormalizer(),
        );

        return [$handler, $collector, $store];
    }

    /** @param list<string> $toolCallIds */
    private function registerReusedBatch(ToolBatchCollector $collector, ToolBatchStoreInterface $store, string $runId, int $turnNo, string $stepId, array $toolCallIds): void
    {
        $calls = [];
        foreach ($toolCallIds as $orderIndex => $toolCallId) {
            $calls[] = new ExecuteToolCall(runId: $runId, turnNo: $turnNo, stepId: $stepId, attempt: 1, idempotencyKey: 'exec-'.$turnNo.'-'.$stepId.'-'.$toolCallId, toolCallId: $toolCallId, toolName: 'read', args: [], orderIndex: $orderIndex);
        }
        TestToolBatchRegistration::register($collector, $store, $runId, $turnNo, $stepId, $calls);
    }

    /** @param array<string, mixed> $result */
    private function reusedCallResult(string $runId, int $turnNo, string $stepId, string $toolCallId, int $orderIndex, array $result): ToolCallResult
    {
        return ToolCallResultBuilder::success($runId)->withTurnNo($turnNo)->withStepId($stepId)->withIdempotencyKey('result-'.$turnNo.'-'.$stepId.'-'.$toolCallId)
            ->withToolCallId($toolCallId)->withOrderIndex($orderIndex)->withResult($result)->build();
    }

    /** What production does with the actions of an incomplete batch: the accepted results are written into the store. */
    private function acceptIntoTheStore(ToolBatchStoreInterface $store, HandlerResult $accepted): void
    {
        foreach ($accepted->postCommitActions as $action) {
            TestToolBatchCoordination::finalize($store, $action instanceof FinalizeToolBatchDTO ? $action : null);
        }
    }

    private function createSessionToolBatchStore(): ToolBatchStoreInterface
    {
        return new TestToolBatchStore();
    }
}
