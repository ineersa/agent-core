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
use Ineersa\AgentCore\Application\Pipeline\ToolExecutionEndPayloadCodec;
use Ineersa\AgentCore\Application\Replay\ReplayAssistantMessageFactory;
use Ineersa\AgentCore\Application\Replay\RunStateReducer;
use Ineersa\AgentCore\Contract\ActiveRunContextInterface;
use Ineersa\AgentCore\Contract\AgentRunnerInterface;
use Ineersa\AgentCore\Contract\EventStoreInterface;
use Ineersa\AgentCore\Contract\Exception\RunContextNotLoadedException;
use Ineersa\AgentCore\Contract\PreparedTransitionEventStoreInterface;
use Ineersa\AgentCore\Contract\Tool\DeferredToolCompletionRepositoryInterface;
use Ineersa\AgentCore\Contract\Tool\DeferredToolCompletionStatusEnum;
use Ineersa\AgentCore\Contract\Tool\ToolBatchStoreInterface;
use Ineersa\AgentCore\Contract\Tool\ToolExecutorInterface;
use Ineersa\AgentCore\Contract\Tool\ToolLaunchInputStoreInterface;
use Ineersa\AgentCore\Domain\Event\DeferredToolCompletionRegisteredEvent;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Domain\Event\RunEventTypeEnum;
use Ineersa\AgentCore\Domain\Extension\AfterTurnCommitHookContext;
use Ineersa\AgentCore\Domain\Message\AgentMessage;
use Ineersa\AgentCore\Domain\Message\AgentMessageNormalizer;
use Ineersa\AgentCore\Domain\Message\CompleteDeferredToolCall;
use Ineersa\AgentCore\Domain\Message\ExecuteToolCall;
use Ineersa\AgentCore\Domain\Message\ToolCallResult;
use Ineersa\AgentCore\Domain\Run\RunState;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\AgentCore\Domain\Run\StartRunInput;
use Ineersa\AgentCore\Domain\Tool\DeferredToolCompletionCorrelation;
use Ineersa\AgentCore\Tests\Support\AttributeSerializerValidatorTestFactory;
use Ineersa\AgentCore\Tests\Support\InMemoryEventStore;
use Ineersa\AgentCore\Tests\Support\NullRunOperationalStatusReader;
use Ineersa\AgentCore\Tests\Support\PreparedEventStoreSeeder;
use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\AgentCore\Tests\Support\TestMessageBus;
use Ineersa\AgentCore\Tests\Support\TestToolBatchRegistration;
use Ineersa\AgentCore\Tests\Support\TestTransitionFinalizerFactory;
use Ineersa\CodingAgent\Agent\Artifact\AgentArtifactRegistry;
use Ineersa\CodingAgent\Agent\Artifact\AgentArtifactRetrievalService;
use Ineersa\CodingAgent\Agent\Artifact\AgentArtifactStatusEnum;
use Ineersa\CodingAgent\Agent\Artifact\AgentChildRunEventStoreFactory;
use Ineersa\CodingAgent\Agent\Artifact\AgentRetrieveArgumentsDTO;
use Ineersa\CodingAgent\Agent\Execution\ChildRun\Contract\ChildRunIdentityDTO;
use Ineersa\CodingAgent\Agent\Execution\ChildRun\Contract\ChildRunTerminalOutcomeDTO;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Completion\DeferredSubagentBatchCompletionDispatcher;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Completion\DeferredSubagentBatchCompletionService;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Completion\DTO\DeferredSubagentCompletionSourceDTO;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Interruption\DeferredSubagentBatchParentCancelHookSubscriber;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Launch\DeferredSubagentBatchChildIntentDTO;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Launch\DeferredSubagentBatchIdentityFactory;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Lifecycle\DeferredSubagentBatchLifecycleService;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Lifecycle\DeferredToolCompletionRegisteredBatchListener;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Lifecycle\DeliverDeferredSubagentBatchLifecycleMessage;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Progress\DeferredSubagentBatchProgressDeliveryService;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Progress\DeferredSubagentBatchProgressSnapshotFactory;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Deferred\DeferredChildRunEventProjector;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Deferred\DeferredChildRunLifecycleProjectionDTO;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Deferred\DeferredSubagentInterruptionKindEnum;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Result\SubagentChildRunArtifactFinalizer;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Result\SubagentChildRunHandoffRenderer;
use Ineersa\CodingAgent\Application\Message\DTO\BackgroundChildInvocationDTO;
use Ineersa\CodingAgent\Application\Message\DTO\ClaimParentCancellationDTO;
use Ineersa\CodingAgent\Application\Message\DTO\DeliverBackgroundCompletionDTO;
use Ineersa\CodingAgent\Application\Message\DTO\MarkChildBackgroundedDTO;
use Ineersa\CodingAgent\Application\Pipeline\BackgroundChildInvocationHandler;
use Ineersa\CodingAgent\Config\OutputCapConfig;
use Ineersa\CodingAgent\Entity\DeferredSubagentBatchRepository;
use Ineersa\CodingAgent\Extension\Session\ExtensionSessionContext;
use Ineersa\CodingAgent\Extension\Session\ExtensionSessionEventPublisher;
use Ineersa\CodingAgent\Repository\RunOperationalProjectionRepository;
use Ineersa\CodingAgent\Runtime\Contract\RuntimeEventSinkInterface;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEvent;
use Ineersa\CodingAgent\Session\Contract\RunHistorySourceProviderInterface;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Session\History\RunPresentationReader;
use Ineersa\CodingAgent\Session\SessionAgentArtifactPathResolver;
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
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

