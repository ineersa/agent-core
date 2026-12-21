<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Agent\Execution\Subagent\Batch\Deferred\Lifecycle;

use Ineersa\AgentCore\Application\Handler\CompleteDeferredToolCallHandler;
use Ineersa\AgentCore\Application\Handler\CoordinationActionValidator;
use Ineersa\AgentCore\Application\Handler\ExecuteToolCallWorker;
use Ineersa\AgentCore\Application\Handler\HookDispatcher;
use Ineersa\AgentCore\Application\Handler\RunLockManager;
use Ineersa\AgentCore\Application\Handler\RunTracer;
use Ineersa\AgentCore\Application\Handler\StepDispatcher;
use Ineersa\AgentCore\Application\Handler\ToolBatchCollector;
use Ineersa\AgentCore\Application\Handler\ToolCallResultFactory;
use Ineersa\AgentCore\Application\Handler\ToolExecutionResultStore;
use Ineersa\AgentCore\Application\Pipeline\PendingTransitionRecovery;
use Ineersa\AgentCore\Application\Pipeline\RunCommit;
use Ineersa\AgentCore\Application\Pipeline\RunMessageProcessor;
use Ineersa\AgentCore\Application\Pipeline\ToolExecutionEndPayloadCodec;
use Ineersa\AgentCore\Application\Replay\ReplayAssistantMessageFactory;
use Ineersa\AgentCore\Application\Replay\RunStateReducer;
use Ineersa\AgentCore\Contract\ActiveRunContextInterface;
use Ineersa\AgentCore\Contract\AgentRunnerInterface;
use Ineersa\AgentCore\Contract\EventStoreInterface;
use Ineersa\AgentCore\Contract\Exception\RunContextNotLoadedException;
use Ineersa\AgentCore\Contract\History\HistoryTailDiscardInterface;
use Ineersa\AgentCore\Contract\PreparedTransitionEventStoreInterface;
use Ineersa\AgentCore\Contract\Tool\DeferredToolCompletionRepositoryInterface;
use Ineersa\AgentCore\Contract\Tool\DeferredToolCompletionStatusEnum;
use Ineersa\AgentCore\Contract\Tool\ToolBatchStoreInterface;
use Ineersa\AgentCore\Contract\Tool\ToolExecutorInterface;
use Ineersa\AgentCore\Contract\Tool\ToolLaunchInputStoreInterface;
use Ineersa\AgentCore\Domain\Event\DeferredToolCompletionRegisteredEvent;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Domain\Event\RunEventTypeEnum;
use Ineersa\AgentCore\Domain\Extension\AfterTurnCommitEventSummary;
use Ineersa\AgentCore\Domain\Extension\AfterTurnCommitHookContext;
use Ineersa\AgentCore\Domain\Message\AgentMessage;
use Ineersa\AgentCore\Domain\Message\AgentMessageNormalizer;
use Ineersa\AgentCore\Domain\Message\CommitSubagentProgress;
use Ineersa\AgentCore\Domain\Message\CompleteDeferredToolCall;
use Ineersa\AgentCore\Domain\Message\ExecuteToolCall;
use Ineersa\AgentCore\Domain\Message\ToolCallResult;
use Ineersa\AgentCore\Domain\Run\RunState;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\AgentCore\Domain\Run\StartRunInput;
use Ineersa\AgentCore\Domain\Tool\DeferredToolCompletionCorrelation;
use Ineersa\AgentCore\Tests\Support\AttributeSerializerValidatorTestFactory;
use Ineersa\AgentCore\Tests\Support\Builder\RunStateBuilder;
use Ineersa\AgentCore\Tests\Support\InMemoryCommandStore;
use Ineersa\AgentCore\Tests\Support\InMemoryEventStore;
use Ineersa\AgentCore\Tests\Support\NullRunOperationalStatusReader;
use Ineersa\AgentCore\Tests\Support\PreparedEventStoreSeeder;
use Ineersa\AgentCore\Tests\Support\TestActiveRunContext;
use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\AgentCore\Tests\Support\TestMessageBus;
use Ineersa\AgentCore\Tests\Support\TestToolBatchRegistration;
use Ineersa\AgentCore\Tests\Support\TestTransitionFinalizerFactory;
use Ineersa\CodingAgent\Agent\Artifact\AgentArtifactRegistry;
use Ineersa\CodingAgent\Agent\Artifact\AgentArtifactRetrievalService;
use Ineersa\CodingAgent\Agent\Artifact\AgentArtifactStatusEnum;
use Ineersa\CodingAgent\Agent\Artifact\AgentRetrieveArgumentsDTO;
use Ineersa\CodingAgent\Agent\Execution\ChildRun\Contract\ChildRunBatchLifecyclePolicyDTO;
use Ineersa\CodingAgent\Agent\Execution\ChildRun\Contract\ChildRunIdentityDTO;
use Ineersa\CodingAgent\Agent\Execution\ChildRun\Contract\ChildRunTerminalOutcomeDTO;
use Ineersa\CodingAgent\Agent\Execution\ChildRun\Lifecycle\ChildRunArtifactLifecycleService;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Completion\DeferredSubagentBatchChildOutcomeFactory;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Completion\DeferredSubagentBatchCompletionDispatcher;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Completion\DeferredSubagentBatchTerminalCompletionService;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Completion\DTO\DeferredSubagentCompletionSourceDTO;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Interruption\DeferredSubagentBatchInterruptionCompletionService;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Interruption\DeferredSubagentBatchInterruptionService;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Interruption\DeferredSubagentBatchParentCancelHookSubscriber;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Interruption\InterruptDeferredSubagentBatchMessage;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Launch\DeferredSubagentBatchChildIntentDTO;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Launch\DeferredSubagentBatchIdentityFactory;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Lifecycle\DeferredSubagentBatchLifecycleDeliveryService;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Lifecycle\DeferredToolCompletionRegisteredBatchListener;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Lifecycle\DeliverDeferredSubagentBatchLifecycleMessage;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Observation\ObserveDeferredSubagentBatchChildTurnHandler;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Observation\ObserveDeferredSubagentBatchChildTurnMessage;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Progress\DeferredSubagentBatchProgressDeliveryService;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Progress\DeferredSubagentBatchProgressSnapshotFactory;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Projection\DeferredSubagentChildLaunchStatusEnum;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Recovery\DeferredSubagentBatchRecoveryService;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Deferred\DeferredChildRunEventProjector;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Deferred\DeferredChildRunLifecycleProjectionDTO;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Deferred\DeferredSubagentInterruptionKindEnum;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Progress\SubagentProgressEventAppender;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Result\SubagentChildRunArtifactFinalizer;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Result\SubagentChildRunHandoffRenderer;
use Ineersa\CodingAgent\Agent\Execution\SubagentChildProgressSummaryBuilder;
use Ineersa\CodingAgent\Agent\Execution\SubagentProgressSnapshotBuilder;
use Ineersa\CodingAgent\Application\Message\ConsumeSubagentProgressDTO;
use Ineersa\CodingAgent\Application\Message\DTO\BackgroundChildInvocationDTO;
use Ineersa\CodingAgent\Application\Message\DTO\DeliverBackgroundCompletionDTO;
use Ineersa\CodingAgent\Application\Message\DTO\MarkChildBackgroundedDTO;
use Ineersa\CodingAgent\Application\Pipeline\BackgroundChildInvocationHandler;
use Ineersa\CodingAgent\Application\Pipeline\CommitSubagentProgressHandler;
use Ineersa\CodingAgent\Application\Pipeline\SubagentProgressCoordinationHandler;
use Ineersa\CodingAgent\Config\OutputCapConfig;
use Ineersa\CodingAgent\Entity\DeferredSubagentBatchRepository;
use Ineersa\CodingAgent\Entity\DeferredSubagentChildRepository;
use Ineersa\CodingAgent\Extension\Session\ExtensionSessionContext;
use Ineersa\CodingAgent\Extension\Session\ExtensionSessionEventPublisher;
use Ineersa\CodingAgent\Repository\RunOperationalProjectionRepository;
use Ineersa\CodingAgent\Runtime\Contract\RuntimeEventSinkInterface;
use Ineersa\CodingAgent\Runtime\DTO\SubagentProgressSnapshotDTO;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventMapper;
use Ineersa\CodingAgent\Session\Contract\RunHistorySourceProviderInterface;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Session\History\RunPresentationReader;
use Ineersa\CodingAgent\Session\ToolBatchRunStoragePathsInterface;
use Ineersa\CodingAgent\Tests\Support\SubagentProgressSerializerTestSupport;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use Ineersa\CodingAgent\Tool\OutputCap;
use Ineersa\CodingAgent\Tool\OutputCapLlmTransformHook;
use Ineersa\CodingAgent\Tool\ToolRuntime;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;