#[Group('db')]
final class DeferredSubagentBatchLifecycleTest extends IsolatedKernelTestCase
{
    #[TestWith([false])]
    #[TestWith([true])]
    #[TestWith([false, true])]
    public function testInterruptionRespectsCommittedChildBeforeItsWakeUp(bool $resume, bool $timeout = false): void
    {
        $c = self::getContainer();
        $repo = $c->get(DeferredSubagentBatchRepository::class);
        $factory = new DeferredSubagentBatchIdentityFactory();
        $parent = $c->get(HatfieldSessionStore::class)->createSession('queued child wake-up');
        $lifecycle = $factory->batchLifecycleId($parent, 'launch');
        $identity = $factory->childIdentity($parent, 'launch');
        $run = $identity['childRunId'];
        $intent = new DeferredSubagentBatchChildIntentDTO($run, $identity['artifactId'], 'scout', 'inspect', 'llama_cpp_test/test', 'medium');
        $repo->reserveBatch($lifecycle, $parent, 1, 'launch', 0, new \DateTimeImmutable($timeout ? '-1 minute' : '+600 seconds'), $intent);
        $c->get(AgentArtifactRegistry::class)->create($parent, $identity['artifactId'], $run, 'scout');
        $repo->applyLaunchSuccessState($lifecycle, new \DateTimeImmutable());
        $previous = new RunState($run, RunStatus::Running, turnNo: 1, parentRunId: $parent);
        $c->get(ActiveRunContextInterface::class)->loadRecovered($previous);
        $transport = $c->get('messenger.transport.run_control');
        $transport->reset();
        $c->get(RunCommit::class)->commit($previous, $previous->with(['status' => RunStatus::Completed]), [
            RunEvent::forAppend($run, 1, 'llm_step_completed', ['assistant_message' => ['role' => 'assistant', 'content' => [['type' => 'text', 'text' => 'successful handoff']]]]),
            RunEvent::forAppend($run, 1, 'agent_end', ['reason' => 'completed']),
        ]);
        $this->assertEquals(new DeliverDeferredSubagentBatchLifecycleMessage($lifecycle), $transport->getSent()[0]->getMessage());
        $service = $c->get(DeferredSubagentBatchLifecycleService::class);
        if ($resume) {
            $service->advance($lifecycle);
            $repo->markTerminalCompletionEnqueued($lifecycle, new \DateTimeImmutable(), $repo->findByLifecycleId($lifecycle)->projectionVersion);
            $lifecycle = $factory->batchLifecycleId($parent, 'resume');
            $repo->reserveBatch($lifecycle, $parent, 2, 'resume', 0, new \DateTimeImmutable('+600 seconds'), $intent);
            $repo->applyLaunchSuccessState($lifecycle, new \DateTimeImmutable());
        }
        if ($timeout) {
            $this->registerCorrelation(new DeferredToolCompletionCorrelation($lifecycle, $parent, 1, 'step', 1, 'key', 'launch', 'subagent', [], 0));
            $bus = new TestMessageBus();
            $this->buildLifecycle($bus)->advance($lifecycle);
            $this->assertCount(1, $bus->messages);
            $this->assertInstanceOf(CompleteDeferredToolCall::class, $bus->messages[0]);
            $this->assertFalse($bus->messages[0]->isError);
            $this->assertStringContainsString('successful handoff', json_encode($bus->messages[0], \JSON_THROW_ON_ERROR));

            return;
        }
        $c->get(RunOperationalProjectionRepository::class)->deleteForOwnerSession($parent);
        // Cancellation was ahead of the wake-up in the owner FIFO.
        $hook = new DeferredSubagentBatchParentCancelHookSubscriber($repo, $service, new TestLogger());
        $actions = $hook->prepareAfterTurnCommit(new AfterTurnCommitHookContext($parent, 2, 'cancelling', [], 0, new RunState($parent, RunStatus::Cancelling, turnNo: 2)));
        PreparedEventStoreSeeder::commitBeforePublication($c, $parent, 0, [RunEvent::forAppend($parent, 2, 'agent_end', ['reason' => 'cancelled'])], $actions);
        $c->get(PendingTransitionRecovery::class)->recover($parent);
        if ($resume) {
            $this->assertSame(DeferredSubagentInterruptionKindEnum::ParentCancelled, $repo->findByLifecycleId($lifecycle)->interruptionKind);

            return;
        }
        $this->assertNull($repo->findByLifecycleId($lifecycle)->interruptionKind);
        $service->advance($lifecycle);
        $child = $repo->findByLifecycleId($lifecycle)->child;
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
        $c1 = $factory->childIdentity($parent, $tool);
        $repo->reserveBatch(
            lifecycleId: $lifecycle,
            parentRunId: $parent,
            parentTurnNo: 1,
            parentToolCallId: $tool,
            parentOrderIndex: 0,
            deadlineAt: new \DateTimeImmutable('+600 seconds'),
            childIntent: new DeferredSubagentBatchChildIntentDTO(childRunId: $c1['childRunId'], artifactId: $c1['artifactId'], agentName: 'h-one', task: 'H1', launchModel: 'deepseek/deepseek-v4-flash', launchReasoning: 'medium'),
        );
        $repo->applyLaunchSuccessState($lifecycle, new \DateTimeImmutable());

        // Registration listener dispatches delivery + schedules timeout
        $regBus = new TestMessageBus();
        $listener = new DeferredToolCompletionRegisteredBatchListener($repo, $regBus, $this->buildLifecycle($regBus));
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
        $this->assertEquals(new DeliverDeferredSubagentBatchLifecycleMessage($lifecycle), $regBus->messages[$backgrounded ? 2 : 1], 'The timer is the same wake-up.');

        // The parent commit claims the intent; a later registration only wakes the invocation.
        $hook = new DeferredSubagentBatchParentCancelHookSubscriber($repo, self::getContainer()->get(DeferredSubagentBatchLifecycleService::class), new TestLogger());
        $actions = $hook->prepareAfterTurnCommit(new AfterTurnCommitHookContext($parent, 1, 'cancelling', [], 0, new RunState($parent, RunStatus::Cancelling, turnNo: 1)));
        PreparedEventStoreSeeder::commitBeforePublication(self::getContainer(), $parent, 0, [RunEvent::forAppend($parent, 1, 'agent_end', ['reason' => 'cancelled'])], $actions);
        $this->assertSame(DeferredSubagentInterruptionKindEnum::ParentCancelled, $repo->findByLifecycleId($lifecycle)->interruptionKind);
        self::getContainer()->get(PendingTransitionRecovery::class)->recover($parent);

        $regBus2 = new TestMessageBus();
        $listener2 = new DeferredToolCompletionRegisteredBatchListener($repo, $regBus2, $this->buildLifecycle($regBus2));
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
        $this->assertEquals([new DeliverDeferredSubagentBatchLifecycleMessage($lifecycle)], $regBus2->messages);

        // Parent cancel hook acts only for a Cancelling/Cancelled parent
        $hook = new DeferredSubagentBatchParentCancelHookSubscriber($repo, self::getContainer()->get(DeferredSubagentBatchLifecycleService::class), new TestLogger());
        $actions = $hook->prepareAfterTurnCommit(new AfterTurnCommitHookContext(
            runId: $parent,
            turnNo: 1,
            status: 'cancelling',
            events: [],
            effectsCount: 0,
            runState: new RunState($parent, RunStatus::Cancelling, turnNo: 1),
        ));
        $this->assertCount(2, $actions);
        $this->assertEquals(new ClaimParentCancellationDTO($lifecycle), $actions[0]->message);
        $this->assertEquals(new DeliverDeferredSubagentBatchLifecycleMessage($lifecycle), $actions[1]);

        // Non-cancelling status does not dispatch
        $hook2 = new DeferredSubagentBatchParentCancelHookSubscriber($repo, self::getContainer()->get(DeferredSubagentBatchLifecycleService::class), new TestLogger());
        $actions2 = $hook2->prepareAfterTurnCommit(new AfterTurnCommitHookContext(
            runId: $parent,
            turnNo: 1,
            status: 'running',
            events: [],
            effectsCount: 0,
            runState: new RunState($parent, RunStatus::Running, turnNo: 1),
        ));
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
        $c1 = $factory->childIdentity($parent, $tool);
        $repo->reserveBatch(
            lifecycleId: $lifecycle,
            parentRunId: $parent,
            parentTurnNo: 2,
            parentToolCallId: $tool,
            parentOrderIndex: 0,
            deadlineAt: new \DateTimeImmutable('+600 seconds'),
            childIntent: new DeferredSubagentBatchChildIntentDTO(childRunId: $c1['childRunId'], artifactId: $c1['artifactId'], agentName: 's-nat', task: 'Do work', launchModel: 'deepseek/deepseek-v4-flash', launchReasoning: 'medium'),
        );
        $repo->applyLaunchSuccessState($lifecycle, new \DateTimeImmutable());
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

        $terminalStatus = match ($scenario) {
            'completed' => RunStatus::Completed,
            'failed' => RunStatus::Failed,
            default => RunStatus::Cancelled,
        };
        $this->appendChildEvents($c1['childRunId'], ...match ($scenario) {
            'completed' => [
                [RunEventTypeEnum::LlmStepCompleted->value, [
                    'assistant_message' => ['role' => 'assistant', 'content' => [['type' => 'text', 'text' => 'all done']]],
                    'usage' => ['input_tokens' => 10, 'output_tokens' => 5],
                ]],
                [RunEventTypeEnum::AgentEnd->value, ['reason' => 'completed']],
            ],
            'failed' => [
                [RunEventTypeEnum::LlmStepCompleted->value, [
                    'assistant_message' => ['role' => 'assistant', 'content' => [['type' => 'text', 'text' => 'oops']]],
                ]],
                [RunEventTypeEnum::LlmStepFailed->value, ['error' => ['user_message' => 'boom-msg']]],
            ],
            default => [
                [RunEventTypeEnum::LlmStepCompleted->value, ['assistant_message' => ['content' => [['type' => 'text', 'text' => 'stop']]]]],
                [RunEventTypeEnum::AgentEnd->value, ['reason' => 'cancelled']],
            ],
        });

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
        $commandBus = new TestMessageBus();
        $delivery = $this->buildLifecycle($commandBus, $this->spySink($appended), docCap: 'failed' === $scenario ? 160 : null);
        if ('completed' === $scenario) {
            $commandBus->messages = [];
            $delivery->advance($lifecycle);
            $this->assertFileExists($inputPath);
            $this->assertCount(0, $commandBus->messages, 'No completion before deferred registration');
            $this->assertSame([], $appended);
            $this->assertSame([], self::getContainer()->get(AgentArtifactRegistry::class)->listHandoffHistory($parent, $c1['artifactId']));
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
        $delivery->advance($lifecycle);
        $this->assertFileDoesNotExist($inputPath);

        $this->assertCount(1, $appended);
        $payload = $appended[0];
        $this->assertArrayNotHasKey('mode', $payload);
        $this->assertSame($c1['artifactId'], $payload['artifact_id']);
        $this->assertSame($c1['childRunId'], $payload['agent_run_id']);
        $this->assertSame('Do work', $payload['task_summary']);
        $this->assertArrayNotHasKey('children', $payload);
        $this->assertArrayNotHasKey('total_count', $payload);
        $this->assertSame($scenario, $payload['status']);
        if ('completed' === $scenario) {
            $this->assertArrayHasKey('input_tokens', $payload);
        }
        $this->assertCount(1, $commandBus->messages);
        $complete = $commandBus->messages[0];
        $this->assertInstanceOf(CompleteDeferredToolCall::class, $complete);
        $this->assertFalse($complete->isError);
        $this->assertNull($complete->error);
        $this->assertSame($payload, $complete->details['subagent_progress'], 'The result carries the final snapshot.');
        if ('failed' === $scenario) {
            $this->assertSame(['subagent_progress'], array_keys($complete->details));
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
            $this->assertSame(['subagent_progress' => $payload, 'handoff_markdown' => $map['handoff']], $complete->details);
        }

        $this->assertCount(1, $registry->listHandoffHistory($parent, $c1['artifactId']));
        $commandBus->messages = [];
        $delivery->advance($lifecycle);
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
    public function testSingleBatchInterruptionUsesPolicyReasonsProgressAndPresentation(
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
        $c1 = $factory->childIdentity($parent, $tool);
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
            childIntent: new DeferredSubagentBatchChildIntentDTO(childRunId: $c1['childRunId'], artifactId: $c1['artifactId'], agentName: 's-int', task: 'Interrupt me', launchModel: 'deepseek/deepseek-v4-flash', launchReasoning: 'medium'),
        );
        $repo->applyLaunchSuccessState($lifecycle, $startedAt);
        $this->ensureArtifactReserved($parent, $c1['childRunId'], $c1['artifactId'], 's-int', 'Interrupt me');

        if ('running_projection' === $variant) {
            $this->appendChildEvents($c1['childRunId'], [RunEventTypeEnum::LlmStepCompleted->value, [
                'assistant_message' => ['content' => [['type' => 'text', 'text' => 'working']]],
                'usage' => ['input_tokens' => 7, 'output_tokens' => 3],
            ]]);
        }

        $appended = [];
        $commandBus = new TestMessageBus();
        $cancelCalls = [];
        $agentRunner = new class($cancelCalls) implements AgentRunnerInterface {
            public function __construct(private array &$calls)
            {
            }

            public function start(StartRunInput $input): string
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
        $clock = new MockClock();
        $intentKind = DeferredSubagentInterruptionKindEnum::from($kind);
        $lifecycleService = $this->buildLifecycle($commandBus, $this->spySink($appended), docCap: 'timeout' === $kind ? 160 : null, agentRunner: $agentRunner, clock: $clock);
        if (DeferredSubagentInterruptionKindEnum::ParentCancelled === $intentKind) {
            $repo->claimInterruption($lifecycle, $intentKind);
        }
        // From here on every wake-up is also past the deadline.
        $clock->sleep(10);
        $lifecycleService->advance($lifecycle);
        if ('natural_terminal' === $variant) {
            $this->appendChildEvents($c1['childRunId'],
                [RunEventTypeEnum::LlmStepCompleted->value, [
                    'assistant_message' => ['role' => 'assistant', 'content' => [['type' => 'text', 'text' => 'natural done']]],
                    'usage' => ['input_tokens' => 4, 'output_tokens' => 2],
                ]],
                [RunEventTypeEnum::AgentEnd->value, ['reason' => 'completed']],
            );
        }
        $batch = $repo->findByLifecycleId($lifecycle);
        $this->assertSame($intentKind, $batch->interruptionKind, 'First-wins kind persisted before registration');

        $oppositeKind = DeferredSubagentInterruptionKindEnum::Timeout === $intentKind
            ? DeferredSubagentInterruptionKindEnum::ParentCancelled
            : DeferredSubagentInterruptionKindEnum::Timeout;
        $repo->claimInterruption($lifecycle, $oppositeKind);
        $lifecycleService->advance($lifecycle);
        $batch = $repo->findByLifecycleId($lifecycle);
        $this->assertSame($intentKind, $batch->interruptionKind, 'Opposite kind before registration does not override first-wins');
        if ('natural_terminal' === $variant) {
            // The child ended after the first claim, so no later wake-up cancels it again.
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

        $lifecycleService->advance($lifecycle);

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
            // natural_terminal: only the first wake-up found the child still running.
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
            $this->assertTrue($complete->isError);
            $this->assertStringContainsString('timed out', $complete->error['message'] ?? '');
            $this->assertArrayNotHasKey('cancelled', $complete->error);
            $this->assertOmittedCanonicalResult($complete, 'Child run timed out.');
            $this->assertStringContainsString('timed out', strtolower($registry->readHandoff($parent, $c1['artifactId'])));
            $this->assertSame(AgentArtifactStatusEnum::Failed, $art->status);
            $this->assertSame('Child run timed out.', $art->failureReason);
            $this->assertSame('Timed out after '.$timeoutSecs.'s.', $art->summary ?? '');
        } else {
            $this->assertTrue($complete->isError);
            $this->assertTrue($complete->details['cancelled'] ?? false);
            $this->assertTrue($complete->error['cancelled'] ?? false);
            $this->assertSame('Cancelled by parent run.', $map['message']);
            $this->assertSame(AgentArtifactStatusEnum::Cancelled, $art->status);
            $this->assertSame('Cancelled by parent run.', $art->summary);
        }

        // The interruption decides the card, also when the child ended after the claim.
        $this->assertCount(1, $appended);
        $this->assertSame('timeout' === $kind ? 'failed' : 'cancelled', $appended[0]['status']);
        $this->assertSame('no_projection' === $variant ? 0 : ('running_projection' === $variant ? 7 : 4), $appended[0]['input_tokens']);
        $this->assertSame($appended[0], $complete->details['subagent_progress']);

        if ('natural_terminal' === $variant) {
            if ('timeout' === $kind) {
                $this->assertSame(AgentArtifactStatusEnum::Failed, $art->status, 'Interruption owns artifact even after natural terminal projection');
            } else {
                $this->assertSame(AgentArtifactStatusEnum::Cancelled, $art->status, 'Interruption owns artifact even after natural terminal projection');
            }
        }

        if ('parent_cancelled' === $kind && 'running_projection' === $variant) {
            $container = self::getContainer();
            $container->get(ExtensionSessionEventPublisher::class)->select($parent, false);
            $snapshot = $container->get(ExtensionSessionContext::class);
            $this->assertSame(1, $snapshot->getBackgroundSnapshot()->activeSubagents);
            $this->assertNotNull($batchDone->terminalCompletionEnqueuedAt);
            $this->assertNull($batchDone->child->terminalCompletedAt);
            $lifecycleService->advance($lifecycle);
            $this->assertEquals($batchDone, $repo->findByLifecycleId($lifecycle), 'A repeated wake-up changes nothing.');
        }

        // A settled invocation follows its child until that child stops, and never delivers again.
        $commandBus->messages = [];
        $cursor = $batchDone->child->childEventCursor;
        $this->appendChildEvents($c1['childRunId'],
            [RunEventTypeEnum::LlmStepCompleted->value, ['assistant_message' => ['content' => [['type' => 'text', 'text' => 'late']]]]],
            [RunEventTypeEnum::AgentEnd->value, ['reason' => 'cancelled']],
        );
        $lifecycleService->advance($lifecycle);
        $settled = $repo->findByLifecycleId($lifecycle);
        $this->assertSame('natural_terminal' === $variant ? 'completed' : 'cancelled', $settled->child->terminalStatus);
        $this->assertSame($settled->child->terminalStatus, $settled->child->childLifecycleProjection->childStatus->value);
        $this->assertNotNull($settled->child->terminalCompletedAt);
        $this->assertSame($cursor + ('natural_terminal' === $variant ? 0 : 2), $settled->child->childEventCursor);
        $this->assertEquals($batchDone->terminalCompletionEnqueuedAt, $settled->terminalCompletionEnqueuedAt);
        if (isset($snapshot)) {
            $this->assertSame(0, $snapshot->getBackgroundSnapshot()->activeSubagents);
        }
        $this->assertEquals($art, $registry->get($parent, $c1['artifactId']));
        $lifecycleService->advance($lifecycle);
        $this->assertSame([], $commandBus->messages);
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

    /** The parent's cancel must reach its commit whatever the child's log looks like. */
    public function testParentCancelIsClaimedWhenTheChildLogCannotBeRead(): void
    {
        $repo = self::getContainer()->get(DeferredSubagentBatchRepository::class);
        $identities = new DeferredSubagentBatchIdentityFactory();
        $parent = self::getContainer()->get(HatfieldSessionStore::class)->createSession('cancel beside a broken child log');
        $lifecycle = $identities->batchLifecycleId($parent, 'call');
        ['childRunId' => $childRunId, 'artifactId' => $artifactId] = $identities->childIdentity($parent, 'call');
        $repo->reserveBatch($lifecycle, $parent, 1, 'call', 0, new \DateTimeImmutable('+600 seconds'), new DeferredSubagentBatchChildIntentDTO($childRunId, $artifactId, 'scout', 'inspect', 'test/model', 'medium'));
        $this->ensureArtifactReserved($parent, $childRunId, $artifactId, 'scout', 'inspect');
        $repo->applyLaunchSuccessState($lifecycle, new \DateTimeImmutable());
        $this->appendChildEvents($childRunId, [RunEventTypeEnum::TurnAdvanced->value, ['turn_no' => 1]]);
        $path = self::getContainer()->get(SessionAgentArtifactPathResolver::class)->eventsPath($parent, $artifactId);
        $this->assertStringStartsWith(realpath(getcwd()).\DIRECTORY_SEPARATOR, realpath($path));
        file_put_contents($path, "not an event\n");
        $before = $repo->findByLifecycleId($lifecycle);
        $logger = new TestLogger();

        $actions = (new DeferredSubagentBatchParentCancelHookSubscriber($repo, self::getContainer()->get(DeferredSubagentBatchLifecycleService::class), $logger))
            ->prepareAfterTurnCommit(new AfterTurnCommitHookContext($parent, 1, 'cancelling', [], 0, new RunState($parent, RunStatus::Cancelling, turnNo: 1)));

        $this->assertEquals($before, $repo->findByLifecycleId($lifecycle), 'Preparing the commit writes nothing, so it cannot lose a version conflict.');
        $this->assertCount(1, $logger->records);
        $this->assertSame('deferred_subagent_batch.parent_cancel_child_log_unreadable', $logger->records[0]['message']);
        PreparedEventStoreSeeder::commitBeforePublication(self::getContainer(), $parent, 0, [RunEvent::forAppend($parent, 1, 'agent_end', ['reason' => 'cancelled'])], $actions);
        $this->assertSame(DeferredSubagentInterruptionKindEnum::ParentCancelled, $repo->findByLifecycleId($lifecycle)->interruptionKind);
    }

    public function testParentCancelWhileChildStillReservedCancelsChildAndCompletesAfterRegistration(): void
    {
        $repo = self::getContainer()->get(DeferredSubagentBatchRepository::class);
        $factory = new DeferredSubagentBatchIdentityFactory();
        $parent = self::getContainer()->get(HatfieldSessionStore::class)->createSession('batch reserved cancellation');
        $tool = 'tool-batch-reserved-pc';
        $lifecycle = $factory->batchLifecycleId($parent, $tool);
        $c1 = $factory->childIdentity($parent, $tool);

        $repo->reserveBatch(
            lifecycleId: $lifecycle,
            parentRunId: $parent,
            parentTurnNo: 2,
            parentToolCallId: $tool,
            parentOrderIndex: 0,
            deadlineAt: new \DateTimeImmutable('+600 seconds'),
            childIntent: new DeferredSubagentBatchChildIntentDTO(childRunId: $c1['childRunId'], artifactId: $c1['artifactId'], agentName: 'scout', task: 'Late start', launchModel: 'deepseek/deepseek-v4-flash', launchReasoning: 'medium'),
        );
        $this->ensureArtifactReserved($parent, $c1['childRunId'], $c1['artifactId'], 'scout', 'Late start');

        $batch = $repo->findByLifecycleId($lifecycle);
        $this->assertNotNull($batch);

        $cancelCalls = [];
        $agentRunner = new class($cancelCalls) implements AgentRunnerInterface {
            public function __construct(private array &$calls)
            {
            }

            public function start(StartRunInput $input): string
            {
                throw new \RuntimeException('Reserved child must not start after parent cancel.');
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
        $service = $this->buildLifecycle($commandBus, agentRunner: $agentRunner);
        $repo->claimInterruption($lifecycle, DeferredSubagentInterruptionKindEnum::ParentCancelled);
        $service->advance($lifecycle);

        $this->assertCount(1, $cancelCalls, 'Reserved children must receive cancel before they can start later');
        $this->assertSame($c1['childRunId'], $cancelCalls[0]['runId']);
        $this->assertSame('Parent run cancelled subagent tool.', $cancelCalls[0]['reason']);
        $this->assertCount(0, $commandBus->messages, 'Completion still waits for deferred registration');

        $batch = $repo->findByLifecycleId($lifecycle);
        $this->assertSame(DeferredSubagentInterruptionKindEnum::ParentCancelled, $batch->interruptionKind);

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

        $service->advance($lifecycle);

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
        $c1 = $factory->childIdentity($parent, $tool);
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
            childIntent: new DeferredSubagentBatchChildIntentDTO(childRunId: $c1['childRunId'], artifactId: $c1['artifactId'], agentName: 'scout', task: 'Child task', launchModel: 'deepseek/deepseek-v4-flash', launchReasoning: 'medium'),
        );
        $deferred = self::getContainer()->get(DeferredToolCompletionRepositoryInterface::class);
        $deferred->registerPending(ToolCallResultFactory::correlationFromExecuteToolCall($original, $lifecycle));
        $repo->applyLaunchSuccessState($lifecycle, new \DateTimeImmutable());
        $this->assertSame(DeferredToolCompletionStatusEnum::Pending, $deferred->status($lifecycle));
        $this->assertNotNull($deferred->findMetadataByDeferredId($lifecycle)?->readyAt);
        $this->ensureArtifactReserved($parent, $c1['childRunId'], $c1['artifactId'], 'scout', 'Child task');

        $this->appendChildEvents($c1['childRunId'],
            [RunEventTypeEnum::LlmStepCompleted->value, [
                'assistant_message' => ['role' => 'assistant', 'content' => [['type' => 'text', 'text' => 'child done']]],
            ]],
            [RunEventTypeEnum::AgentEnd->value, ['reason' => 'completed']],
        );

        $commandBus = new TestMessageBus();
        $logger = new TestLogger();
        $cleanupStore = null;
        if ($failCleanup) {
            $cleanupStore = $this->createMock(ToolLaunchInputStoreInterface::class);
            $cleanupStore->expects($this->once())->method('delete')->willThrowException(new \RuntimeException('SECRET PATH AND INPUT CONTENT'));
        }
        $delivery = $this->buildLifecycle($commandBus, launchInputStore: $cleanupStore, completionLogger: $logger);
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
        $delivery->advance($lifecycle);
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
        $this->assertNotNull($repo->findByLifecycleId($lifecycle)->child);
        $commandBus->messages = [];
        $delivery->advance($lifecycle);
        $this->assertCount(0, $commandBus->messages);
    }

    public function testAgentResumeToolNameDeferredLifecyclePreservesToolNameThroughCompleteDeferredToolCall(): void
    {
        $repo = self::getContainer()->get(DeferredSubagentBatchRepository::class);
        $factory = new DeferredSubagentBatchIdentityFactory();
        $parent = self::getContainer()->get(HatfieldSessionStore::class)->createSession('batch resume');
        $tool = 'tool-batch-agent-resume-once';
        $lifecycle = $factory->batchLifecycleId($parent, $tool);
        $c1 = $factory->childIdentity($parent, $tool);
        $repo->reserveBatch(
            lifecycleId: $lifecycle,
            parentRunId: $parent,
            parentTurnNo: 2,
            parentToolCallId: $tool,
            parentOrderIndex: 0,
            deadlineAt: new \DateTimeImmutable('+600 seconds'),
            childIntent: new DeferredSubagentBatchChildIntentDTO(childRunId: $c1['childRunId'], artifactId: $c1['artifactId'], agentName: 'scout', task: 'Resume task', launchModel: 'deepseek/deepseek-v4-flash', launchReasoning: 'medium'),
        );
        $repo->applyLaunchSuccessState($lifecycle, new \DateTimeImmutable());
        $this->ensureArtifactReserved($parent, $c1['childRunId'], $c1['artifactId'], 'scout', 'Resume task');

        $this->appendChildEvents($c1['childRunId'],
            [RunEventTypeEnum::LlmStepCompleted->value, [
                'assistant_message' => ['role' => 'assistant', 'content' => [['type' => 'text', 'text' => 'resume child done']]],
            ]],
            [RunEventTypeEnum::AgentEnd->value, ['reason' => 'completed']],
        );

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
        $delivery = $this->buildLifecycle($commandBus);
        $delivery->advance($lifecycle);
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
        $delivery->advance($lifecycle);
        $this->assertCount(0, $commandBus->messages, 'Redelivered lifecycle observation must not complete parent tool twice');
    }

    public function testFailedChildHandoffCarriesPartialContextFromItsCanonicalEvents(): void
    {
        $handoff = $this->deliverTerminalChild(RunStatus::Failed, static function (string $childRunId): RunPresentationReader {
            $events = self::getContainer()->get(EventStoreInterface::class);
            PreparedEventStoreSeeder::append($events, RunEvent::forAppend($childRunId, 0, 'run_started', ['payload' => ['messages' => [['role' => 'assistant', 'content' => [['type' => 'text', 'text' => 'partial']]]]]]));
            PreparedEventStoreSeeder::append($events, RunEvent::forAppend($childRunId, 0, 'agent_end', ['reason' => 'failed']));

            return self::getContainer()->get(RunPresentationReader::class);
        }, new TestLogger());

        $this->assertStringContainsString('Status: failed', $handoff);
        $this->assertStringContainsString("## Last assistant excerpt\n\npartial", $handoff);
        $this->assertStringContainsString('- message_count: 1', $handoff);
    }

    public function testCanonicalChildReadFailureDegradesToAHandoffWithoutPartialContext(): void
    {
        $logger = new TestLogger();
        $events = $this->createMock(EventStoreInterface::class);
        $events->expects($this->once())->method('latestSequenceFor')->willThrowException(new \RuntimeException('SECRET canonical read failed'));
        $child = '';
        $handoff = $this->deliverTerminalChild(RunStatus::Cancelled, static function (string $childRunId) use ($events, &$child): RunPresentationReader {
            $child = $childRunId;

            return new RunPresentationReader($events, self::getContainer()->get(RunLockManager::class), self::getContainer()->get(ReplayAssistantMessageFactory::class), self::getContainer()->get(ToolExecutionEndPayloadCodec::class), sources: self::getContainer()->get(RunHistorySourceProviderInterface::class));
        }, $logger);

        $this->assertStringContainsString('Child run was cancelled.', $handoff);
        $this->assertStringNotContainsString('Partial context', $handoff);
        $records = array_values(array_filter($logger->records, static fn (array $record): bool => 'deferred_subagent.child_state_load_failed' === $record['message']));
        $this->assertCount(1, $records);
        $this->assertSame($child, $records[0]['context']['child_run_id']);
        $this->assertStringNotContainsString('SECRET', json_encode($logger->records, \JSON_THROW_ON_ERROR));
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
        $child = $factory->childIdentity($parent, 'call');
        $repo = $container->get(DeferredSubagentBatchRepository::class);
        $repo->reserveBatch($id, $parent, 1, 'call', 0, new \DateTimeImmutable('+600 seconds'), new DeferredSubagentBatchChildIntentDTO($child['childRunId'], $child['artifactId'], 'scout', 'inspect', 'deepseek/deepseek-v4-flash', 'medium'));
        // Launch follows the child's artifact reservation, which assigns its agent_id.
        $container->get(AgentArtifactRegistry::class)->create($parent, $child['artifactId'], $child['childRunId'], 'scout');
        $repo->applyLaunchSuccessState($id, new \DateTimeImmutable());
        $correlation = new DeferredToolCompletionCorrelation($id, $parent, 1, 'step', 1, 'key', 'call', $toolName, ['backgrounded' => true], 0);
        $state = new RunState($parent, RunStatus::Running, turnNo: 1, pendingToolCalls: ['call' => false], activeStepId: 'step');
        $bus = new TestMessageBus();
        $listener = new DeferredToolCompletionRegisteredBatchListener($repo, $bus, $this->buildLifecycle($bus));
        $handler = $container->get(BackgroundChildInvocationHandler::class);
        $this->registerCorrelation($correlation);
        $listener(new DeferredToolCompletionRegisteredEvent($correlation));
        $request = $bus->messages[1];
        $this->assertInstanceOf(BackgroundChildInvocationDTO::class, $request);
        if ($terminalFirst) {
            $batch = $repo->findByLifecycleId($id);
            $repo->applyBatchChildLifecycleProjection($id, new DeferredChildRunLifecycleProjectionDTO(RunStatus::Completed, 1, 1, 'deepseek/deepseek-v4-flash', 'medium'), $batch->child()->projectionVersion, $batch->projectionVersion);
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
        $dispatcher = new DeferredSubagentBatchCompletionDispatcher($container->get(DeferredToolCompletionRepositoryInterface::class), $repo, $late, new TestLogger(), $container->get(ToolLaunchInputStoreInterface::class), $container->get(SubagentChildRunArtifactFinalizer::class), $container->get(OutputCap::class), $container->get(AgentArtifactRegistry::class), $container->get(ClockInterface::class));
        $outcome = new ChildRunTerminalOutcomeDTO(new ChildRunIdentityDTO($parent, $child['childRunId'], $child['artifactId'], 'scout', 'inspect'), AgentArtifactStatusEnum::Completed, summary: 'HANDOFF');
        if ($rebound) {
            // A real resume can rebind only after the old invocation has a
            // committed terminal observation, not merely a publication body.
            $current = $repo->findByLifecycleId($id);
            $repo->applyBatchChildLifecycleProjection($id, new DeferredChildRunLifecycleProjectionDTO(RunStatus::Completed, 1, 1, 'deepseek/deepseek-v4-flash', 'medium'), $current->child->projectionVersion, $current->projectionVersion);
            $repo->freezeCompletionSource($id, new DeferredSubagentCompletionSourceDTO(
                $container->get(SubagentChildRunArtifactFinalizer::class)->preparePublication($outcome, $id), 'HANDOFF', false, null,
            ), $repo->findByLifecycleId($id)->projectionVersion);
            $repo->reserveBatch($id.'-resume', $parent, 2, 'resumed-call', 0, new \DateTimeImmutable('+600 seconds'), new DeferredSubagentBatchChildIntentDTO($child['childRunId'], $child['artifactId'], 'scout', 'new task', 'deepseek/deepseek-v4-flash', 'medium'));
            $this->assertNull($repo->findByLifecycleId($id)->child);
        }
        $dispatcher->dispatchSingleCompletion(
            $repo->findByLifecycleId($id),
            $outcome,
            $rebound ? 'Newer resume body' : 'HANDOFF', false, null, [],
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

    /** @param list<array<string, mixed>> $appended receives each shown snapshot */
    private function spySink(array &$appended): RuntimeEventSinkInterface
    {
        $sink = $this->createStub(RuntimeEventSinkInterface::class);
        $sink->method('emit')->willReturnCallback(function (RuntimeEvent $event) use (&$appended): void {
            $this->assertSame(0, $event->seq, 'Progress is transient.');
            $appended[] = $event->payload['subagent_progress'];
        });

        return $sink;
    }

    private function createSnapshotFactory(): DeferredSubagentBatchProgressSnapshotFactory
    {
        return new DeferredSubagentBatchProgressSnapshotFactory(
            self::getContainer()->get(AgentArtifactRegistry::class),
            new TestLogger(),
            self::getContainer()->get(ClockInterface::class),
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
        $this->assertSame($completion->details, $recovered->result['details']);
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

    private function buildLifecycle(TestMessageBus $commandBus, ?RuntimeEventSinkInterface $sink = null, ?ToolLaunchInputStoreInterface $launchInputStore = null, ?TestLogger $completionLogger = null, ?int $docCap = null, ?RunPresentationReader $presentationReader = null, ?AgentRunnerInterface $agentRunner = null, ?ClockInterface $clock = null): DeferredSubagentBatchLifecycleService
    {
        $repo = self::getContainer()->get(DeferredSubagentBatchRepository::class);
        $progress = new DeferredSubagentBatchProgressDeliveryService(
            $this->createSnapshotFactory(),
            SubagentProgressSerializerTestSupport::normalizer(),
            $sink ?? $this->createStub(RuntimeEventSinkInterface::class),
            true,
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
            self::getContainer()->get(ClockInterface::class),
        );
        $completion = new DeferredSubagentBatchCompletionService(
            self::getContainer()->get(SubagentChildRunHandoffRenderer::class),
            $completionDispatcher,
            self::getContainer()->get(AgentArtifactRegistry::class),
            $presentationReader ?? self::getContainer()->get(RunPresentationReader::class),
            $completionLogger ?? new TestLogger(),
        );

        $c = self::getContainer();

        return new DeferredSubagentBatchLifecycleService(
            $repo, $c->get(AgentChildRunEventStoreFactory::class), $c->get(DeferredChildRunEventProjector::class),
            $agentRunner ?? $this->createStub(AgentRunnerInterface::class), $c->get(DeferredToolCompletionRepositoryInterface::class),
            $progress, $completion, $completionDispatcher, $commandBus, $clock ?? $c->get(ClockInterface::class),
        );
    }

    /**
     * @param \Closure(string): RunPresentationReader $reader receives the child run id
     *
     * @return string the published handoff
     */
    private function deliverTerminalChild(RunStatus $status, \Closure $reader, TestLogger $logger): string
    {
        $repo = self::getContainer()->get(DeferredSubagentBatchRepository::class);
        $identities = new DeferredSubagentBatchIdentityFactory();
        $parent = self::getContainer()->get(HatfieldSessionStore::class)->createSession('terminal child');
        $lifecycle = $identities->batchLifecycleId($parent, 'call');
        ['childRunId' => $childRunId, 'artifactId' => $artifactId] = $identities->childIdentity($parent, 'call');
        $repo->reserveBatch($lifecycle, $parent, 1, 'call', 0, new \DateTimeImmutable('+600 seconds'), new DeferredSubagentBatchChildIntentDTO($childRunId, $artifactId, 'scout', 'inspect', 'test/model', 'medium'));
        $this->ensureArtifactReserved($parent, $childRunId, $artifactId, 'scout', 'inspect');
        $repo->applyLaunchSuccessState($lifecycle, new \DateTimeImmutable());
        $batch = $repo->findByLifecycleId($lifecycle);
        $this->registerCorrelation(new DeferredToolCompletionCorrelation($lifecycle, $parent, 1, 'step', 1, 'key', 'call', 'subagent', [], 0));
        $repo->applyBatchChildLifecycleProjection($lifecycle, new DeferredChildRunLifecycleProjectionDTO($status, 1, 2, 'test/model', 'medium', errorMessage: RunStatus::Failed === $status ? 'failed' : null), $batch->child()->projectionVersion, $batch->projectionVersion);

        $this->buildLifecycle(new TestMessageBus(), completionLogger: $logger, presentationReader: $reader($childRunId))->advance($lifecycle);

        return self::getContainer()->get(AgentArtifactRegistry::class)->readHandoff($parent, $artifactId);
    }

    /** @param array{string, array<string, mixed>} ...$events type and payload, committed to the child's own log */
    private function appendChildEvents(string $childRunId, array ...$events): void
    {
        PreparedEventStoreSeeder::appendMany(self::getContainer()->get(PreparedTransitionEventStoreInterface::class), array_map(
            static fn (array $event): RunEvent => RunEvent::forAppend($childRunId, 1, ...$event), $events,
        ));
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
        self::getContainer()->get(AgentArtifactRegistry::class)->create($parentRunId, $artifactId, $childRunId, $agentName);
    }
}