#[Group('db')]
final class DeferredSubagentBatchLifecycleTest extends IsolatedKernelTestCase
{
    public function testObservationProjectsChildCursorAndAggregateRevisionWithGapAndDuplicateSemantics(): void
    {
        $repo = self::getContainer()->get(DeferredSubagentBatchRepository::class);
        $factory = new DeferredSubagentBatchIdentityFactory();
        $parent = 'parent-batch-obs';
        $tool = 'tool-batch-obs';
        $lifecycle = $factory->batchLifecycleId($parent, $tool);
        $c1 = $factory->childIdentity($parent, $tool, 1);
        $repo->reserveBatch(
            lifecycleId: $lifecycle,
            parentRunId: $parent,
            parentTurnNo: 2,
            parentToolCallId: $tool,
            parentOrderIndex: 0,
            deadlineAt: new \DateTimeImmutable('+600 seconds'),
            childIntent: new DeferredSubagentBatchChildIntentDTO(batchIndex: 1, childRunId: $c1['childRunId'], artifactId: $c1['artifactId'], agentName: 'o-one', task: 'O1', launchModel: 'deepseek/deepseek-v4-flash', launchReasoning: 'medium'),
        );
        $repo->applyLaunchSuccessState($parent, $tool, $lifecycle, new \DateTimeImmutable());

        $handler = new ObserveDeferredSubagentBatchChildTurnHandler(
            $repo,
            self::getContainer()->get(DeferredSubagentChildRepository::class),
            new DeferredChildRunEventProjector(AttributeSerializerValidatorTestFactory::denormalizer(), new ToolExecutionEndPayloadCodec(AttributeSerializerValidatorTestFactory::serializer())),
            new TestLogger(),
            new TestMessageBus(),
        );

        // First turn: observe committed events, aggregate revision increments
        $batchBefore = $repo->findByLifecycleId($lifecycle);
        $this->assertSame(0, $batchBefore->aggregateProgressRevision);

        $handler(new ObserveDeferredSubagentBatchChildTurnMessage($lifecycle, 1, $c1['childRunId'], RunStatus::Running, 1, [
            new AfterTurnCommitEventSummary(1, RunEventTypeEnum::LlmStepCompleted->value, ['assistant_message' => ['content' => [['type' => 'text', 'text' => 'hello']]]]),
        ]));

        $batchAfter1 = $repo->findByLifecycleId($lifecycle);
        $this->assertSame(1, $batchAfter1->aggregateProgressRevision);

        // Duplicate seq: suppressed, aggregate revision unchanged
        $handler(new ObserveDeferredSubagentBatchChildTurnMessage($lifecycle, 1, $c1['childRunId'], RunStatus::Running, 1, [
            new AfterTurnCommitEventSummary(1, RunEventTypeEnum::LlmStepCompleted->value, ['assistant_message' => ['content' => [['type' => 'text', 'text' => 'dup']]]]),
        ]));

        $batchAfter2 = $repo->findByLifecycleId($lifecycle);
        $this->assertSame(1, $batchAfter2->aggregateProgressRevision);

        // Gap (seq jump): logged, aggregate revision unchanged
        $handler(new ObserveDeferredSubagentBatchChildTurnMessage($lifecycle, 1, $c1['childRunId'], RunStatus::Running, 3, [
            new AfterTurnCommitEventSummary(3, RunEventTypeEnum::LlmStepCompleted->value, ['assistant_message' => ['content' => [['type' => 'text', 'text' => 'skip']]]]),
        ]));

        $batchAfter3 = $repo->findByLifecycleId($lifecycle);
        $this->assertSame(1, $batchAfter3->aggregateProgressRevision);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    #[TestWith([false, true])]
    public function testInterruptionRespectsCommittedChildBeforeQueuedObservation(bool $resume, bool $timeout = false): void
    {
        $c = self::getContainer();
        $repo = $c->get(DeferredSubagentBatchRepository::class);
        $factory = new DeferredSubagentBatchIdentityFactory();
        $parent = $c->get(HatfieldSessionStore::class)->createSession('queued child observation');
        $lifecycle = $factory->batchLifecycleId($parent, 'launch');
        $identity = $factory->childIdentity($parent, 'launch', 1);
        $run = $identity['childRunId'];
        $intent = new DeferredSubagentBatchChildIntentDTO(1, $run, $identity['artifactId'], 'scout', 'inspect', 'llama_cpp_test/test', 'medium');
        $repo->reserveBatch($lifecycle, $parent, 1, 'launch', 0, new \DateTimeImmutable($timeout ? '-1 minute' : '+600 seconds'), $intent);
        $c->get(AgentArtifactRegistry::class)->create($parent, $identity['artifactId'], $run, 'scout');
        $repo->applyLaunchSuccessState($parent, 'launch', $lifecycle, new \DateTimeImmutable());
        $previous = new RunState($run, RunStatus::Running, turnNo: 1, parentRunId: $parent);
        $c->get(ActiveRunContextInterface::class)->loadRecovered($previous);
        $transport = $c->get('messenger.transport.run_control');
        $transport->reset();
        $c->get(RunCommit::class)->commit($previous, $previous->with(['status' => RunStatus::Completed]), [
            RunEvent::forAppend($run, 1, 'llm_step_completed', ['assistant_message' => ['role' => 'assistant', 'content' => [['type' => 'text', 'text' => 'successful handoff']]]]),
            RunEvent::forAppend($run, 1, 'agent_end', ['reason' => 'completed']),
        ]);
        $observation = $transport->getSent()[0]->getMessage();
        $this->assertInstanceOf(ObserveDeferredSubagentBatchChildTurnMessage::class, $observation);
        $observe = $c->get(ObserveDeferredSubagentBatchChildTurnHandler::class);
        if ($resume) {
            $observe($observation);
            $repo->markTerminalCompletionEnqueued($lifecycle, new \DateTimeImmutable(), $repo->findByLifecycleId($lifecycle)->projectionVersion);
            $lifecycle = $factory->batchLifecycleId($parent, 'resume');
            $repo->reserveBatch($lifecycle, $parent, 2, 'resume', 0, new \DateTimeImmutable('+600 seconds'), $intent);
            $repo->applyLaunchSuccessState($parent, 'resume', $lifecycle, new \DateTimeImmutable());
        }
        if ($timeout) {
            $this->registerCorrelation(new DeferredToolCompletionCorrelation($lifecycle, $parent, 1, 'step', 1, 'key', 'launch', 'subagent', [], 0));
            $appended = [];
            $bus = new TestMessageBus();
            $service = new DeferredSubagentBatchInterruptionService($repo, $this->buildLifecycleDelivery($bus, $this->createSpyProgressAppender($appended)), $this->createStub(AgentRunnerInterface::class), $c->get(DeferredToolCompletionRepositoryInterface::class), $c->get(ChildRunBatchLifecyclePolicyDTO::class), $bus, new TestLogger(), $c->get(DeferredSubagentBatchRecoveryService::class));
            $service->interrupt($lifecycle, DeferredSubagentInterruptionKindEnum::Timeout);
            $this->assertCount(1, $bus->messages);
            $this->assertInstanceOf(CompleteDeferredToolCall::class, $bus->messages[0]);
            $this->assertFalse($bus->messages[0]->isError);
            $this->assertStringContainsString('successful handoff', json_encode($bus->messages[0], \JSON_THROW_ON_ERROR));

            return;
        }
        $c->get(RunOperationalProjectionRepository::class)->deleteForOwnerSession($parent);
        // Cancellation was ahead of the observation in the owner FIFO.
        $hook = new DeferredSubagentBatchParentCancelHookSubscriber($repo);
        $actions = $hook->prepareAfterTurnCommit(new AfterTurnCommitHookContext($parent, 2, 'cancelling', [], 0, new RunState($parent, RunStatus::Cancelling, turnNo: 2)), 0);
        PreparedEventStoreSeeder::commitBeforePublication($c, $parent, 0, [RunEvent::forAppend($parent, 2, 'agent_end', ['reason' => 'cancelled'])], $actions);
        $c->get(PendingTransitionRecovery::class)->recover($parent);
        if ($resume) {
            $this->assertSame(DeferredSubagentInterruptionKindEnum::ParentCancelled, $repo->findByLifecycleId($lifecycle)->interruptionKind);

            return;
        }
        $this->assertNull($repo->findByLifecycleId($lifecycle)->interruptionKind);
        $c->get(DeferredSubagentBatchInterruptionService::class)->interrupt($lifecycle, DeferredSubagentInterruptionKindEnum::ParentCancelled);
        $this->assertNull($repo->findByLifecycleId($lifecycle)->interruptionKind);
        $child = $repo->findByLifecycleId($lifecycle)->children[0];
        $this->assertSame(RunStatus::Completed, $child->childLifecycleProjection->childStatus);
        $this->assertSame('successful handoff', $child->childLifecycleProjection->assistantResultText);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testRegistrationListenerAndParentCancelHookEnqueueCorrectMessages(bool $backgrounded): void
    {
        $repo = self::getContainer()->get(DeferredSubagentBatchRepository::class);
        $factory = new DeferredSubagentBatchIdentityFactory();
        $parent = self::getContainer()->get(HatfieldSessionStore::class)->createSession('parent batch hooks');
        $tool = 'tool-batch-hooks';
        $lifecycle = $factory->batchLifecycleId($parent, $tool);
        $c1 = $factory->childIdentity($parent, $tool, 1);
        $repo->reserveBatch(
            lifecycleId: $lifecycle,
            parentRunId: $parent,
            parentTurnNo: 1,
            parentToolCallId: $tool,
            parentOrderIndex: 0,
            deadlineAt: new \DateTimeImmutable('+600 seconds'),
            childIntent: new DeferredSubagentBatchChildIntentDTO(batchIndex: 1, childRunId: $c1['childRunId'], artifactId: $c1['artifactId'], agentName: 'h-one', task: 'H1', launchModel: 'deepseek/deepseek-v4-flash', launchReasoning: 'medium'),
        );
        $repo->applyLaunchSuccessState($parent, $tool, $lifecycle, new \DateTimeImmutable());

        // Registration listener dispatches delivery + schedules timeout
        $regBus = new TestMessageBus();
        $listener = new DeferredToolCompletionRegisteredBatchListener($repo, $regBus);
        $listener->__invoke(new DeferredToolCompletionRegisteredEvent(new DeferredToolCompletionCorrelation(
            deferredId: $lifecycle,
            runId: $parent,
            turnNo: 1,
            stepId: 'turn-1-tools-1',
            attempt: 1,
            idempotencyKey: 'idem-hooks',
            toolCallId: $tool,
            toolName: 'subagent',
            arguments: ['backgrounded' => $backgrounded],
            orderIndex: 0,
        )));
        $this->assertCount($backgrounded ? 3 : 2, $regBus->messages);
        $this->assertInstanceOf(DeliverDeferredSubagentBatchLifecycleMessage::class, $regBus->messages[0]);
        if ($backgrounded) {
            $request = $regBus->messages[1];
            $this->assertInstanceOf(BackgroundChildInvocationDTO::class, $request);
            $this->assertSame($lifecycle, $request->lifecycleId);
            $this->assertSame($tool, $request->toolCallId);
        }
        $interruptMsg = $regBus->messages[$backgrounded ? 2 : 1];
        $this->assertInstanceOf(InterruptDeferredSubagentBatchMessage::class, $interruptMsg);
        $this->assertSame(DeferredSubagentInterruptionKindEnum::Timeout, $interruptMsg->kind);

        // Persist interruption intent and verify re-dispatch on registration re-fire
        $hook = new DeferredSubagentBatchParentCancelHookSubscriber($repo);
        $actions = $hook->prepareAfterTurnCommit(new AfterTurnCommitHookContext($parent, 1, 'cancelling', [], 0, new RunState($parent, RunStatus::Cancelling, turnNo: 1)), 0);
        PreparedEventStoreSeeder::commitBeforePublication(self::getContainer(), $parent, 0, [RunEvent::forAppend($parent, 1, 'agent_end', ['reason' => 'cancelled'])], $actions);
        $this->assertSame(DeferredSubagentInterruptionKindEnum::ParentCancelled, $repo->findByLifecycleId($lifecycle)->interruptionKind);
        self::getContainer()->get(PendingTransitionRecovery::class)->recover($parent);

        $regBus2 = new TestMessageBus();
        $listener2 = new DeferredToolCompletionRegisteredBatchListener($repo, $regBus2);
        $listener2->__invoke(new DeferredToolCompletionRegisteredEvent(new DeferredToolCompletionCorrelation(
            deferredId: $lifecycle,
            runId: $parent,
            turnNo: 1,
            stepId: 'turn-1-tools-1',
            attempt: 1,
            idempotencyKey: 'idem-hooks',
            toolCallId: $tool,
            toolName: 'subagent',
            arguments: [],
            orderIndex: 0,
        )));
        $this->assertCount(2, $regBus2->messages);
        $this->assertInstanceOf(DeliverDeferredSubagentBatchLifecycleMessage::class, $regBus2->messages[0]);
        $interruptMsg2 = $regBus2->messages[1];
        $this->assertInstanceOf(InterruptDeferredSubagentBatchMessage::class, $interruptMsg2);
        $this->assertSame(DeferredSubagentInterruptionKindEnum::ParentCancelled, $interruptMsg2->kind);

        // Parent cancel hook dispatches ParentCancelled messages only for Cancelling/Cancelled parent
        $hookBus = new TestMessageBus();
        $hook = new DeferredSubagentBatchParentCancelHookSubscriber($repo);
        $actions = $hook->prepareAfterTurnCommit(new AfterTurnCommitHookContext(
            runId: $parent,
            turnNo: 1,
            status: 'cancelling',
            events: [],
            effectsCount: 0,
            runState: new RunState($parent, RunStatus::Cancelling, turnNo: 1),
        ), 0);
        $this->assertCount(2, $actions);
        $this->assertSame($actions[1], $actions[0]->message->message);
        $this->assertInstanceOf(InterruptDeferredSubagentBatchMessage::class, $actions[1]);
        $this->assertSame(DeferredSubagentInterruptionKindEnum::ParentCancelled, $actions[1]->kind);

        // Non-cancelling status does not dispatch
        $hookBus2 = new TestMessageBus();
        $hook2 = new DeferredSubagentBatchParentCancelHookSubscriber($repo);
        $actions2 = $hook2->prepareAfterTurnCommit(new AfterTurnCommitHookContext(
            runId: $parent,
            turnNo: 1,
            status: 'running',
            events: [],
            effectsCount: 0,
            runState: new RunState($parent, RunStatus::Running, turnNo: 1),
        ), 0);
        $this->assertCount(0, $actions2);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    #[DataProvider('singleNaturalTerminalScenarioProvider')]
    public function testSingleBatchNaturalTerminalDeliveryPreservesFlatProgressAndPresentation(string $scenario): void
    {
        $repo = self::getContainer()->get(DeferredSubagentBatchRepository::class);
        $factory = new DeferredSubagentBatchIdentityFactory();
        $parent = self::getContainer()->get(HatfieldSessionStore::class)->createSession('batch natural '.$scenario);
        $tool = 'tool-batch-single-nat-'.$scenario;
        $lifecycle = $factory->batchLifecycleId($parent, $tool);
        $inputStore = self::getContainer()->get(ToolLaunchInputStoreInterface::class);
        $inputStore->publish($parent, 2, 'turn-2-tools-1', $tool, 'deepseek/deepseek-v4-flash', 'frozen launch');
        $paths = self::getContainer()->get(ToolBatchRunStoragePathsInterface::class);
        $inputPath = \dirname($paths->resolveToolBatchesDirectory($parent)).'/tool-launch-inputs/'.hash('sha256', $tool).'.jsonl';
        $this->assertFileExists($inputPath);
        $c1 = $factory->childIdentity($parent, $tool, 1);
        $repo->reserveBatch(
            lifecycleId: $lifecycle,
            parentRunId: $parent,
            parentTurnNo: 2,
            parentToolCallId: $tool,
            parentOrderIndex: 0,
            deadlineAt: new \DateTimeImmutable('+600 seconds'),
            childIntent: new DeferredSubagentBatchChildIntentDTO(batchIndex: 1, childRunId: $c1['childRunId'], artifactId: $c1['artifactId'], agentName: 's-nat', task: 'Do work', launchModel: 'deepseek/deepseek-v4-flash', launchReasoning: 'medium'),
        );
        $repo->applyLaunchSuccessState($parent, $tool, $lifecycle, new \DateTimeImmutable());
        $this->ensureArtifactReserved($parent, $c1['childRunId'], $c1['artifactId'], 's-nat', 'Do work');

        $active = self::getContainer()->get(ActiveRunContextInterface::class);
        $previous = new RunState(
            runId: $c1['childRunId'],
            status: RunStatus::Running,
            turnNo: 2,
            lastSeq: 0,
            model: 'deepseek/deepseek-v4-flash',
            parentRunId: $parent,
        );
        $active->loadRecovered($previous);

        $observeBus = new TestMessageBus();
        $handler = new ObserveDeferredSubagentBatchChildTurnHandler(
            $repo,
            self::getContainer()->get(DeferredSubagentChildRepository::class),
            new DeferredChildRunEventProjector(AttributeSerializerValidatorTestFactory::denormalizer(), new ToolExecutionEndPayloadCodec(AttributeSerializerValidatorTestFactory::serializer())),
            new TestLogger(),
            $observeBus,
        );

        $terminalStatus = match ($scenario) {
            'completed' => RunStatus::Completed,
            'failed' => RunStatus::Failed,
            default => RunStatus::Cancelled,
        };
        if ('completed' === $scenario) {
            $handler(new ObserveDeferredSubagentBatchChildTurnMessage($lifecycle, 1, $c1['childRunId'], RunStatus::Completed, 2, [
                new AfterTurnCommitEventSummary(1, RunEventTypeEnum::LlmStepCompleted->value, [
                    'assistant_message' => ['role' => 'assistant', 'content' => [['type' => 'text', 'text' => 'all done']]],
                    'usage' => ['input_tokens' => 10, 'output_tokens' => 5],
                ]),
                new AfterTurnCommitEventSummary(2, RunEventTypeEnum::AgentEnd->value, ['reason' => 'completed']),
            ]));
        } elseif ('failed' === $scenario) {
            $handler(new ObserveDeferredSubagentBatchChildTurnMessage($lifecycle, 1, $c1['childRunId'], RunStatus::Failed, 2, [
                new AfterTurnCommitEventSummary(1, RunEventTypeEnum::LlmStepCompleted->value, [
                    'assistant_message' => ['role' => 'assistant', 'content' => [['type' => 'text', 'text' => 'oops']]],
                ]),
                new AfterTurnCommitEventSummary(2, RunEventTypeEnum::LlmStepFailed->value, ['error' => ['user_message' => 'boom-msg']]),
            ]));
        } else {
            $handler(new ObserveDeferredSubagentBatchChildTurnMessage($lifecycle, 1, $c1['childRunId'], RunStatus::Cancelled, 2, [
                new AfterTurnCommitEventSummary(1, RunEventTypeEnum::LlmStepCompleted->value, ['assistant_message' => ['content' => [['type' => 'text', 'text' => 'stop']]]]),
                new AfterTurnCommitEventSummary(2, RunEventTypeEnum::AgentEnd->value, ['reason' => 'cancelled']),
            ]));
        }

        // Production owner terminal commits release finished children after verified
        // finalization. Drive that path, then prove later delivery from durable products.
        $childStore = new InMemoryEventStore();
        $commit = new RunCommit(
            activeRunContext: $active,
            eventStore: $childStore,
            logger: new TestLogger(),
            finalizer: TestTransitionFinalizerFactory::create(
                $childStore,
                new StepDispatcher(new TestMessageBus(), new TestMessageBus(), new TestLogger(), events: new EventDispatcher()),
            ),
            hookDispatcher: new HookDispatcher([]),
            tracer: new RunTracer(new NullLogger()),
            actionValidator: new CoordinationActionValidator(),
        );
        $commit->commit(
            $previous,
            $previous->with(['status' => $terminalStatus]),
            [new RunEvent($c1['childRunId'], 0, 2, RunEventTypeEnum::AgentEnd->value, ['reason' => $terminalStatus->value])],
        );

        try {
            $active->requireLoaded($c1['childRunId']);
            $this->fail('Finished child must leave the owner registry before parent delivery.');
        } catch (RunContextNotLoadedException) {
        }

        $appended = [];
        $spy = $this->createSpyProgressAppender($appended);
        $commandBus = new TestMessageBus();
        $delivery = $this->buildLifecycleDelivery($commandBus, $spy, docCap: 'failed' === $scenario ? 160 : null);
        $batch = $repo->findByLifecycleId($lifecycle);
        $progress = new DeferredSubagentBatchProgressDeliveryService(
            $repo,
            $this->createSnapshotFactory(),
            $spy,
            new TestLogger(),
        );
        $progress->deliverIfNeeded($batch);

        $this->assertCount(1, $appended);
        $payload = $appended[0];
        $this->assertArrayNotHasKey('mode', $payload);
        $this->assertSame($c1['artifactId'], $payload['artifact_id']);
        $this->assertSame($c1['childRunId'], $payload['agent_run_id']);
        $this->assertSame('Do work', $payload['task_summary']);
        $this->assertArrayNotHasKey('children', $payload);
        $this->assertArrayNotHasKey('total_count', $payload);
        if ('completed' === $scenario) {
            $this->assertSame('completed', $payload['status']);
            $this->assertArrayHasKey('input_tokens', $payload);
        } elseif ('failed' === $scenario) {
            $this->assertSame('failed', $payload['status']);
        } else {
            $this->assertSame('cancelled', $payload['status']);
        }

        if ('completed' === $scenario) {
            $commandBus->messages = [];
            $delivery->deliver($lifecycle);
            $this->assertFileExists($inputPath);
            $this->assertCount(0, $commandBus->messages, 'No completion before deferred registration');
            $registry = self::getContainer()->get(AgentArtifactRegistry::class);
            $this->assertCount(1, $registry->listHandoffHistory($parent, $c1['artifactId']));
            $this->assertStringContainsString('Status: completed', $registry->readHandoff($parent, $c1['artifactId']));
            $delivery->deliver($lifecycle);
            $this->assertCount(1, $registry->listHandoffHistory($parent, $c1['artifactId']));
            $this->assertSame([], $commandBus->messages);
        }

        $deferred = self::getContainer()->get(DeferredToolCompletionRepositoryInterface::class);
        $this->registerCorrelation(new DeferredToolCompletionCorrelation(
            deferredId: $lifecycle,
            runId: $parent,
            turnNo: 2,
            stepId: 'turn-2-tools-1',
            attempt: 1,
            idempotencyKey: 'idem-single-nat-'.$scenario,
            toolCallId: $tool,
            toolName: 'subagent',
            arguments: [],
            orderIndex: 0,
        ));

        $commandBus->messages = [];
        $delivery->deliver($lifecycle);
        $this->assertFileDoesNotExist($inputPath);

        $this->assertCount(1, $commandBus->messages);
        $complete = $commandBus->messages[0];
        $this->assertInstanceOf(CompleteDeferredToolCall::class, $complete);
        $this->assertFalse($complete->isError);
        $this->assertNull($complete->error);
        if ('failed' === $scenario) {
            $this->assertNull($complete->details);
        }
        $map = $complete->structuredContent;
        // The model reads the presentation; the map stays script data.
        $this->assertCount(1, $complete->content);
        $agentId = self::getContainer()->get(AgentArtifactRegistry::class)->agentIdOf($parent, $c1['artifactId']);
        $this->assertNotNull($agentId);
        $this->assertMatchesRegularExpression('/^Subagent s-nat (was )?'.$scenario.'\b.*\nagent_id: '.$agentId.'\n/', $complete->content[0]['text']);
        $this->assertSame($agentId, $map['agent_id']);
        $this->assertArrayNotHasKey('artifact_id', $map);
        $this->assertArrayNotHasKey('agent_run_id', $map);
        $this->assertStringNotContainsString($c1['artifactId'], $complete->content[0]['text']);
        $this->assertStringNotContainsString($c1['childRunId'], $complete->content[0]['text']);

        $registry = self::getContainer()->get(AgentArtifactRegistry::class);
        $art = $registry->get($parent, $c1['artifactId']);
        $this->assertNotNull($art);
        if ('completed' === $scenario) {
            $this->assertSame(AgentArtifactStatusEnum::Completed, $art->status);
            $this->assertSame('completed', $map['status']);
            $this->assertFalse($map['handoff_omitted']);
            $this->assertStringContainsString('all done', $map['handoff']);
            $this->assertStringContainsString('all done', $complete->content[0]['text']);
            $this->assertSame($map['handoff'], $complete->details['handoff_markdown']);
            $this->assertSame("Subagent s-nat completed.\nagent_id: ".$agentId, $complete->details['handoff_summary']);
        } elseif ('failed' === $scenario) {
            $this->assertSame(AgentArtifactStatusEnum::Failed, $art->status);
            $this->assertSame('failed', $map['status']);
            $this->assertOmittedCanonicalResult($complete, 'boom-msg');
            $this->assertStringContainsString('boom-msg', $registry->readHandoff($parent, $c1['artifactId']));
        } else {
            $this->assertSame(AgentArtifactStatusEnum::Cancelled, $art->status);
            $this->assertSame('cancelled', $map['status']);
            $this->assertSame(['handoff_markdown' => $map['handoff']], $complete->details);
        }

        $this->assertCount(1, $registry->listHandoffHistory($parent, $c1['artifactId']));
        $commandBus->messages = [];
        $delivery->deliver($lifecycle);
        $this->assertFileDoesNotExist($inputPath);
        $this->assertCount(0, $commandBus->messages);
        $this->assertCount(1, $registry->listHandoffHistory($parent, $c1['artifactId']));
        if ('failed' === $scenario) {
            $registry->update($parent, $c1['artifactId'], handoffContent: 'Newer handoff after resume');
            $this->assertSame('Newer handoff after resume', $registry->readHandoff($parent, $c1['artifactId']));
            $retrieved = self::getContainer()->get(AgentArtifactRetrievalService::class)->retrieve($parent, new AgentRetrieveArgumentsDTO(
                agent_id: $map['agent_id'], mode: $map['mode'], handoff_id: $map['handoff_id'],
            ));
            $this->assertSame($map['handoff_id'], $retrieved['handoff_id']);
            $this->assertStringContainsString('boom-msg', $retrieved['handoff']);
        }
    }

    #[DataProvider('singleInterruptionScenarioProvider')]
    public function testSingleBatchInterruptionUsesPolicyReasonsForcedProgressAndPresentation(
        string $kind,
        string $tag,
        string $variant,
        bool $expectCancel,
    ): void {
        $repo = self::getContainer()->get(DeferredSubagentBatchRepository::class);
        $factory = new DeferredSubagentBatchIdentityFactory();
        $parent = self::getContainer()->get(HatfieldSessionStore::class)->createSession('batch interruption '.$tag);
        $tool = 'tool-batch-single-int-'.$tag;
        $lifecycle = $factory->batchLifecycleId($parent, $tool);
        $c1 = $factory->childIdentity($parent, $tool, 1);
        $deadline = new \DateTimeImmutable('+5 seconds');
        $startedAt = new \DateTimeImmutable('-3 seconds');
        $timeoutSecs = max(1, $deadline->getTimestamp() - $startedAt->getTimestamp());

        $repo->reserveBatch(
            lifecycleId: $lifecycle,
            parentRunId: $parent,
            parentTurnNo: 2,
            parentToolCallId: $tool,
            parentOrderIndex: 0,
            deadlineAt: $deadline,
            childIntent: new DeferredSubagentBatchChildIntentDTO(batchIndex: 1, childRunId: $c1['childRunId'], artifactId: $c1['artifactId'], agentName: 's-int', task: 'Interrupt me', launchModel: 'deepseek/deepseek-v4-flash', launchReasoning: 'medium'),
        );
        $repo->applyLaunchSuccessState($parent, $tool, $lifecycle, $startedAt, [1]);
        $this->ensureArtifactReserved($parent, $c1['childRunId'], $c1['artifactId'], 's-int', 'Interrupt me');

        $observationBus = new TestMessageBus();
        $handler = new ObserveDeferredSubagentBatchChildTurnHandler(
            $repo,
            self::getContainer()->get(DeferredSubagentChildRepository::class),
            new DeferredChildRunEventProjector(AttributeSerializerValidatorTestFactory::denormalizer(), new ToolExecutionEndPayloadCodec(AttributeSerializerValidatorTestFactory::serializer())),
            new TestLogger(),
            $observationBus,
        );

        if ('no_projection' !== $variant) {
            if ('natural_terminal' !== $variant) {
                $payload = [
                    'assistant_message' => ['content' => [['type' => 'text', 'text' => 'working']]],
                    'usage' => ['input_tokens' => 7, 'output_tokens' => 3],
                ];
                $event = PreparedEventStoreSeeder::append(self::getContainer()->get(EventStoreInterface::class), RunEvent::forAppend($c1['childRunId'], 1, RunEventTypeEnum::LlmStepCompleted->value, $payload));
                $alreadyObserved = new ObserveDeferredSubagentBatchChildTurnMessage($lifecycle, 1, $c1['childRunId'], RunStatus::Running, 1, [
                    new AfterTurnCommitEventSummary($event->seq, $event->type, $event->payload),
                ]);
                $handler($alreadyObserved);
            }
        }

        $appended = [];
        $spy = $this->createSpyProgressAppender($appended);
        $commandBus = new TestMessageBus();
        $lifecycleDelivery = $this->buildLifecycleDelivery($commandBus, $spy, docCap: 'timeout' === $kind ? 160 : null);
        $batch = $repo->findByLifecycleId($lifecycle);
        $progressDelivery = new DeferredSubagentBatchProgressDeliveryService($repo, $this->createSnapshotFactory(), $spy, new TestLogger());
        if ('no_projection' !== $variant) {
            $progressDelivery->deliverIfNeeded($batch);
        }

        $cancelCalls = [];
        $agentRunner = new class($cancelCalls) implements AgentRunnerInterface {
            public function __construct(private array &$calls)
            {
            }

            public function start(StartRunInput $input): string
            {
                throw new \RuntimeException('not used');
            }

            public function shell(string $runId, string $rawInput): void
            {
                throw new \RuntimeException('not used');
            }

            public function steer(string $runId, AgentMessage $message): void
            {
                throw new \RuntimeException('not used');
            }

            public function followUp(string $runId, AgentMessage $message): void
            {
                throw new \RuntimeException('not used');
            }

            public function appendMessage(string $runId, AgentMessage $message): void
            {
                throw new \RuntimeException('not used');
            }

            public function cancel(string $runId, ?string $reason = null): void
            {
                $this->calls[] = ['runId' => $runId, 'reason' => $reason];
            }

            public function answerHuman(string $runId, string $questionId, mixed $answer): void
            {
                throw new \RuntimeException('not used');
            }

            public function compact(string $runId, ?string $customInstructions = null): void
            {
                throw new \RuntimeException('not used');
            }
        };
        $mockClock = new MockClock((new \DateTimeImmutable())->modify('+10 seconds'));
        $intentKind = DeferredSubagentInterruptionKindEnum::from($kind);
        $interruptionService = new DeferredSubagentBatchInterruptionService(
            $repo,
            $lifecycleDelivery,
            $agentRunner,
            self::getContainer()->get(DeferredToolCompletionRepositoryInterface::class),
            self::getContainer()->get(ChildRunBatchLifecyclePolicyDTO::class),
            $commandBus,
            new TestLogger(),
            self::getContainer()->get(DeferredSubagentBatchRecoveryService::class),
            $mockClock,
        );

        $interruptionService->interrupt($lifecycle, $intentKind);
        if ('natural_terminal' === $variant) {
            $handler(new ObserveDeferredSubagentBatchChildTurnMessage($lifecycle, 1, $c1['childRunId'], RunStatus::Completed, 2, [
                new AfterTurnCommitEventSummary(1, RunEventTypeEnum::LlmStepCompleted->value, [
                    'assistant_message' => ['role' => 'assistant', 'content' => [['type' => 'text', 'text' => 'natural done']]],
                    'usage' => ['input_tokens' => 4, 'output_tokens' => 2],
                ]),
                new AfterTurnCommitEventSummary(2, RunEventTypeEnum::AgentEnd->value, ['reason' => 'completed']),
            ]));
        }
        $batch = $repo->findByLifecycleId($lifecycle);
        $this->assertSame($intentKind, $batch->interruptionKind, 'First-wins kind persisted before registration');

        $oppositeKind = DeferredSubagentInterruptionKindEnum::Timeout === $intentKind
            ? DeferredSubagentInterruptionKindEnum::ParentCancelled
            : DeferredSubagentInterruptionKindEnum::Timeout;
        $interruptionService->interrupt($lifecycle, $oppositeKind);
        $batch = $repo->findByLifecycleId($lifecycle);
        $this->assertSame($intentKind, $batch->interruptionKind, 'Opposite kind before registration does not override first-wins');
        if ('natural_terminal' === $variant) {
            // Observation after the first interrupt marks the child terminal, so
            // the opposite-kind interrupt must not cancel again.
            $this->assertCount(1, $cancelCalls, 'Terminal child must not be recancelled');
        } else {
            $this->assertCount(2, $cancelCalls, 'Opposite kind before registration recancels the still-active child');
            $this->assertSame($c1['childRunId'], $cancelCalls[1]['runId']);
        }
        $this->assertSame($c1['childRunId'], $cancelCalls[0]['runId']);
        $this->assertCount(0, $commandBus->messages, 'No completion before registration');

        $deferred = self::getContainer()->get(DeferredToolCompletionRepositoryInterface::class);
        $this->registerCorrelation(new DeferredToolCompletionCorrelation(
            deferredId: $lifecycle,
            runId: $parent,
            turnNo: 2,
            stepId: 'turn-2-tools-1',
            attempt: 1,
            idempotencyKey: 'idem-single-int-'.$tag,
            toolCallId: $tool,
            toolName: 'subagent',
            arguments: [],
            orderIndex: 0,
        ));

        $interruptionService->interrupt($lifecycle, $oppositeKind);

        if ($expectCancel) {
            $this->assertCount(3, $cancelCalls, 'Active child cancelled again after registration');
            $this->assertSame($c1['childRunId'], $cancelCalls[0]['runId']);
            $this->assertSame($c1['childRunId'], $cancelCalls[1]['runId']);
            $this->assertSame($c1['childRunId'], $cancelCalls[2]['runId']);
            if ('timeout' === $kind) {
                $this->assertSame('Subagent timed out.', $cancelCalls[0]['reason']);
                $this->assertSame('Subagent timed out.', $cancelCalls[1]['reason']);
                $this->assertSame('Subagent timed out.', $cancelCalls[2]['reason']);
            } else {
                $this->assertSame('Parent run cancelled subagent tool.', $cancelCalls[0]['reason']);
                $this->assertSame('Parent run cancelled subagent tool.', $cancelCalls[1]['reason']);
                $this->assertSame('Parent run cancelled subagent tool.', $cancelCalls[2]['reason']);
            }
        } else {
            // natural_terminal: first interrupt cancels the still-running child
            // before observation marks it completed; later interrupts are no-ops.
            $this->assertCount(1, $cancelCalls);
            $this->assertSame($c1['childRunId'], $cancelCalls[0]['runId']);
        }

        $this->assertCount(1, $commandBus->messages);
        $complete = $commandBus->messages[0];
        $this->assertInstanceOf(CompleteDeferredToolCall::class, $complete);
        $map = $complete->structuredContent;
        $this->assertSame(self::getContainer()->get(AgentArtifactRegistry::class)->agentIdOf($parent, $c1['artifactId']), $map['agent_id']);
        $this->assertCount(1, $complete->content);
        $this->assertStringContainsString("\nagent_id: {$map['agent_id']}", $complete->content[0]['text']);

        $registry = self::getContainer()->get(AgentArtifactRegistry::class);
        $art = $registry->get($parent, $c1['artifactId']);
        $batchDone = $repo->findByLifecycleId($lifecycle);

        if ('timeout' === $kind) {
            $this->assertFalse($complete->isError);
            $this->assertNull($complete->error);
            $this->assertNull($complete->details);
            $this->assertOmittedCanonicalResult($complete, 'Child run timed out.');
            $this->assertStringContainsString('timed out', strtolower($registry->readHandoff($parent, $c1['artifactId'])));
            $this->assertSame(AgentArtifactStatusEnum::Failed, $art->status);
            $this->assertSame('Child run timed out.', $art->failureReason);
            $this->assertSame('Timed out after '.$timeoutSecs.'s.', $art->summary ?? '');
            if ('running_projection' === $variant) {
                $this->assertCount(2, $appended);
                $forced = $appended[1];
                $this->assertArrayNotHasKey('mode', $forced);
                $this->assertSame('failed', $forced['status']);
                $this->assertArrayHasKey('input_tokens', $forced);
                $this->assertNotNull($batchDone->interruptionProgressEnqueuedAt);
            } elseif ('natural_terminal' === $variant) {
                $this->assertCount(1, $appended);
                $this->assertNotNull($batchDone->interruptionProgressEnqueuedAt);
            } else {
                // no_projection still emits identity-only forced progress from launch model/reasoning.
                $this->assertCount(1, $appended);
                $this->assertSame('failed', $appended[0]['status']);
                $this->assertNotNull($batchDone->interruptionProgressEnqueuedAt);
            }
        } else {
            $this->assertTrue($complete->isError);
            $this->assertTrue($complete->details['cancelled'] ?? false);
            $this->assertTrue($complete->error['cancelled'] ?? false);
            $this->assertSame('Cancelled by parent run.', $map['message']);
            $this->assertSame(AgentArtifactStatusEnum::Cancelled, $art->status);
            $this->assertSame('Cancelled by parent run.', $art->summary);
            if ('running_projection' === $variant) {
                $this->assertCount(2, $appended);
                $forced = $appended[1];
                $this->assertArrayNotHasKey('mode', $forced);
                $this->assertSame('cancelled', $forced['status']);
                $this->assertArrayHasKey('input_tokens', $forced);
                $this->assertNotNull($batchDone->interruptionProgressEnqueuedAt);
            } else {
                if ('natural_terminal' === $variant) {
                    $this->assertCount(1, $appended);
                    $this->assertNotNull($batchDone->interruptionProgressEnqueuedAt);
                } else {
                    // no_projection still emits identity-only forced progress from launch model/reasoning.
                    $this->assertCount(1, $appended);
                    $this->assertSame('cancelled', $appended[0]['status']);
                    $this->assertNotNull($batchDone->interruptionProgressEnqueuedAt);
                }
            }
        }

        if ('natural_terminal' === $variant) {
            if ('timeout' === $kind) {
                $this->assertSame(AgentArtifactStatusEnum::Failed, $art->status, 'Interruption owns artifact even after natural terminal projection');
            } else {
                $this->assertSame(AgentArtifactStatusEnum::Cancelled, $art->status, 'Interruption owns artifact even after natural terminal projection');
            }
        }

        $cursorBeforeLate = $batchDone->children[0]->childEventCursor;
        $revisionBeforeLate = $batchDone->aggregateProgressRevision;
        $handler(new ObserveDeferredSubagentBatchChildTurnMessage($lifecycle, 2, $c1['childRunId'], RunStatus::Running, 2, [
            new AfterTurnCommitEventSummary(2, RunEventTypeEnum::LlmStepCompleted->value, ['assistant_message' => ['content' => [['type' => 'text', 'text' => 'late']]]]),
        ]));
        $batchLate = $repo->findByLifecycleId($lifecycle);
        $this->assertSame($cursorBeforeLate, $batchLate->children[0]->childEventCursor);
        $this->assertSame($revisionBeforeLate, $batchLate->aggregateProgressRevision);

        if ('parent_cancelled' === $kind && 'running_projection' === $variant) {
            $container = self::getContainer();
            $container->get(ExtensionSessionEventPublisher::class)->select($parent, false);
            $snapshot = $container->get(ExtensionSessionContext::class);
            $this->assertSame(1, $snapshot->getBackgroundSnapshot()->activeSubagents);
            $this->assertNotNull($batchDone->terminalCompletionEnqueuedAt);
            $this->assertNull($batchDone->children[0]->terminalCompletedAt);
            $observationBus->messages = [];
            $handler($alreadyObserved);
            $afterDuplicate = $repo->findByLifecycleId($lifecycle);
            $this->assertSame([], $observationBus->messages);
            $this->assertSame($cursorBeforeLate, $afterDuplicate->children[0]->childEventCursor);
            $this->assertSame($revisionBeforeLate, $afterDuplicate->aggregateProgressRevision);
            $this->assertEquals($batchDone->terminalCompletionEnqueuedAt, $afterDuplicate->terminalCompletionEnqueuedAt);
            $store = $container->get(EventStoreInterface::class);
            $end = PreparedEventStoreSeeder::append($store, RunEvent::forAppend($c1['childRunId'], 1, 'agent_end', ['reason' => 'cancelled']));
            $message = new ObserveDeferredSubagentBatchChildTurnMessage($lifecycle, 1, $c1['childRunId'], RunStatus::Cancelled, 1, [
                new AfterTurnCommitEventSummary($end->seq, $end->type, $end->payload),
            ], predecessorSequence: $cursorBeforeLate);
            $handler($message);
            $settled = $repo->findByLifecycleId($lifecycle);
            $child = $settled->children[0];
            $this->assertSame('cancelled', $child->terminalStatus);
            $this->assertNotNull($child->terminalCompletedAt);
            $this->assertSame(RunStatus::Cancelled, $child->childLifecycleProjection->childStatus);
            $this->assertSame($end->seq, $child->childEventCursor);
            $this->assertSame(0, $snapshot->getBackgroundSnapshot()->activeSubagents);
            $this->assertEquals($batchDone->terminalCompletionEnqueuedAt, $settled->terminalCompletionEnqueuedAt);
            $this->assertSame($revisionBeforeLate, $settled->aggregateProgressRevision);
            $handler($message);
            $this->assertSame([], $observationBus->messages);
        }

        $commandBus->messages = [];
        $interruptionService->interrupt($lifecycle, $oppositeKind);
        $this->assertCount(0, $commandBus->messages, 'Late observe and repeat interrupt stay idempotent');
    }

    public static function singleNaturalTerminalScenarioProvider(): array
    {
        return [
            'completed' => ['completed'],
            'failed' => ['failed'],
            'cancelled' => ['cancelled'],
        ];
    }

    public static function singleInterruptionScenarioProvider(): array
    {
        return [
            'timeout_running_projection' => ['timeout', 'to-run', 'running_projection', true],
            'parent_cancel_running_projection' => ['parent_cancelled', 'pc-run', 'running_projection', true],
            'timeout_no_projection' => ['timeout', 'to-noproj', 'no_projection', true],
            'parent_cancel_natural_terminal' => ['parent_cancelled', 'pc-nat', 'natural_terminal', false],
        ];
    }

    public function testParentCancelWhileChildStillReservedCancelsChildAndCompletesAfterRegistration(): void
    {
        $repo = self::getContainer()->get(DeferredSubagentBatchRepository::class);
        $factory = new DeferredSubagentBatchIdentityFactory();
        $parent = self::getContainer()->get(HatfieldSessionStore::class)->createSession('batch reserved cancellation');
        $tool = 'tool-batch-reserved-pc';
        $lifecycle = $factory->batchLifecycleId($parent, $tool);
        $c1 = $factory->childIdentity($parent, $tool, 1);

        $repo->reserveBatch(
            lifecycleId: $lifecycle,
            parentRunId: $parent,
            parentTurnNo: 2,
            parentToolCallId: $tool,
            parentOrderIndex: 0,
            deadlineAt: new \DateTimeImmutable('+600 seconds'),
            childIntent: new DeferredSubagentBatchChildIntentDTO(batchIndex: 1, childRunId: $c1['childRunId'], artifactId: $c1['artifactId'], agentName: 'scout', task: 'Late start', launchModel: 'deepseek/deepseek-v4-flash', launchReasoning: 'medium'),
        );
        $this->ensureArtifactReserved($parent, $c1['childRunId'], $c1['artifactId'], 'scout', 'Late start');

        $batch = $repo->findByLifecycleId($lifecycle);
        $this->assertNotNull($batch);
        $this->assertSame(DeferredSubagentChildLaunchStatusEnum::Reserved, $batch->children[0]->launchStatus);

        $cancelCalls = [];
        $agentRunner = new class($cancelCalls) implements AgentRunnerInterface {
            public function __construct(private array &$calls)
            {
            }

            public function start(StartRunInput $input): string
            {
                throw new \RuntimeException('Reserved child must not start after parent cancel.');
            }

            public function shell(string $runId, string $rawInput): void
            {
                throw new \RuntimeException('not used');
            }

            public function steer(string $runId, AgentMessage $message): void
            {
                throw new \RuntimeException('not used');
            }

            public function followUp(string $runId, AgentMessage $message): void
            {
                throw new \RuntimeException('not used');
            }

            public function appendMessage(string $runId, AgentMessage $message): void
            {
                throw new \RuntimeException('not used');
            }

            public function cancel(string $runId, ?string $reason = null): void
            {
                $this->calls[] = ['runId' => $runId, 'reason' => $reason];
            }

            public function answerHuman(string $runId, string $questionId, mixed $answer): void
            {
                throw new \RuntimeException('not used');
            }

            public function compact(string $runId, ?string $customInstructions = null): void
            {
                throw new \RuntimeException('not used');
            }
        };

        $commandBus = new TestMessageBus();
        $interruptionService = new DeferredSubagentBatchInterruptionService(
            $repo,
            $this->buildLifecycleDelivery($commandBus),
            $agentRunner,
            self::getContainer()->get(DeferredToolCompletionRepositoryInterface::class),
            self::getContainer()->get(ChildRunBatchLifecyclePolicyDTO::class),
            $commandBus,
            new TestLogger(),
            self::getContainer()->get(DeferredSubagentBatchRecoveryService::class),
            new MockClock(new \DateTimeImmutable()),
        );

        $interruptionService->interrupt($lifecycle, DeferredSubagentInterruptionKindEnum::ParentCancelled);

        $this->assertCount(1, $cancelCalls, 'Reserved children must receive cancel before they can start later');
        $this->assertSame($c1['childRunId'], $cancelCalls[0]['runId']);
        $this->assertSame('Parent run cancelled subagent tool.', $cancelCalls[0]['reason']);
        $this->assertCount(0, $commandBus->messages, 'Completion still waits for deferred registration');

        $batch = $repo->findByLifecycleId($lifecycle);
        $this->assertSame(DeferredSubagentInterruptionKindEnum::ParentCancelled, $batch->interruptionKind);
        $this->assertSame(DeferredSubagentChildLaunchStatusEnum::Reserved, $batch->children[0]->launchStatus);

        $deferred = self::getContainer()->get(DeferredToolCompletionRepositoryInterface::class);
        $this->registerCorrelation(new DeferredToolCompletionCorrelation(
            deferredId: $lifecycle,
            runId: $parent,
            turnNo: 2,
            stepId: 'turn-2-tools-1',
            attempt: 1,
            idempotencyKey: 'idem-reserved-pc',
            toolCallId: $tool,
            toolName: 'subagent',
            arguments: [],
            orderIndex: 0,
        ));

        $interruptionService->interrupt($lifecycle, DeferredSubagentInterruptionKindEnum::ParentCancelled);

        $this->assertCount(1, $commandBus->messages);
        $complete = $commandBus->messages[0];
        $this->assertInstanceOf(CompleteDeferredToolCall::class, $complete);
        $this->assertTrue($complete->isError);
        $this->assertTrue($complete->details['cancelled'] ?? false);
        $this->assertStringStartsWith('Subagent scout cancelled by parent run.', $complete->content[0]['text']);

        $registry = self::getContainer()->get(AgentArtifactRegistry::class);
        $this->assertSame(AgentArtifactStatusEnum::Cancelled, $registry->get($parent, $c1['artifactId'])->status);
    }

    /** @return iterable<string, array{bool}> */
    public static function launchInputCleanupFailures(): iterable
    {
        yield 'cleanup succeeds' => [false];
        yield 'cleanup fails without blocking handoff' => [true];
    }

    #[DataProvider('launchInputCleanupFailures')]
    public function testOwnerPreparedReadyChildExecutionRedeliveryEmitsRegistrationWithoutRelaunch(bool $failCleanup): void
    {
        $repo = self::getContainer()->get(DeferredSubagentBatchRepository::class);
        $factory = new DeferredSubagentBatchIdentityFactory();
        $parent = self::getContainer()->get(HatfieldSessionStore::class)->createSession('batch child');
        $tool = 'tool-batch-child-once';
        $lifecycle = $factory->batchLifecycleId($parent, $tool);
        $c1 = $factory->childIdentity($parent, $tool, 1);
        $inputStore = self::getContainer()->get(ToolLaunchInputStoreInterface::class);
        $reference = $inputStore->publish($parent, 2, 'turn-2-tools-1', $tool, 'deepseek/deepseek-v4-flash', '');
        $original = new ExecuteToolCall($parent, 2, 'turn-2-tools-1', 1, 'idem-child-once', $tool, 'subagent', ['agent' => 'scout', 'task' => 'Child task'], 0, parentModel: 'deepseek/deepseek-v4-flash', launchContext: $reference);
        $batchStore = self::getContainer()->get(ToolBatchStoreInterface::class);
        TestToolBatchRegistration::register(new ToolBatchCollector($batchStore), $batchStore, $parent, 2, 'turn-2-tools-1', [$original]);
        $original = $batchStore->load($parent, 2, 'turn-2-tools-1')->calls[$tool];
        $paths = self::getContainer()->get(ToolBatchRunStoragePathsInterface::class);
        $inputPath = \dirname($paths->resolveToolBatchesDirectory($parent)).'/tool-launch-inputs/'.hash('sha256', $tool).'.jsonl';
        $repo->reserveBatch(
            lifecycleId: $lifecycle,
            parentRunId: $parent,
            parentTurnNo: 2,
            parentToolCallId: $tool,
            parentOrderIndex: 0,
            deadlineAt: new \DateTimeImmutable('+600 seconds'),
            parentModel: 'deepseek/deepseek-v4-flash',
            childIntent: new DeferredSubagentBatchChildIntentDTO(batchIndex: 1, childRunId: $c1['childRunId'], artifactId: $c1['artifactId'], agentName: 'scout', task: 'Child task', launchModel: 'deepseek/deepseek-v4-flash', launchReasoning: 'medium'),
        );
        $deferred = self::getContainer()->get(DeferredToolCompletionRepositoryInterface::class);
        $deferred->preparePending(ToolCallResultFactory::correlationFromExecuteToolCall($original, $lifecycle));
        $repo->applyLaunchSuccessState($parent, $tool, $lifecycle, new \DateTimeImmutable());
        $deferred->markReady($lifecycle);
        $this->assertSame(DeferredToolCompletionStatusEnum::Pending, $deferred->status($lifecycle));
        $this->assertNotNull($deferred->findMetadataByDeferredId($lifecycle)?->readyAt);
        $this->ensureArtifactReserved($parent, $c1['childRunId'], $c1['artifactId'], 'scout', 'Child task');

        $handler = new ObserveDeferredSubagentBatchChildTurnHandler(
            $repo,
            self::getContainer()->get(DeferredSubagentChildRepository::class),
            new DeferredChildRunEventProjector(AttributeSerializerValidatorTestFactory::denormalizer(), new ToolExecutionEndPayloadCodec(AttributeSerializerValidatorTestFactory::serializer())),
            new TestLogger(),
            new TestMessageBus(),
        );
        $handler(new ObserveDeferredSubagentBatchChildTurnMessage($lifecycle, 1, $c1['childRunId'], RunStatus::Completed, 2, [
            new AfterTurnCommitEventSummary(1, RunEventTypeEnum::LlmStepCompleted->value, [
                'assistant_message' => ['role' => 'assistant', 'content' => [['type' => 'text', 'text' => 'child done']]],
            ]),
            new AfterTurnCommitEventSummary(2, RunEventTypeEnum::AgentEnd->value, ['reason' => 'completed']),
        ]));

        $commandBus = new TestMessageBus();
        $logger = new TestLogger();
        $cleanupStore = null;
        if ($failCleanup) {
            $cleanupStore = $this->createMock(ToolLaunchInputStoreInterface::class);
            $cleanupStore->expects($this->once())->method('delete')->willThrowException(new \RuntimeException('SECRET PATH AND INPUT CONTENT'));
        }
        $delivery = $this->buildLifecycleDelivery($commandBus, launchInputStore: $cleanupStore, completionLogger: $logger);
        self::getContainer()->get(RunOperationalProjectionRepository::class)->replace(new RunState($parent, RunStatus::Running, model: 'deepseek/deepseek-v4-flash'));
        $executor = $this->createMock(ToolExecutorInterface::class);
        $executor->expects($this->never())->method('execute');
        $launchInputs = $this->createMock(ToolLaunchInputStoreInterface::class);
        $launchInputs->expects($this->never())->method('read');
        $notifications = 0;
        $events = new EventDispatcher();
        $events->addListener(DeferredToolCompletionRegisteredEvent::class, static function () use (&$notifications): void { ++$notifications; });
        $workerBus = new TestMessageBus();
        $worker = new ExecuteToolCallWorker(
            $workerBus,
            new TestLogger(),
            $executor,
            $deferred,
            new ToolExecutionResultStore(),
            new NullRunOperationalStatusReader(),
            tracer: new RunTracer(new NullLogger()),
            eventDispatcher: $events,
            launchInputStore: $launchInputs,
        );
        $worker($original);
        $this->assertCount(0, $workerBus->messages, json_encode($workerBus->messages, \JSON_THROW_ON_ERROR));
        $this->assertSame(DeferredToolCompletionStatusEnum::Pending, $deferred->status($lifecycle));
        $this->assertSame(1, $notifications);
        $this->assertCount(0, $workerBus->messages);
        $this->assertFileExists($inputPath, 'Owner-prepared ready execution still retains launch input until delivery cleanup.');
        $delivery->deliver($lifecycle);
        $this->assertCount(1, $commandBus->messages);
        $complete = $commandBus->messages[0];
        $this->assertInstanceOf(CompleteDeferredToolCall::class, $complete);
        $this->assertSame($lifecycle, $complete->deferredId);
        $this->assertFalse($complete->isError);
        if ($failCleanup) {
            $this->assertFileExists($inputPath);
            $warnings = array_values(array_filter($logger->records, static fn ($record) => 'warning' === $record['level']));
            $this->assertCount(1, $warnings);
            $this->assertSame('deferred_subagent_batch.launch_input_cleanup_failed', $warnings[0]['message']);
            $this->assertSame(\RuntimeException::class, $warnings[0]['context']['exception_class']);
            $this->assertSame($parent, $warnings[0]['context']['run_id']);
            $this->assertStringNotContainsString('SECRET', json_encode($warnings, \JSON_THROW_ON_ERROR));
        } else {
            $this->assertFileDoesNotExist($inputPath);
        }
        $worker($original);
        $this->assertSame(2, $notifications, 'Pending redelivery re-emits registration without reading input.');
        $terminalBus = new TestMessageBus();
        (new CompleteDeferredToolCallHandler($deferred, $terminalBus, self::getContainer()->get(RunLockManager::class), $batchStore, new TestLogger()))($complete);
        $this->assertSame(DeferredToolCompletionStatusEnum::Completed, $deferred->status($lifecycle));
        $this->assertCount(1, $terminalBus->messages);
        $worker($original);
        $this->assertSame(2, $notifications, 'Completed original execution redelivery is a no-op.');
        $this->assertCount(0, $workerBus->messages);
        $this->assertCount(1, $repo->findByLifecycleId($lifecycle)->children);
        $commandBus->messages = [];
        $delivery->deliver($lifecycle);
        $this->assertCount(0, $commandBus->messages);
    }

    public function testAgentResumeToolNameDeferredLifecyclePreservesToolNameThroughCompleteDeferredToolCall(): void
    {
        $repo = self::getContainer()->get(DeferredSubagentBatchRepository::class);
        $factory = new DeferredSubagentBatchIdentityFactory();
        $parent = self::getContainer()->get(HatfieldSessionStore::class)->createSession('batch resume');
        $tool = 'tool-batch-agent-resume-once';
        $lifecycle = $factory->batchLifecycleId($parent, $tool);
        $c1 = $factory->childIdentity($parent, $tool, 1);
        $repo->reserveBatch(
            lifecycleId: $lifecycle,
            parentRunId: $parent,
            parentTurnNo: 2,
            parentToolCallId: $tool,
            parentOrderIndex: 0,
            deadlineAt: new \DateTimeImmutable('+600 seconds'),
            childIntent: new DeferredSubagentBatchChildIntentDTO(batchIndex: 1, childRunId: $c1['childRunId'], artifactId: $c1['artifactId'], agentName: 'scout', task: 'Resume task', launchModel: 'deepseek/deepseek-v4-flash', launchReasoning: 'medium'),
        );
        $repo->applyLaunchSuccessState($parent, $tool, $lifecycle, new \DateTimeImmutable());
        $this->ensureArtifactReserved($parent, $c1['childRunId'], $c1['artifactId'], 'scout', 'Resume task');

        $handler = new ObserveDeferredSubagentBatchChildTurnHandler(
            $repo,
            self::getContainer()->get(DeferredSubagentChildRepository::class),
            new DeferredChildRunEventProjector(AttributeSerializerValidatorTestFactory::denormalizer(), new ToolExecutionEndPayloadCodec(AttributeSerializerValidatorTestFactory::serializer())),
            new TestLogger(),
            new TestMessageBus(),
        );
        $handler(new ObserveDeferredSubagentBatchChildTurnMessage($lifecycle, 1, $c1['childRunId'], RunStatus::Completed, 2, [
            new AfterTurnCommitEventSummary(1, RunEventTypeEnum::LlmStepCompleted->value, [
                'assistant_message' => ['role' => 'assistant', 'content' => [['type' => 'text', 'text' => 'resume child done']]],
            ]),
            new AfterTurnCommitEventSummary(2, RunEventTypeEnum::AgentEnd->value, ['reason' => 'completed']),
        ]));

        $deferred = self::getContainer()->get(DeferredToolCompletionRepositoryInterface::class);
        $this->registerCorrelation(new DeferredToolCompletionCorrelation(
            deferredId: $lifecycle,
            runId: $parent,
            turnNo: 2,
            stepId: 'turn-2-tools-1',
            attempt: 1,
            idempotencyKey: 'idem-agent-resume-once',
            toolCallId: $tool,
            toolName: 'agent_resume',
            arguments: [],
            orderIndex: 0,
        ));

        $commandBus = new TestMessageBus();
        $delivery = $this->buildLifecycleDelivery($commandBus);
        $delivery->deliver($lifecycle);
        $this->assertCount(1, $commandBus->messages);
        $complete = $commandBus->messages[0];
        $this->assertInstanceOf(CompleteDeferredToolCall::class, $complete);
        $this->assertSame($lifecycle, $complete->deferredId);
        $this->assertFalse($complete->isError);

        $resultBus = new TestMessageBus();
        $completionHandler = new CompleteDeferredToolCallHandler(
            $deferred,
            $resultBus,
            self::getContainer()->get(RunLockManager::class),
            self::getContainer()->get(ToolBatchStoreInterface::class),
            new TestLogger(),
        );
        $completionHandler($complete);
        $this->assertCount(1, $resultBus->messages);
        $toolCallResult = $resultBus->messages[0];
        $this->assertInstanceOf(ToolCallResult::class, $toolCallResult);
        $this->assertIsArray($toolCallResult->result);
        $this->assertSame('agent_resume', $toolCallResult->result['tool_name']);

        $commandBus->messages = [];
        $delivery->deliver($lifecycle);
        $this->assertCount(0, $commandBus->messages, 'Redelivered lifecycle observation must not complete parent tool twice');
    }

    public function testFailedChildOutcomeReadsCanonicalPresentation(): void
    {
        $identity = new ChildRunIdentityDTO(
            parentRunId: 'parent-canonical-outcome',
            childRunId: 'child-canonical-outcome',
            artifactId: 'artifact-canonical-outcome',
            displayName: 'scout',
            taskSummary: 'inspect',
            batchIndex: 1,
        );
        $events = self::getContainer()->get(EventStoreInterface::class);
        PreparedEventStoreSeeder::append($events, RunEvent::forAppend($identity->childRunId, 0, 'run_started', ['payload' => ['messages' => [['role' => 'assistant', 'content' => [['type' => 'text', 'text' => 'partial']]]]]]));
        PreparedEventStoreSeeder::append($events, RunEvent::forAppend($identity->childRunId, 0, 'agent_end', ['reason' => 'failed']));

        $outcome = $this->createOutcomeFactory()->buildNaturalArtifactOutcome(
            $identity,
            new DeferredChildRunLifecycleProjectionDTO(
                childStatus: RunStatus::Failed,
                childTurnNo: 1,
                lastCommittedSeq: 2,
                model: 'test/model',
                reasoning: 'medium',
                errorMessage: 'failed',
            ),
        );

        $this->assertSame(AgentArtifactStatusEnum::Failed, $outcome->status);
        $this->assertNotNull($outcome->childPresentation);
        $this->assertSame('partial', $outcome->childPresentation->assistantExcerpt);
        $this->assertSame(1, $outcome->childPresentation->messageCount);
        $this->assertSame([], $outcome->childPresentation->historyRecords);
    }

    public function testCanonicalChildReadFailureDegradesToSummaryWithoutPresentation(): void
    {
        $identity = new ChildRunIdentityDTO(
            parentRunId: 'parent-canonical-failure',
            childRunId: 'child-canonical-failure',
            artifactId: 'artifact-canonical-failure',
            displayName: 'scout',
            taskSummary: 'inspect',
            batchIndex: 1,
        );
        $events = $this->createMock(EventStoreInterface::class);
        $events->expects($this->once())->method('latestSequenceFor')->willThrowException(new \RuntimeException('SECRET canonical read failed'));
        $reader = new RunPresentationReader($events, self::getContainer()->get(RunLockManager::class), self::getContainer()->get(ReplayAssistantMessageFactory::class), self::getContainer()->get(ToolExecutionEndPayloadCodec::class), sources: self::getContainer()->get(RunHistorySourceProviderInterface::class));
        $logger = new TestLogger();

        $outcome = $this->createOutcomeFactory($reader, $logger)->buildNaturalArtifactOutcome(
            $identity,
            new DeferredChildRunLifecycleProjectionDTO(
                childStatus: RunStatus::Cancelled,
                childTurnNo: 1,
                lastCommittedSeq: 2,
                model: 'test/model',
                reasoning: 'medium',
            ),
        );

        $this->assertSame(AgentArtifactStatusEnum::Cancelled, $outcome->status);
        $this->assertNull($outcome->childPresentation);
        $this->assertSame('deferred_subagent.child_state_load_failed', $logger->records[0]['message']);
        $this->assertSame($identity->childRunId, $logger->records[0]['context']['child_run_id']);
        $this->assertStringNotContainsString('SECRET', json_encode($logger->records, \JSON_THROW_ON_ERROR));
    }

    #[DataProvider('delayedProgressCases')]
    public function testDelayedOwnerProgressBlocksCompletionUntilConsumption(string $mode, ?string $kind, bool $superseded = false): void
    {
        $repo = self::getContainer()->get(DeferredSubagentBatchRepository::class);
        $factory = new DeferredSubagentBatchIdentityFactory();
        $parent = self::getContainer()->get(HatfieldSessionStore::class)->createSession('delayed '.$mode.' '.($kind ?? 'natural'));
        $tool = 'call';
        $lifecycle = $factory->batchLifecycleId($parent, $tool);
        $child = $factory->childIdentity($parent, $tool, 1);
        $repo->reserveBatch($lifecycle, $parent, 2, $tool, 0, new \DateTimeImmutable('+1 hour'), new DeferredSubagentBatchChildIntentDTO(1, $child['childRunId'], $child['artifactId'], 'scout', 'task', 'model', 'medium'));
        $repo->applyLaunchSuccessState($parent, $tool, $lifecycle, new \DateTimeImmutable());
        $this->ensureArtifactReserved($parent, $child['childRunId'], $child['artifactId'], 'scout', 'task');
        $observer = new ObserveDeferredSubagentBatchChildTurnHandler($repo,
            self::getContainer()->get(DeferredSubagentChildRepository::class),
            new DeferredChildRunEventProjector(AttributeSerializerValidatorTestFactory::denormalizer(), new ToolExecutionEndPayloadCodec(AttributeSerializerValidatorTestFactory::serializer())), new TestLogger(), new TestMessageBus());
        $observer(new ObserveDeferredSubagentBatchChildTurnMessage($lifecycle, 1, $child['childRunId'], null === $kind ? RunStatus::Completed : RunStatus::Running, 1, [
            new AfterTurnCommitEventSummary(1, RunEventTypeEnum::LlmStepCompleted->value, ['assistant_message' => ['role' => 'assistant', 'content' => [['type' => 'text', 'text' => 'done']]]]),
        ]));
        if (null !== $kind) {
            $row = $repo->findEntityByLifecycleId($lifecycle);
            $row->interruptionKind = DeferredSubagentInterruptionKindEnum::from($kind);
            self::getContainer()->get('doctrine.orm.entity_manager')->flush();
        }
        $this->registerCorrelation(new DeferredToolCompletionCorrelation(
            $lifecycle, $parent, 2, 'step', 1, 'idempotency', $tool, 'subagent', [], 0,
        ));
        $inputs = self::getContainer()->get(ToolLaunchInputStoreInterface::class);
        $inputs->publish($parent, 2, 'step', $tool, 'model', '', []);
        $paths = self::getContainer()->get(ToolBatchRunStoragePathsInterface::class);
        $inputPath = \dirname($paths->resolveToolBatchesDirectory($parent)).'/tool-launch-inputs/'.hash('sha256', $tool).'.jsonl';
        $queued = new TestMessageBus();
        $appender = new SubagentProgressEventAppender($queued, SubagentProgressSerializerTestSupport::normalizer(), SubagentProgressSerializerTestSupport::validator(),
            self::getContainer()->get(RuntimeEventSinkInterface::class), self::getContainer()->get(RuntimeEventMapper::class), false);
        $completionBus = new TestMessageBus();
        $delivery = $this->buildLifecycleDelivery($completionBus, $appender);
        $delivery->deliver($lifecycle);
        $this->assertCount(1, $queued->messages);
        $this->assertSame([], $completionBus->messages);
        $before = $repo->findByLifecycleId($lifecycle);
        $this->assertSame(0, $before->deliveredProgressRevision);
        $this->assertNull($before->interruptionProgressEnqueuedAt);
        $this->assertNull($before->terminalCompletionEnqueuedAt);
        $delivery->deliver($lifecycle);
        $this->assertSame([], $completionBus->messages);
        $this->assertFileExists($inputPath);
        // A retry may queue the same command; only owner consumption commits it.
        $active = self::getContainer()->get(ActiveRunContextInterface::class);
        $active->loadRecovered(RunStateBuilder::running($parent)->withTurnNo(2)->withPendingToolCalls([$tool => false])->build());
        if ($superseded) {
            if (null !== $kind) {
                // Cancellation has finished; a follow-up turn owns the context
                // before the old forced command reaches run_control.
                $active->loadRecovered($active->requireLoaded($parent)->with(['status' => RunStatus::Cancelled, 'pendingToolCalls' => []]));
                $active->loadRecovered($active->requireLoaded($parent)->with(['status' => RunStatus::Running, 'turnNo' => 3, 'pendingToolCalls' => ['new-call' => false]]));
            } else {
                $active->loadRecovered($active->requireLoaded($parent)->with(['pendingToolCalls' => [$tool => true, 'sibling' => false]]));
            }
        }
        $bus = self::getContainer()->get('agent.command.bus');
        $bus->dispatch($queued->messages[0], [new ReceivedStamp('run_control')]);
        $bus->dispatch($queued->messages[1], [new ReceivedStamp('run_control')]);
        $this->assertSame($superseded ? 0 : 1, $active->requireLoaded($parent)->lastSeq);
        if ($superseded) {
            $this->assertNull(self::getContainer()->get(EventStoreInterface::class)->latestSequenceFor($parent));
        }
        $after = $repo->findByLifecycleId($lifecycle);
        if (null === $kind) {
            $this->assertSame($after->aggregateProgressRevision, $after->deliveredProgressRevision);
        } else {
            $this->assertNotNull($after->interruptionProgressEnqueuedAt);
        }
        $delivery->deliver($lifecycle);
        $this->assertCount(1, $completionBus->messages);
        $this->assertInstanceOf(CompleteDeferredToolCall::class, $completionBus->messages[0]);
        $this->assertNotNull($repo->findByLifecycleId($lifecycle)->terminalCompletionEnqueuedAt);
        $this->assertFileDoesNotExist($inputPath);
        $delivery->deliver($lifecycle);
        $this->assertCount(1, $completionBus->messages);
    }

    public static function delayedProgressCases(): iterable
    {
        yield 'single natural' => ['single', null];
        yield 'single cancellation' => ['single', 'parent_cancelled'];
        yield 'single timeout' => ['single', 'timeout'];
        yield 'resolved normal call retires its obligation' => ['single', null, true];
        yield 'cancelled single followed by new turn' => ['single', 'parent_cancelled', true];
    }

    #[TestWith(['subagent'])]
    #[TestWith(['agent_resume'])]
    #[TestWith(['subagent', true])]
    #[TestWith(['subagent', false, true])]
    public function testModelLaunchAcknowledgesRegisteredChildAndDeliversLateHandoff(string $toolName, bool $terminalFirst = false, bool $rebound = false): void
    {
        $container = self::getContainer();
        $parent = $container->get(HatfieldSessionStore::class)->createSession('model child launch');
        $factory = new DeferredSubagentBatchIdentityFactory();
        $id = $factory->batchLifecycleId($parent, 'call');
        $child = $factory->childIdentity($parent, 'call', 1);
        $repo = $container->get(DeferredSubagentBatchRepository::class);
        $repo->reserveBatch($id, $parent, 1, 'call', 0, new \DateTimeImmutable('+600 seconds'), new DeferredSubagentBatchChildIntentDTO(1, $child['childRunId'], $child['artifactId'], 'scout', 'inspect', 'deepseek/deepseek-v4-flash', 'medium'));
        // Launch follows the child's artifact reservation, which assigns its agent_id.
        $container->get(AgentArtifactRegistry::class)->create($parent, $child['artifactId'], $child['childRunId'], 'scout');
        $repo->applyLaunchSuccessState($parent, 'call', $id, new \DateTimeImmutable());
        $correlation = new DeferredToolCompletionCorrelation($id, $parent, 1, 'step', 1, 'key', 'call', $toolName, ['backgrounded' => true], 0);
        $state = new RunState($parent, RunStatus::Running, turnNo: 1, pendingToolCalls: ['call' => false], activeStepId: 'step');
        $bus = new TestMessageBus();
        $listener = new DeferredToolCompletionRegisteredBatchListener($repo, $bus);
        $handler = $container->get(BackgroundChildInvocationHandler::class);
        $this->registerCorrelation($correlation);
        $listener(new DeferredToolCompletionRegisteredEvent($correlation));
        $request = $bus->messages[1];
        $this->assertInstanceOf(BackgroundChildInvocationDTO::class, $request);
        if ($terminalFirst) {
            $container->get(ObserveDeferredSubagentBatchChildTurnHandler::class)(new ObserveDeferredSubagentBatchChildTurnMessage($id, 1, $child['childRunId'], RunStatus::Completed, 1, [new AfterTurnCommitEventSummary(1, RunEventTypeEnum::AgentEnd->value, ['reason' => 'completed'])]));
            $this->assertSame([], $handler->handle($request, $state)->events, 'Terminal child wins without a background acknowledgement.');
            $this->assertNull($repo->findByLifecycleId($id)->backgroundedAt);

            return;
        }
        $ack = $handler->handle($request, $state);
        $this->assertContains(RunEventTypeEnum::ToolExecutionEnd->value, array_column($ack->events, 'type'));
        $end = array_find($ack->events, static fn (RunEvent $event): bool => RunEventTypeEnum::ToolExecutionEnd->value === $event->type);
        $this->assertNotNull($end);
        $result = $container->get(ToolExecutionEndPayloadCodec::class)->fromEventPayload($end->payload)->result;
        $this->assertStringContainsString('Child invocation moved to background', $result['content'][0]['text']);
        $this->assertStringContainsString('Do not poll', $result['content'][0]['text']);
        $agentId = $container->get(AgentArtifactRegistry::class)->agentIdOf($parent, $child['artifactId']);
        $this->assertNotNull($agentId);
        $this->assertSame(['agent_id', 'status', 'message'], array_keys($result['structuredContent']));
        $this->assertSame('backgrounded', $result['structuredContent']['status']);
        $this->assertSame($agentId, $result['structuredContent']['agent_id']);
        $this->assertStringEndsWith("\nscout agent_id: {$agentId}", $result['content'][0]['text']);
        // The receipt names one handle, not the artifact or run identity it maps to.
        $this->assertStringNotContainsString($child['artifactId'], json_encode($result, \JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString($child['childRunId'], json_encode($result, \JSON_THROW_ON_ERROR));
        $this->assertStringContainsString('Child invocation moved to background', json_encode($ack->events, \JSON_THROW_ON_ERROR));
        $mark = $ack->postCommitActions[0]->message;
        $this->assertInstanceOf(MarkChildBackgroundedDTO::class, $mark);
        // Crash after the acknowledgement's SQL transaction but before publication.
        PreparedEventStoreSeeder::commitBeforePublication($container, $parent, 0, $ack->events, $ack->postCommitActions);
        $events = $container->get(PreparedTransitionEventStoreInterface::class);
        $this->assertNull($events->latestSequenceFor($parent));
        $this->assertNotNull($repo->findByLifecycleId($id)->backgroundedAt);
        $container->get(PendingTransitionRecovery::class)->recover($parent);
        $this->assertSame(\count($ack->events), $events->latestSequenceFor($parent));
        $this->assertSame([], $handler->handle($request, $state)->events, 'Duplicate launch intent cannot acknowledge twice.');
        $this->assertSame(DeferredToolCompletionStatusEnum::Completed, $container->get(DeferredToolCompletionRepositoryInterface::class)->status($id));
        $late = new TestMessageBus();
        $dispatcher = new DeferredSubagentBatchCompletionDispatcher($container->get(DeferredToolCompletionRepositoryInterface::class), $repo, $late, new TestLogger(), $container->get(ToolLaunchInputStoreInterface::class), $container->get(SubagentChildRunArtifactFinalizer::class), $container->get(OutputCap::class), $container->get(AgentArtifactRegistry::class));
        $outcome = new ChildRunTerminalOutcomeDTO(new ChildRunIdentityDTO($parent, $child['childRunId'], $child['artifactId'], 'scout', 'inspect'), AgentArtifactStatusEnum::Completed, summary: 'HANDOFF');
        if ($rebound) {
            // A real resume can rebind only after the old invocation has a
            // committed terminal observation, not merely a publication body.
            $current = $repo->findByLifecycleId($id);
            $repo->applyBatchChildLifecycleProjection($id, 1, new DeferredChildRunLifecycleProjectionDTO(RunStatus::Completed, 1, 1, 'deepseek/deepseek-v4-flash', 'medium'), 1, $current->children[0]->projectionVersion, $current->projectionVersion, false);
            $repo->freezeCompletionSource($id, new DeferredSubagentCompletionSourceDTO(
                $container->get(SubagentChildRunArtifactFinalizer::class)->preparePublication($outcome, $id), 'HANDOFF', false, null,
            ), $repo->findByLifecycleId($id)->projectionVersion);
            $repo->reserveBatch($id.'-resume', $parent, 2, 'resumed-call', 0, new \DateTimeImmutable('+600 seconds'), new DeferredSubagentBatchChildIntentDTO(1, $child['childRunId'], $child['artifactId'], 'scout', 'new task', 'deepseek/deepseek-v4-flash', 'medium'));
            $this->assertSame([], $repo->findByLifecycleId($id)->children);
        }
        $dispatcher->dispatchSingleCompletion(
            $repo->findByLifecycleId($id),
            $outcome,
            $rebound ? 'Newer resume body' : 'HANDOFF', false, null,
        );
        $this->assertCount(1, $late->messages);
        $this->assertInstanceOf(DeliverBackgroundCompletionDTO::class, $late->messages[0]);
        $this->assertSame('HANDOFF', $late->messages[0]->text);
        $this->assertSame($parent, $late->messages[0]->runId());
        $this->assertSame([
            'kind' => 'subagent', 'tool_call_id' => 'call', 'lifecycle_id' => $id,
            'children' => [['run_id' => $child['childRunId'], 'artifact_id' => $child['artifactId']]],
        ], $late->messages[0]->origin);
    }

    /**
     * @param array<int, array<string, mixed>> $appended
     */
    private function createSpyProgressAppender(array &$appended): SubagentProgressEventAppender
    {
        $repo = self::getContainer()->get(DeferredSubagentBatchRepository::class);
        $store = self::getContainer()->get(EventStoreInterface::class);
        $lock = self::getContainer()->get(RunLockManager::class);

        return new class($repo, $store, $lock, $appended, self::createStub(HistoryTailDiscardInterface::class)) extends SubagentProgressEventAppender {
            public function __construct(
                private DeferredSubagentBatchRepository $repo,
                private EventStoreInterface $store,
                private RunLockManager $lock,
                private array &$appended,
                private HistoryTailDiscardInterface $historyTailDiscard,
            ) {
            }

            public function append(
                string $parentRunId, int $parentTurnNo, string $parentToolCallId,
                int $parentOrderIndex, string $toolName,
                SubagentProgressSnapshotDTO $progress,
                string $lifecycleId, int $revision, ?string $interruptionKind = null,
            ): bool {
                $normalized = SubagentProgressSerializerTestSupport::normalizer()->normalize($progress);
                $this->appended[] = $normalized;
                $bus = new TestMessageBus();
                $handler = new CommitSubagentProgressHandler($this->repo);
                $active = new TestActiveRunContext();
                $active->loadRecovered(RunStateBuilder::running($parentRunId)
                    ->withTurnNo($parentTurnNo)->withLastSeq($this->store->latestSequenceFor($parentRunId) ?? 0)->withPendingToolCalls([$parentToolCallId => false])->build());
                $coordination = new SubagentProgressCoordinationHandler($this->repo);
                $coordinationBus = new MessageBus([
                    new HandleMessageMiddleware(new HandlersLocator([
                        ConsumeSubagentProgressDTO::class => [$coordination(...)],
                        DeliverDeferredSubagentBatchLifecycleMessage::class => [static fn (object $message) => $bus->dispatch($message)],
                    ])),
                ]);
                $dispatcher = new StepDispatcher($coordinationBus, $coordinationBus, new TestLogger(), events: new EventDispatcher());
                $commit = new RunCommit(
                    activeRunContext: $active,
                    eventStore: $this->store,
                    logger: new TestLogger(),
                    finalizer: TestTransitionFinalizerFactory::create($this->store, $dispatcher),
                    hookDispatcher: new HookDispatcher([]),
                    tracer: new RunTracer(new NullLogger()),
                    actionValidator: new CoordinationActionValidator([$coordination]),
                );
                $processor = new RunMessageProcessor($active, $this->lock, $commit, [$handler], new InMemoryCommandStore(), historyTailDiscard: $this->historyTailDiscard);
                $processor->process('command.subagent_progress', new CommitSubagentProgress(
                    $parentRunId, $parentTurnNo, $lifecycleId, $parentToolCallId, $parentOrderIndex, $revision, $normalized, $interruptionKind,
                ));

                return true;
            }
        };
    }

    private function createSnapshotFactory(): DeferredSubagentBatchProgressSnapshotFactory
    {
        return new DeferredSubagentBatchProgressSnapshotFactory(
            self::getContainer()->get(SubagentChildProgressSummaryBuilder::class),
            self::getContainer()->get(SubagentProgressSnapshotBuilder::class),
            self::getContainer()->get(AgentArtifactRegistry::class),
            new TestLogger(),
        );
    }

    private function createOutcomeFactory(?RunPresentationReader $reader = null, ?TestLogger $logger = null): DeferredSubagentBatchChildOutcomeFactory
    {
        return new DeferredSubagentBatchChildOutcomeFactory(
            $reader ?? self::getContainer()->get(RunPresentationReader::class),
            $logger ?? new TestLogger(),
        );
    }

    private function assertOmittedCanonicalResult(CompleteDeferredToolCall $completion, string $diagnostic): void
    {
        $serializer = AttributeSerializerValidatorTestFactory::serializer();
        $completion = $serializer->deserialize($serializer->serialize($completion, 'json'), CompleteDeferredToolCall::class, 'json');
        $correlation = self::getContainer()->get(DeferredToolCompletionRepositoryInterface::class)->findByDeferredId($completion->deferredId);
        $this->assertNotNull($correlation);
        $result = ToolCallResultFactory::fromDeferredCorrelationAndCompletion($correlation, $completion->content, $completion->details, $completion->isError, $completion->error, $completion->structuredContent);
        $codec = new ToolExecutionEndPayloadCodec($serializer);
        $recovered = $codec->fromEventPayload($codec->toEventPayload($result));
        $map = $recovered->result['structuredContent'];
        $this->assertSame($completion->content, $recovered->result['content']);
        $this->assertNull($recovered->result['details']);
        $this->assertSame($completion->structuredContent, $map);
        $this->assertTrue($map['handoff_omitted']);
        $this->assertNull($map['handoff']);
        $this->assertStringContainsString($diagnostic, $map['message']);
        $this->assertStringContainsString('agent_retrieve', $map['retrieval_hint']);
        $reducer = new RunStateReducer($serializer, $codec, messageNormalizer: new AgentMessageNormalizer(), assistantMessageFactory: new ReplayAssistantMessageFactory());
        $state = $reducer->replay(RunState::queued($correlation->runId), [
            new RunEvent($correlation->runId, 1, $correlation->turnNo, RunEventTypeEnum::ToolExecutionEnd->value, $codec->toEventPayload($result)),
            new RunEvent($correlation->runId, 2, $correlation->turnNo, RunEventTypeEnum::ToolBatchCommitted->value, []),
        ]);
        $this->assertCount(1, $state->messages);
        $this->assertSame($map, $state->messages[0]->structuredContent);
        $this->assertSame($completion->content, $state->messages[0]->content);
        $this->assertArrayNotHasKey('structuredContent', $state->messages[0]->details);
        $cap = new OutputCap(new OutputCapConfig(docCap: 320), new LockFactory(new InMemoryStore()), new TestLogger(), self::getContainer()->get(ToolRuntime::class));
        $hook = new OutputCapLlmTransformHook($cap, $serializer);
        $this->assertSame($state->messages, $hook->transformContext($state->messages, null, $correlation->runId));
        $this->assertSame('handoff_history', $map['mode']);
        // The model reads only the text, so it must name the exact handoff.
        $this->assertStringContainsString('agent_retrieve agent_id='.$map['agent_id'].' mode=handoff_history handoff_id='.$map['handoff_id'], $completion->content[0]['text']);
        $registry = self::getContainer()->get(AgentArtifactRegistry::class);
        $artifactId = $registry->findByAgentId($correlation->runId, $map['agent_id'])?->artifactId;
        $this->assertNotNull($artifactId);
        $this->assertStringContainsString($diagnostic, $registry->readHandoffHistoryEntry($correlation->runId, $artifactId, $map['handoff_id']));
    }

    private function buildLifecycleDelivery(TestMessageBus $commandBus, ?SubagentProgressEventAppender $spyAppender = null, ?ToolLaunchInputStoreInterface $launchInputStore = null, ?TestLogger $completionLogger = null, ?int $docCap = null): DeferredSubagentBatchLifecycleDeliveryService
    {
        $repo = self::getContainer()->get(DeferredSubagentBatchRepository::class);
        $ignoredProgress = [];
        $progress = new DeferredSubagentBatchProgressDeliveryService(
            $repo,
            $this->createSnapshotFactory(),
            $spyAppender ?? $this->createSpyProgressAppender($ignoredProgress),
            new TestLogger(),
        );
        $completionDispatcher = new DeferredSubagentBatchCompletionDispatcher(
            self::getContainer()->get(DeferredToolCompletionRepositoryInterface::class),
            $repo,
            $commandBus,
            $completionLogger ?? new TestLogger(),
            $launchInputStore ?? self::getContainer()->get(ToolLaunchInputStoreInterface::class),
            self::getContainer()->get(SubagentChildRunArtifactFinalizer::class),
            null === $docCap ? self::getContainer()->get(OutputCap::class) : new OutputCap(new OutputCapConfig(docCap: $docCap), new LockFactory(new InMemoryStore()), new TestLogger(), self::getContainer()->get(ToolRuntime::class)),
            self::getContainer()->get(AgentArtifactRegistry::class),
        );
        $outcomeFactory = $this->createOutcomeFactory();
        $handoffRenderer = self::getContainer()->get(SubagentChildRunHandoffRenderer::class);
        $naturalCompletion = new DeferredSubagentBatchTerminalCompletionService(
            $handoffRenderer,
            $completionDispatcher,
            $outcomeFactory,
            self::getContainer()->get(AgentArtifactRegistry::class),
        );
        $interruptionCompletion = new DeferredSubagentBatchInterruptionCompletionService(
            $repo,
            $handoffRenderer,
            $progress,
            $completionDispatcher,
            $outcomeFactory,
            self::getContainer()->get(AgentArtifactRegistry::class),
        );

        return new DeferredSubagentBatchLifecycleDeliveryService($repo, $progress, $naturalCompletion, $interruptionCompletion, $completionDispatcher);
    }

    private function registerCorrelation(DeferredToolCompletionCorrelation $correlation): void
    {
        TestToolBatchRegistration::registerDeferredInvocation(self::getContainer()->get(ToolBatchStoreInterface::class), $correlation);
        self::getContainer()->get(DeferredToolCompletionRepositoryInterface::class)->registerPending($correlation);
    }

    private function ensureArtifactReserved(
        string $parentRunId,
        string $childRunId,
        string $artifactId,
        string $agentName,
        string $task,
    ): void {
        $lifecycle = self::getContainer()->get(ChildRunArtifactLifecycleService::class);
        $lifecycle->ensureReservedPending(new ChildRunIdentityDTO(
            parentRunId: $parentRunId,
            childRunId: $childRunId,
            artifactId: $artifactId,
            displayName: $agentName,
            taskSummary: $task,
            batchIndex: 1));
    }
}
