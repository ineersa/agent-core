<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Session\Repair;

use Doctrine\ORM\EntityManagerInterface;
use Ineersa\AgentCore\Application\Handler\CoordinationActionValidator;
use Ineersa\AgentCore\Application\Handler\EffectDispatchFailedEvent;
use Ineersa\AgentCore\Application\Handler\HookDispatcher;
use Ineersa\AgentCore\Application\Handler\RunLockManager;
use Ineersa\AgentCore\Application\Handler\RunTracer;
use Ineersa\AgentCore\Application\Handler\StepDispatcher;
use Ineersa\AgentCore\Application\Pipeline\AdvanceRunHandler;
use Ineersa\AgentCore\Application\Pipeline\ApplyCommandHandler;
use Ineersa\AgentCore\Application\Pipeline\CommandMailboxPolicy;
use Ineersa\AgentCore\Application\Pipeline\RunCommit;
use Ineersa\AgentCore\Application\Pipeline\ToolExecutionEndPayloadCodec;
use Ineersa\AgentCore\Application\Replay\ReplayAssistantMessageFactory;
use Ineersa\AgentCore\Application\Replay\ReplayEventPreparer;
use Ineersa\AgentCore\Application\Replay\RunStateReducer;
use Ineersa\AgentCore\Contract\ActiveRunContextInterface;
use Ineersa\AgentCore\Contract\CommandStoreInterface;
use Ineersa\AgentCore\Contract\Tool\DeferredToolCompletionStatusEnum;
use Ineersa\AgentCore\Contract\Tool\ToolBatchStoreInterface;
use Ineersa\AgentCore\Domain\Command\CoreCommandKind;
use Ineersa\AgentCore\Domain\Coordination\DispatchCoordinationMessageDTO;
use Ineersa\AgentCore\Domain\Coordination\EnqueueCommandDTO;
use Ineersa\AgentCore\Domain\Coordination\RejectCommandDTO;
use Ineersa\AgentCore\Domain\Event\EventFactory;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Domain\Event\RunEventTypeEnum;
use Ineersa\AgentCore\Domain\Message\AdvanceRun;
use Ineersa\AgentCore\Domain\Message\AgentMessage;
use Ineersa\AgentCore\Domain\Message\AgentMessageNormalizer;
use Ineersa\AgentCore\Domain\Message\ApplyCommand;
use Ineersa\AgentCore\Domain\Message\ApplyShellCommand;
use Ineersa\AgentCore\Domain\Message\ExecuteCompactionStep;
use Ineersa\AgentCore\Domain\Message\ExecuteLlmStep;
use Ineersa\AgentCore\Domain\Message\ExecuteShellToolCall;
use Ineersa\AgentCore\Domain\Message\ExecuteToolCall;
use Ineersa\AgentCore\Domain\Message\ToolCallResult;
use Ineersa\AgentCore\Domain\Run\RunState;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\AgentCore\Domain\Tool\DeferredToolCompletionCorrelation;
use Ineersa\AgentCore\Domain\Tool\DTO\ToolBatchStateDTO;
use Ineersa\AgentCore\Infrastructure\SymfonyAi\AgentMessageToolCallSequenceValidator;
use Ineersa\AgentCore\Schema\EventPayloadNormalizer;
use Ineersa\AgentCore\Tests\Support\AttributeSerializerValidatorTestFactory;
use Ineersa\AgentCore\Tests\Support\CoordinationActionTestRunner;
use Ineersa\AgentCore\Tests\Support\TestActiveRunContext;
use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\AgentCore\Tests\Support\TestMessageBus;
use Ineersa\AgentCore\Tests\Support\TestToolBatchRegistration;
use Ineersa\AgentCore\Tests\Support\TestTransitionFinalizerFactory;
use Ineersa\CodingAgent\Application\Pipeline\ApplyShellCommandHandler;
use Ineersa\CodingAgent\Config\AppConfig;
use Ineersa\CodingAgent\Config\LoggingConfig;
use Ineersa\CodingAgent\Config\TuiConfig;
use Ineersa\CodingAgent\Entity\DeferredSubagentBatchRepository;
use Ineersa\CodingAgent\Entity\DeferredToolCompletionRepository;
use Ineersa\CodingAgent\Runtime\Contract\SessionRepairRefusalReasonEnum;
use Ineersa\CodingAgent\Runtime\Messenger\EffectDispatchFailureSubscriber;
use Ineersa\CodingAgent\Session\Contract\RunHistorySourceProviderInterface;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Session\Repair\SessionRepairService;
use Ineersa\CodingAgent\Session\RunHistorySourceDTO;
use Ineersa\CodingAgent\Session\SessionRunEventStore;
use Ineersa\CodingAgent\Tests\Support\HistoryEventStoreFactory;
use Ineersa\CodingAgent\Tests\Support\RecordingRuntimeEventSink;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;

#[Group('session-repair')]
final class SessionRepairServiceTest extends IsolatedKernelTestCase
{
    private const string TOOL_CALL_ID = 'call_00_abc';

    private const string STEP_ID = 'follow_up-xyz';

    private string $projectDir = '';

    private RecordingRuntimeEventSink $notifications;

    protected function setUp(): void
    {
        parent::setUp();

        $this->notifications = new RecordingRuntimeEventSink();

        $this->projectDir = TestDirectoryIsolation::createProjectTempDir('session-repair');
        TestDirectoryIsolation::ensureDirectory($this->projectDir.'/.hatfield/sessions');
    }

    protected function tearDown(): void
    {
        TestDirectoryIsolation::removeDirectory($this->projectDir);
        parent::tearDown();
    }

    public function testRepairKeepsPendingDeferredCommunication(): void
    {
        $tool = 'agent_steer';
        $container = self::getContainer();
        $run = $container->get(HatfieldSessionStore::class)->createSession('pending '.$tool);
        $call = new DeferredToolCompletionCorrelation(Uuid::v7()->toRfc4122(), $run, 1, 'step', 2, 'exact-key', 'host', $tool, ['text' => 'guidance'], 0);
        TestToolBatchRegistration::registerDeferredInvocation($container->get(ToolBatchStoreInterface::class), $call);
        $deferred = $container->get(DeferredToolCompletionRepository::class);
        $deferred->registerPending($call);
        $specs = [
            ['type' => RunEventTypeEnum::RunStarted->value, 'payload' => ['messages' => []]],
            ['type' => RunEventTypeEnum::TurnAdvanced->value, 'payload' => ['turn_no' => 1, 'step_id' => 'step']],
            ['type' => RunEventTypeEnum::LlmStepCompleted->value, 'payload' => ['step_id' => 'step', 'assistant_message' => ['role' => 'assistant', 'content' => null, 'tool_calls' => [['id' => 'host', 'name' => $tool, 'arguments' => $call->arguments, 'order_index' => 0]]]]],
        ];
        $this->persistRunEvents($run, (new EventFactory())->eventsFromSpecs($run, 1, 1, $specs));
        $store = new TestActiveRunContext();
        $store->loadRecovered(new RunState($run, RunStatus::Running, turnNo: 1, lastSeq: \count($specs), activeStepId: 'step', pendingToolCalls: ['host' => false]));
        $bus = new TestMessageBus();
        $service = $this->createService($store, commandBus: $bus);

        $dry = $service->repair($run, false, Uuid::v7()->toRfc4122());
        $applied = $service->repair($run, true, Uuid::v7()->toRfc4122());

        $this->assertNull($dry->refusalReason);
        $this->assertNull($applied->refusalReason);
        $this->assertSame([], $bus->messages, 'A live deferred call is still awaited, never failed.');
        $this->assertSame(DeferredToolCompletionStatusEnum::Pending, $deferred->status($call->deferredId));
    }

    public function testNoRepairNeededWhenSessionIsCleanlyTerminal(): void
    {
        $runId = '1';
        $factory = new EventFactory();
        $this->persistRunEvents($runId, $factory->eventsFromSpecs($runId, 1, 1, [
            ['type' => RunEventTypeEnum::RunStarted->value, 'payload' => ['messages' => []]],
            ['type' => RunEventTypeEnum::TurnAdvanced->value, 'payload' => ['turn_no' => 1, 'step_id' => 'follow_up-1']],
            ['type' => RunEventTypeEnum::AgentEnd->value, 'payload' => ['reason' => 'completed']],
        ]));

        $runStore = new TestActiveRunContext();
        $runStore->loadRecovered(new RunState(
            runId: $runId,
            status: RunStatus::Completed,
            turnNo: 1,
            lastSeq: 3,
            model: 'test-model'));

        $service = $this->createService($runStore);
        $before = $this->readEvents($runId);

        $dryRun = $service->repair($runId, false, Uuid::v4()->toRfc4122());
        $this->assertFalse($dryRun->repairableStaleCancellationDetected);
        $this->assertFalse($dryRun->staleCancellationRepaired);
        $this->assertStringContainsStringIgnoringCase('no repairable corruption', $dryRun->message);

        $apply = $service->repair($runId, true, Uuid::v4()->toRfc4122());
        $this->assertFalse($apply->repairableStaleCancellationDetected);
        $this->assertFalse($apply->staleCancellationRepaired);
        $this->assertSame($before, $this->readEvents($runId));
    }

    public function testRepairsFailedTerminalToolBatchWithMissingResult(): void
    {
        $runId = 'failed-tool-result';
        $turnNo = 7;
        $stepId = 'advance-after-tools-failed';
        $toolCallId = 'call-failed-result';
        $factory = new EventFactory();
        $this->persistRunEvents($runId, $factory->eventsFromSpecs($runId, $turnNo, 1, [
            ['type' => RunEventTypeEnum::RunStarted->value, 'payload' => ['messages' => []]],
            ['type' => RunEventTypeEnum::TurnAdvanced->value, 'payload' => ['turn_no' => $turnNo, 'step_id' => $stepId]],
            ['type' => RunEventTypeEnum::LlmStepCompleted->value, 'payload' => [
                'step_id' => $stepId,
                'assistant_message' => [
                    'role' => 'assistant',
                    'content' => null,
                    'tool_calls' => [[
                        'id' => $toolCallId,
                        'name' => 'bash',
                        'arguments' => ['command' => 'castor test'],
                        'order_index' => 0,
                    ], [
                        'id' => 'background-host',
                        'name' => 'code_mode',
                        'arguments' => [],
                        'order_index' => 1,
                    ]],
                ],
            ]],
            ['type' => RunEventTypeEnum::ToolExecutionStart->value, 'payload' => [
                'tool_call_id' => $toolCallId,
                'tool_name' => 'bash',
                'order_index' => 0,
                'mode' => 'parallel',
            ]],
            ['type' => RunEventTypeEnum::ToolCallAcknowledged->value, 'payload' => static::getContainer()->get(ToolExecutionEndPayloadCodec::class)->toEventPayload(new ToolCallResult(
                $runId, $turnNo, $stepId, 1, 'host-key', 'background-host', 1,
                ['content' => [['type' => 'text', 'text' => 'HOST_ACK']], 'backgrounded' => true],
            ))],
            ['type' => RunEventTypeEnum::AgentEnd->value, 'payload' => [
                'reason' => 'failed',
                'error' => 'Handling ToolCallResult failed: Tool batch snapshot write failed.',
                'message_type' => ToolCallResult::class,
            ]],
        ]));

        $runStore = new TestActiveRunContext();
        $runStore->loadRecovered(new RunState(
            runId: $runId,
            status: RunStatus::Failed,
            turnNo: $turnNo,
            lastSeq: 6,
            activeStepId: $stepId,
            model: 'test-model',
        ));
        $service = $this->createService($runStore);
        $before = $this->readEvents($runId);

        $dryRun = $service->repair($runId, false, Uuid::v4()->toRfc4122());
        $this->assertTrue($dryRun->repairableStaleCancellationDetected);
        $this->assertFalse($dryRun->staleCancellationRepaired);
        $this->assertStringContainsString('failed session has unmatched assistant tool calls', $dryRun->message);
        $this->assertSame($before, $this->readEvents($runId));

        $applied = $service->repair($runId, true, Uuid::v4()->toRfc4122());
        $this->assertTrue($applied->staleCancellationRepaired);
        $this->assertStringContainsString('Failed session repaired', $applied->message);

        $events = $this->readEvents($runId);
        $this->assertSame(1, $this->countEvents($events, RunEventTypeEnum::ToolExecutionEnd->value));
        $this->assertSame(1, $this->countEvents($events, RunEventTypeEnum::ToolBatchCommitted->value));
        $this->assertSame(1, $this->countEvents($events, RunEventTypeEnum::AgentEnd->value));

        $messages = $this->replayMessages($runId);
        $this->assertCount(3, $messages);
        $this->assertSame('assistant', $messages[0]->role);
        $toolMessages = array_column(\array_slice($messages, 1), null, 'toolCallId');
        $this->assertSame('HOST_ACK', $toolMessages['background-host']->content[0]['text']);
        $this->assertFalse($toolMessages['background-host']->isError);
        $this->assertTrue($toolMessages[$toolCallId]->isError);
        $this->assertStringContainsString('run failed before the result was committed', (string) ($toolMessages[$toolCallId]->content[0]['text'] ?? ''));
        $this->assertReplayStatus($runId, RunStatus::Failed);

        $lineCountAfterFirst = \count($this->readRawLines($runId));
        $second = $service->repair($runId, true, Uuid::v4()->toRfc4122());
        $this->assertFalse($second->repairableStaleCancellationDetected);
        $this->assertSame($lineCountAfterFirst, \count($this->readRawLines($runId)));
    }

    public function testRefusedUserMessageAndQueuedAppendMessageResumeAfterRepair(): void
    {
        $runId = 'failed-unfinished-tool-resume';
        $turnNo = 3;
        $stepId = 'step-unfinished';
        $toolCallId = 'call-unfinished';
        $factory = new EventFactory();
        $initialUser = new AgentMessage('user', [['type' => 'text', 'text' => 'Go.']]);
        $persistedEvents = $factory->eventsFromSpecs($runId, $turnNo, 1, [
            ['type' => RunEventTypeEnum::RunStarted->value, 'payload' => ['payload' => ['messages' => [$initialUser->toArray()], 'metadata' => ['model' => 'test/model']]]],
            ['type' => RunEventTypeEnum::TurnAdvanced->value, 'payload' => ['turn_no' => $turnNo, 'step_id' => $stepId]],
            ['type' => RunEventTypeEnum::LlmStepCompleted->value, 'payload' => [
                'step_id' => $stepId,
                'assistant_message' => [
                    'role' => 'assistant',
                    'content' => null,
                    'tool_calls' => [[
                        'id' => $toolCallId,
                        'name' => 'read',
                        'arguments' => ['path' => 'a'],
                        'order_index' => 0,
                    ]],
                ],
            ]],
            ['type' => RunEventTypeEnum::ToolExecutionStart->value, 'payload' => [
                'tool_call_id' => $toolCallId,
                'tool_name' => 'read',
                'order_index' => 0,
                'mode' => 'parallel',
            ]],
            ['type' => RunEventTypeEnum::AgentEnd->value, 'payload' => [
                'reason' => 'failed',
                'error' => 'Database is locked.',
                'message_type' => AdvanceRun::class,
            ]],
        ]);
        $this->persistRunEvents($runId, $persistedEvents);

        // Live state after WorkerFailedEventSubscriber: Failed with pendingToolCalls cleared.
        $liveState = new RunState(
            runId: $runId,
            status: RunStatus::Failed,
            turnNo: $turnNo,
            lastSeq: 5,
            messages: $this->replayMessages($runId),
            model: 'test/model',
        );
        $runStore = new TestActiveRunContext();
        $runStore->loadRecovered($liveState);

        $container = self::getContainer();
        $applyHandler = $container->get(ApplyCommandHandler::class);
        $commandStore = $container->get(CommandStoreInterface::class);
        $advanceHandler = $container->get(AdvanceRunHandler::class);

        $followUpPayload = ['message' => ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'Again.']]]];
        $refused = $applyHandler->handle(
            new ApplyCommand($runId, $turnNo, 'cmd-1', 1, 'follow-up-before-repair', CoreCommandKind::FollowUp, $followUpPayload),
            $liveState,
        );
        $this->assertNotNull($refused->nextState);
        $this->assertSame(RunEventTypeEnum::AgentCommandRejected->value, $refused->events[0]->type);
        $this->assertStringContainsString('/repair', (string) ($refused->events[0]->payload['reason'] ?? ''));
        $this->assertEquals($liveState->messages, $refused->nextState->messages);
        $this->assertCount(1, $refused->postCommitActions);
        $this->assertInstanceOf(RejectCommandDTO::class, $refused->postCommitActions[0]);
        $persistedEvents = [...$persistedEvents, ...$refused->events];
        $this->persistRunEvents($runId, $persistedEvents);
        $liveState = $refused->nextState;
        $runStore->loadRecovered($liveState);

        // Background completion (AppendMessage) queues without starting a turn.
        $appendPayload = ['message' => ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'Background job finished.']]]];
        $queuedAppend = $applyHandler->handle(
            new ApplyCommand($runId, $turnNo, 'cmd-2', 1, 'append-before-repair', CoreCommandKind::AppendMessage, $appendPayload),
            $liveState,
        );
        $this->assertNotNull($queuedAppend->nextState);
        $this->assertSame(RunEventTypeEnum::AgentCommandQueued->value, $queuedAppend->events[0]->type);
        $this->assertCount(1, $queuedAppend->postCommitActions);
        $this->assertInstanceOf(EnqueueCommandDTO::class, $queuedAppend->postCommitActions[0]);
        $this->assertFalse(array_any($queuedAppend->postCommitActions, static fn (object $action): bool => $action instanceof DispatchCoordinationMessageDTO));
        CoordinationActionTestRunner::run($queuedAppend->postCommitActions[0], store: $commandStore);
        $persistedEvents = [...$persistedEvents, ...$queuedAppend->events];
        $this->persistRunEvents($runId, $persistedEvents);
        $liveState = $queuedAppend->nextState;
        $runStore->loadRecovered($liveState);

        // Real /repair closes the missing tool result.
        $service = $this->createService($runStore);
        $repaired = $service->repair($runId, true, Uuid::v4()->toRfc4122());
        $this->assertTrue($repaired->staleCancellationRepaired);
        $repairedState = $runStore->requireLoaded($runId);
        $this->assertSame(RunStatus::Failed, $repairedState->status);
        $this->assertSame(['user', 'assistant', 'tool'], array_map(static fn (AgentMessage $m): string => $m->role, $repairedState->messages));

        // Sending the user message again after /repair starts a turn and drains the queued AppendMessage too.
        $accepted = $applyHandler->handle(
            new ApplyCommand($runId, $repairedState->turnNo, 'cmd-3', 1, 'follow-up-after-repair', CoreCommandKind::FollowUp, $followUpPayload),
            $repairedState,
        );
        $this->assertNotNull($accepted->nextState);
        $this->assertSame(RunEventTypeEnum::AgentCommandQueued->value, $accepted->events[0]->type);
        $bus = new TestMessageBus();
        foreach ($accepted->postCommitActions as $action) {
            CoordinationActionTestRunner::run($action, bus: $bus, store: $commandStore);
        }
        $this->assertCount(1, $bus->messages);
        $this->assertInstanceOf(AdvanceRun::class, $bus->messages[0]);

        $advanced = $advanceHandler->handle($bus->messages[0], $accepted->nextState);
        $this->assertNotNull($advanced->nextState);
        $this->assertSame(RunStatus::Running, $advanced->nextState->status);
        $this->assertGreaterThan($turnNo, $advanced->nextState->turnNo);
        $this->assertSame(
            ['user', 'assistant', 'tool', 'user', 'user'],
            array_map(static fn (AgentMessage $m): string => $m->role, $advanced->nextState->messages),
        );
        $this->assertSame('Background job finished.', $advanced->nextState->messages[3]->content[0]['text']);
        $this->assertSame('Again.', $advanced->nextState->messages[4]->content[0]['text']);
        (new AgentMessageToolCallSequenceValidator())->validate($advanced->nextState->messages);
        $this->assertTrue(array_any($advanced->effects, static fn (object $effect): bool => $effect instanceof ExecuteLlmStep));
    }

    public function testShellCommandRefusedBeforeRepairAndRunsAfterRepair(): void
    {
        $runId = 'failed-unfinished-tool-shell';
        $turnNo = 3;
        $stepId = 'step-unfinished';
        $toolCallId = 'call-unfinished';
        $factory = new EventFactory();
        $initialUser = new AgentMessage('user', [['type' => 'text', 'text' => 'Go.']]);
        $persistedEvents = $factory->eventsFromSpecs($runId, $turnNo, 1, [
            ['type' => RunEventTypeEnum::RunStarted->value, 'payload' => ['payload' => ['messages' => [$initialUser->toArray()], 'metadata' => ['model' => 'test/model']]]],
            ['type' => RunEventTypeEnum::TurnAdvanced->value, 'payload' => ['turn_no' => $turnNo, 'step_id' => $stepId]],
            ['type' => RunEventTypeEnum::LlmStepCompleted->value, 'payload' => [
                'step_id' => $stepId,
                'assistant_message' => [
                    'role' => 'assistant',
                    'content' => null,
                    'tool_calls' => [[
                        'id' => $toolCallId,
                        'name' => 'read',
                        'arguments' => ['path' => 'a'],
                        'order_index' => 0,
                    ]],
                ],
            ]],
            ['type' => RunEventTypeEnum::ToolExecutionStart->value, 'payload' => [
                'tool_call_id' => $toolCallId,
                'tool_name' => 'read',
                'order_index' => 0,
                'mode' => 'parallel',
            ]],
            ['type' => RunEventTypeEnum::AgentEnd->value, 'payload' => [
                'reason' => 'failed',
                'error' => 'Database is locked.',
                'message_type' => AdvanceRun::class,
            ]],
        ]);
        $this->persistRunEvents($runId, $persistedEvents);

        $liveState = new RunState(
            runId: $runId,
            status: RunStatus::Failed,
            turnNo: $turnNo,
            lastSeq: 5,
            messages: $this->replayMessages($runId),
            model: 'test/model',
        );
        $runStore = new TestActiveRunContext();
        $runStore->loadRecovered($liveState);

        $eventStore = $this->createEventStore();
        $shellHandler = new ApplyShellCommandHandler(
            new EventFactory(),
            $eventStore,
            AttributeSerializerValidatorTestFactory::create()[0],
            new class($eventStore) implements RunHistorySourceProviderInterface {
                public function __construct(private SessionRunEventStore $store)
                {
                }

                public function historySource(string $runId): RunHistorySourceDTO
                {
                    return $this->store->historySource($runId);
                }
            },
        );

        $shellCommand = new ApplyShellCommand($runId, $turnNo, 'shell-step-1', 1, 'shell-before-repair', '!ls');
        $refused = $shellHandler->handle($shellCommand, $liveState);

        $this->assertNotNull($refused->nextState);
        $this->assertSame(RunStatus::Failed, $refused->nextState->status);
        $this->assertEquals($liveState->messages, $refused->nextState->messages);
        $this->assertSame([], $refused->effects);
        $this->assertSame([], $refused->nextState->pendingShellToolCalls);
        $this->assertCount(1, $refused->events);
        $this->assertSame(RunEventTypeEnum::AgentCommandRejected->value, $refused->events[0]->type);
        $this->assertSame('shell_command', $refused->events[0]->payload['kind'] ?? null);
        $this->assertSame('!ls', $refused->events[0]->payload['text'] ?? null);
        $this->assertSame('shell-before-repair', $refused->events[0]->payload['idempotency_key'] ?? null);
        $this->assertStringContainsString('/repair', (string) ($refused->events[0]->payload['reason'] ?? ''));

        $persistedEvents = [...$persistedEvents, ...$refused->events];
        $this->persistRunEvents($runId, $persistedEvents);
        $liveState = $refused->nextState;
        $runStore->loadRecovered($liveState);

        // Real /repair closes the missing tool result.
        $service = $this->createService($runStore);
        $repaired = $service->repair($runId, true, Uuid::v4()->toRfc4122());
        $this->assertTrue($repaired->staleCancellationRepaired);
        $repairedState = $runStore->requireLoaded($runId);
        $this->assertSame(RunStatus::Failed, $repairedState->status);
        $this->assertSame(['user', 'assistant', 'tool'], array_map(static fn (AgentMessage $m): string => $m->role, $repairedState->messages));

        // Sending the same command again (even with the same idempotency key) runs after /repair.
        $accepted = $shellHandler->handle($shellCommand, $repairedState);
        $this->assertNotNull($accepted->nextState);
        $this->assertSame(RunStatus::Running, $accepted->nextState->status);
        $this->assertCount(1, $accepted->effects);
        $this->assertInstanceOf(ExecuteShellToolCall::class, $accepted->effects[0]);
        $this->assertSame('ls', $accepted->effects[0]->commandText);
        $this->assertSame(RunEventTypeEnum::AgentCommandApplied->value, $accepted->events[0]->type);
        $this->assertSame('!ls', $accepted->events[0]->payload['text'] ?? null);
    }

    public function testCurrentLlmRepairPreservesInvocationIdentityOnNormalBus(): void
    {
        $runId = 'repair-llm';
        $stepId = 'step-repair';
        $key = hash('sha256', $runId.'|llm|1|'.$stepId);
        $factory = new EventFactory();
        $this->persistRunEvents($runId, $factory->eventsFromSpecs($runId, 1, 1, [
            ['type' => RunEventTypeEnum::RunStarted->value, 'payload' => ['payload' => ['messages' => []]]],
            ['type' => RunEventTypeEnum::TurnAdvanced->value, 'payload' => [
                'turn_no' => 1,
                'step_id' => $stepId,
                'operation_attempt' => 1,
                'operation_idempotency_key' => $key,
            ]],
        ]));
        $store = new TestActiveRunContext();
        $store->loadRecovered(new RunState(runId: $runId, status: RunStatus::Running, turnNo: 1, lastSeq: 2, activeStepId: $stepId));
        $bus = new TestMessageBus();
        $service = $this->createService($store, dispatcherBus: $bus);

        $dryRun = $service->repair($runId, false, Uuid::v4()->toRfc4122());
        $this->assertSame(0, $dryRun->activeOperationsRedriven);
        $this->assertSame([], $bus->messages);

        $applied = $service->repair($runId, true, Uuid::v4()->toRfc4122());
        $this->assertNull($applied->refusalReason);
        $this->assertSame(1, $applied->activeOperationsRedriven);
        $this->assertCount(1, $bus->messages);
        $request = $bus->messages[0];
        $this->assertInstanceOf(ExecuteLlmStep::class, $request);
        $this->assertSame($runId, $request->runId());
        $this->assertSame($stepId, $request->stepId());
        $this->assertSame($key, $request->idempotencyKey());
        $this->assertCount(2, $this->readEvents($runId));
        $this->assertStringContainsString('redrive requested', $applied->message);

        $rejectingBus = $this->createMock(MessageBusInterface::class);
        $rejectingBus->expects($this->once())->method('dispatch')->willThrowException(new \RuntimeException('broker unavailable'));
        $failedSend = $this->createService($store, dispatcherBus: $rejectingBus)->repair($runId, true, Uuid::v4()->toRfc4122());
        $this->assertStringContainsString('redrive requested', $failedSend->message);
        $this->assertStringNotContainsString('operation redriven.', $failedSend->message);
        $notifications = $this->notifications->drain($runId);
        $this->assertCount(1, $notifications);
        $this->assertSame(['accepted_dispatches' => 0, 'failed_dispatches' => 1], $notifications[0]->payload['metadata']);
        $this->assertSame('error', $notifications[0]->payload['severity']);
        $this->assertCount(2, $this->readEvents($runId));
    }

    #[TestWith(['conflict'])]
    #[TestWith(['missing'])]
    #[TestWith(['malformed'])]
    public function testInvalidCurrentCompactionAfterTerminalEndIsRefusedWithoutDispatch(string $mode): void
    {
        $runId = 'repair-compaction-conflict';
        $key = 'compact-key';
        $request = new ExecuteCompactionStep(
            runId: 'other-run', turnNo: 4, stepId: 'compact-step', attempt: 1, idempotencyKey: $key,
            model: 'test-model', modelOptions: [], summarizationMessages: [], retainedTailMessages: [],
            messagesCompacted: 0, messagesRetained: 0, firstRetainedIndex: 0, tokenEstimateBefore: 0, trigger: 'auto',
        );
        $serializer = AttributeSerializerValidatorTestFactory::create()[0];
        $factory = new EventFactory();
        $this->persistRunEvents($runId, $factory->eventsFromSpecs($runId, 4, 1, [
            ['type' => RunEventTypeEnum::RunStarted->value, 'payload' => ['payload' => ['messages' => []]]],
            ['type' => RunEventTypeEnum::TurnAdvanced->value, 'payload' => ['turn_no' => 4, 'step_id' => 'step-4']],
            ['type' => RunEventTypeEnum::AgentEnd->value, 'payload' => ['reason' => 'completed']],
            ['type' => RunEventTypeEnum::ContextCompactionStarted->value, 'payload' => [
                'turn_no' => 4,
                'step_id' => 'compact-step',
                'operation_attempt' => 1,
                'operation_idempotency_key' => $key,
                'worker_request' => match ($mode) {
                    'missing' => null,
                    'malformed' => [],
                    default => $serializer->normalize($request),
                },
            ]],
        ]));
        $store = new TestActiveRunContext();
        $store->loadRecovered(new RunState(runId: $runId, status: RunStatus::Compacting, turnNo: 4, lastSeq: 4, activeStepId: 'compact-step'));
        $bus = new TestMessageBus();

        $result = $this->createService($store, dispatcherBus: $bus)->repair($runId, true, Uuid::v4()->toRfc4122());

        $this->assertSame(SessionRepairRefusalReasonEnum::AmbiguousPendingWork, $result->refusalReason);
        $this->assertSame([], $bus->messages);
    }

    public function testWaitingHumanToolBatchIsNotRedrivenOrMutated(): void
    {
        $runId = 'repair-waiting-human';
        $stepId = 'human-tool-step';
        $call = new ExecuteToolCall($runId, 3, $stepId, 1, 'human-tool-key', 'call-human', 'ask_human', [], 0);
        $batchStore = $this->createStub(ToolBatchStoreInterface::class);
        $batchStore->method('load')->willReturn(new ToolBatchStateDTO(
            expectedOrder: ['call-human' => 0],
            calls: ['call-human' => $call],
            pendingQueue: ['call-human'],
            inFlight: [],
            results: [],
            finalized: false,
            awaitingHumanInput: ['call-human' => 'question-1'],
        ));
        $this->persistActiveToolBatchEvents($runId, $stepId, waitingHuman: true);
        $store = new TestActiveRunContext();
        $store->loadRecovered(new RunState(runId: $runId, status: RunStatus::WaitingHuman, turnNo: 3, lastSeq: 4, activeStepId: $stepId));
        $bus = new TestMessageBus();
        $service = $this->createService($store, dispatcherBus: $bus, toolBatchStore: $batchStore);
        $before = $this->readEvents($runId);

        $result = $service->repair($runId, true, Uuid::v4()->toRfc4122());
        $this->assertSame(SessionRepairRefusalReasonEnum::AmbiguousPendingWork, $result->refusalReason);
        $this->assertSame([], $bus->messages);
        $this->assertSame($before, $this->readEvents($runId));
    }

    public function testDryRunAndRepeatedApplyRedriveIdleRunningStateWithoutEvents(): void
    {
        $runId = 'repair-idle';
        $factory = new EventFactory();
        $this->persistRunEvents($runId, $factory->eventsFromSpecs($runId, 0, 1, [
            ['type' => RunEventTypeEnum::RunStarted->value, 'payload' => ['payload' => ['messages' => []]]],
        ]));
        $store = new TestActiveRunContext();
        $store->loadRecovered(new RunState(runId: $runId, status: RunStatus::Running, lastSeq: 1));
        $bus = new TestMessageBus();
        $service = $this->createService($store, commandBus: $bus);
        $before = $this->readEvents($runId);
        $key = hash('sha256', $runId.'|repair-advance|0|1');

        $this->assertSame(0, $service->repair($runId, false, Uuid::v4()->toRfc4122())->activeOperationsRedriven);
        $this->assertSame([], $bus->messages);

        $service->repair($runId, true, Uuid::v4()->toRfc4122());
        $service->repair($runId, true, Uuid::v4()->toRfc4122());
        $this->assertCount(2, $bus->messages);
        $this->assertContainsOnlyInstancesOf(AdvanceRun::class, $bus->messages);
        foreach ($bus->messages as $message) {
            $this->assertSame(0, $message->turnNo());
            $this->assertSame('repair-advance-0', $message->stepId());
            $this->assertSame(1, $message->attempt());
            $this->assertSame($key, $message->idempotencyKey());
        }
        $this->assertSame($before, $this->readEvents($runId));
    }

    public function testDryRunReportsStaleCancellation(): void
    {
        $runId = '2';
        $this->seedStaleCancellationHistory($runId, unresolvedTool: false);
        $runStore = $this->createStaleCancellationRunStore($runId, unresolvedTool: false);

        $service = $this->createService($runStore);
        $result = $service->repair($runId, false, Uuid::v4()->toRfc4122());

        $this->assertTrue($result->repairableStaleCancellationDetected);
        $this->assertStringContainsStringIgnoringCase('stale non-terminal cancellation', $result->message);
    }

    public function testApplyRepairsStaleCancellationAppendsTerminalEventsAndRebuildsCancelled(): void
    {
        $runId = '2';
        $this->seedStaleCancellationHistory($runId, unresolvedTool: false);
        $runStore = $this->createStaleCancellationRunStore($runId, unresolvedTool: false);
        $originalPrefix = $this->readRawLines($runId);

        $service = $this->createService($runStore);
        $result = $service->repair($runId, true, Uuid::v4()->toRfc4122());

        $this->assertTrue($result->staleCancellationRepaired);

        $lines = $this->readRawLines($runId);
        $last = json_decode($lines[\count($lines) - 1], true, 512, \JSON_THROW_ON_ERROR);
        $this->assertSame(RunEventTypeEnum::AgentEnd->value, $last['type']);
        $this->assertSame('cancelled', $last['payload']['reason'] ?? null);

        $this->assertContiguousSequences($lines);
        $this->assertReplayStatus($runId, RunStatus::Cancelled);

        for ($i = 0; $i < \count($originalPrefix); ++$i) {
            $this->assertSame($originalPrefix[$i], $lines[$i], \sprintf('Original line %d must be unchanged', $i + 1));
        }
    }

    public function testApplyRepairsStaleCancellationWithUnresolvedToolNeverCompleted(): void
    {
        $runId = '2';
        $this->seedStaleCancellationHistory($runId, unresolvedTool: true);
        $runStore = $this->createStaleCancellationRunStore($runId, unresolvedTool: true);

        $service = $this->createService($runStore);
        $result = $service->repair($runId, true, Uuid::v4()->toRfc4122());

        $decoded = $this->readEvents($runId);
        $last = $decoded[\count($decoded) - 1];
        $this->assertSame(RunEventTypeEnum::AgentEnd->value, $last['type']);
        $this->assertSame('cancelled', $last['payload']['reason'] ?? null);

        $this->assertSame(1, $this->countEvents($decoded, RunEventTypeEnum::ToolExecutionEnd->value));

        foreach ($decoded as $row) {
            if (RunEventTypeEnum::ToolExecutionEnd->value !== $row['type']) {
                continue;
            }
            [$serializer] = AttributeSerializerValidatorTestFactory::create();
            $typedResult = (new ToolExecutionEndPayloadCodec($serializer))
                ->fromEventPayload($row['payload']);
            if (self::TOOL_CALL_ID !== $typedResult->toolCallId) {
                continue;
            }
            $this->assertSame($runId, $typedResult->runId());
            $this->assertSame(self::TOOL_CALL_ID, $typedResult->toolCallId);
            $this->assertSame('Tool execution cancelled by user.', $typedResult->result['content'][0]['text'] ?? null);
            $this->assertTrue($typedResult->isError);
            $this->assertSame(['type' => 'cancelled', 'message' => 'Tool execution cancelled by user.'], $typedResult->error);
            $this->assertSame(hash('sha256', 'repair-cancel-'.$runId.'-'.self::TOOL_CALL_ID), $typedResult->idempotencyKey());
        }

        $replayed = $this->replayMessages($runId);
        $this->assertCount(2, $replayed);
        $this->assertSame('assistant', $replayed[0]->role);
        $this->assertSame('tool', $replayed[1]->role);
        $this->assertSame(self::TOOL_CALL_ID, $replayed[1]->toolCallId);

        $second = $service->repair($runId, true, Uuid::v4()->toRfc4122());
        $this->assertFalse($second->repairableStaleCancellationDetected);
        $this->assertSame(1, $this->countEvents($this->readEvents($runId), RunEventTypeEnum::ToolExecutionEnd->value));

        $this->assertReplayStatus($runId, RunStatus::Cancelled);
    }

    public function testARepairedCallThatNeverStartedKeepsItsToolName(): void
    {
        $runId = '2';
        $events = array_values(array_filter(
            $this->buildStaleCancellationEvents($runId, unresolvedTool: true),
            static fn (RunEvent $event): bool => RunEventTypeEnum::ToolExecutionStart->value !== $event->type,
        ));
        $this->persistRunEvents($runId, $events);
        $runStore = $this->createStaleCancellationRunStore($runId, unresolvedTool: true);

        $this->createService($runStore)->repair($runId, true, Uuid::v4()->toRfc4122());

        $replayed = $this->replayMessages($runId);
        $this->assertCount(2, $replayed);
        $this->assertSame(self::TOOL_CALL_ID, $replayed[1]->toolCallId);
        $this->assertSame('subagent', $replayed[1]->toolName);
    }

    public function testRepairIsIdempotent(): void
    {
        $runId = '2';
        $this->seedStaleCancellationHistory($runId, unresolvedTool: false);
        $runStore = $this->createStaleCancellationRunStore($runId, unresolvedTool: false);

        $service = $this->createService($runStore);
        $service->repair($runId, true, Uuid::v4()->toRfc4122());

        $lineCountAfterFirst = \count($this->readRawLines($runId));

        $second = $service->repair($runId, true, Uuid::v4()->toRfc4122());
        $this->assertFalse($second->repairableStaleCancellationDetected);
        $this->assertSame($lineCountAfterFirst, \count($this->readRawLines($runId)));
    }

    public function testRepairNeverEditsOrReordersExistingEvents(): void
    {
        $runId = '2';
        $this->seedStaleCancellationHistory($runId, unresolvedTool: false);
        $original = $this->readRawLines($runId);

        $runStore = $this->createStaleCancellationRunStore($runId, unresolvedTool: false);

        $service = $this->createService($runStore);
        $service->repair($runId, true, Uuid::v4()->toRfc4122());

        $lines = $this->readRawLines($runId);
        foreach ($original as $index => $expectedLine) {
            $this->assertSame($expectedLine, $lines[$index], \sprintf('Line %d must be byte-identical', $index + 1));
            $payload = json_decode($expectedLine, true, 512, \JSON_THROW_ON_ERROR);
            $this->assertSame($payload['seq'], json_decode($lines[$index], true, 512, \JSON_THROW_ON_ERROR)['seq']);
        }
    }

    public function testDuplicateSequencesProducesRefusal(): void
    {
        $runId = 'dup';
        $factory = new EventFactory();
        $this->persistRunEvents($runId, [
            $factory->event($runId, 1, 0, RunEventTypeEnum::RunStarted->value, []),
            $factory->event($runId, 2, 1, RunEventTypeEnum::TurnAdvanced->value, ['turn_no' => 1]),
            $factory->event($runId, 3, 1, RunEventTypeEnum::AgentEnd->value, ['reason' => 'completed']),
            $factory->event($runId, 3, 1, RunEventTypeEnum::AgentCommandApplied->value, ['kind' => 'cancel']),
        ]);

        $runStore = new TestActiveRunContext();
        $runStore->loadRecovered(RunState::queued($runId));

        $service = $this->createService($runStore);
        $before = $this->readRawLines($runId);
        $result = $service->repair($runId, true, Uuid::v4()->toRfc4122());

        $this->assertFalse($result->repairableStaleCancellationDetected);
        $this->assertSame(SessionRepairRefusalReasonEnum::DuplicateSequences, $result->refusalReason);
        $this->assertStringContainsStringIgnoringCase('duplicate', $result->message);
        $this->assertSame($before, $this->readRawLines($runId));
    }

    public function testAbandonedAllocationGapIsAcceptedByRepair(): void
    {
        $runId = 'abandoned-allocation';
        $factory = new EventFactory();
        $this->persistRunEvents($runId, [
            $factory->event($runId, 1, 0, RunEventTypeEnum::RunStarted->value, []),
            $factory->event($runId, 2, 1, RunEventTypeEnum::TurnAdvanced->value, ['turn_no' => 1]),
            $factory->event($runId, 4, 1, RunEventTypeEnum::AgentEnd->value, ['reason' => 'completed']),
        ]);

        $runStore = new TestActiveRunContext();
        $runStore->loadRecovered(new RunState(
            runId: $runId,
            status: RunStatus::Completed,
            turnNo: 1,
            lastSeq: 4,
            model: 'test-model'));

        $service = $this->createService($runStore);
        $before = $this->readRawLines($runId);
        $preview = $service->repair($runId, false, Uuid::v4()->toRfc4122());
        $this->assertNull($preview->refusalReason);
        $this->assertStringContainsStringIgnoringCase('no repairable corruption', $preview->message);

        $apply = $service->repair($runId, true, Uuid::v4()->toRfc4122());
        $this->assertNull($apply->refusalReason);
        $this->assertFalse($apply->staleCancellationRepaired);
        $this->assertSame($before, $this->readRawLines($runId));
        $this->assertSame([1, 2, 4], array_map(
            static fn (array $event): int => $event['seq'],
            $this->readEvents($runId),
        ));
    }

    public function testAmbiguousPendingWorkProducesTypedRefusal(): void
    {
        $runId = 'ambiguous';
        $events = $this->buildCanonicalToolTurnPrefix($runId, includeToolStart: true, includeCompletedToolGroup: false);
        $this->persistRunEvents($runId, $events);

        $runStore = new TestActiveRunContext();
        $runStore->loadRecovered(new RunState(
            runId: $runId,
            status: RunStatus::Running,
            turnNo: 33,
            lastSeq: \count($events),
            pendingToolCalls: [self::TOOL_CALL_ID => false],
            activeStepId: self::STEP_ID,
            model: 'test-model'));

        $service = $this->createService($runStore);
        $before = $this->readRawLines($runId);
        $result = $service->repair($runId, true, Uuid::v4()->toRfc4122());

        $this->assertSame(SessionRepairRefusalReasonEnum::AmbiguousPendingWork, $result->refusalReason);
        $this->assertSame($before, $this->readRawLines($runId));
    }

    public function testIncompleteLlmPhaseReceivesLlmStepAbortedOnCancellationRepair(): void
    {
        $runId = 'llm-incomplete';
        $factory = new EventFactory();
        $turnNo = 33;
        $events = $factory->eventsFromSpecs($runId, $turnNo, 1, [
            ['type' => RunEventTypeEnum::RunStarted->value, 'payload' => ['messages' => []]],
            ['type' => RunEventTypeEnum::AgentCommandApplied->value, 'payload' => ['kind' => 'follow_up', 'payload' => ['text' => 'continue']]],
            ['type' => RunEventTypeEnum::TurnAdvanced->value, 'payload' => ['turn_no' => $turnNo, 'step_id' => self::STEP_ID]],
            ['type' => RunEventTypeEnum::AgentCommandApplied->value, 'payload' => ['kind' => 'cancel']],
            ['type' => RunEventTypeEnum::AgentCommandRejected->value, 'payload' => ['reason' => 'Command "follow_up" rejected because cancellation is in progress.']],
        ]);
        $this->persistRunEvents($runId, $events);

        $runStore = new TestActiveRunContext();
        $runStore->loadRecovered(new RunState(
            runId: $runId,
            status: RunStatus::Cancelling,
            turnNo: $turnNo,
            lastSeq: \count($events),
            activeStepId: self::STEP_ID,
            model: 'test-model'));

        $service = $this->createService($runStore);
        $prefix = \count($events);
        $result = $service->repair($runId, true, Uuid::v4()->toRfc4122());
        $this->assertTrue($result->staleCancellationRepaired);

        $decoded = $this->readEvents($runId);
        $appended = \array_slice($decoded, $prefix);
        $this->assertSame(1, $this->countInSlice($appended, RunEventTypeEnum::LlmStepAborted->value));
        $this->assertSame(1, $this->countInSlice($appended, RunEventTypeEnum::AgentEnd->value));
        $this->assertReplayStatus($runId, RunStatus::Cancelled);
    }

    public function testToolPhaseAfterLlmStepCompletedDoesNotReceiveSyntheticLlmStepAborted(): void
    {
        $runId = 'tool-phase';
        $this->seedStaleCancellationHistory($runId, unresolvedTool: true);
        $runStore = $this->createStaleCancellationRunStore($runId, unresolvedTool: true);
        $prefix = \count($this->readRawLines($runId));

        $service = $this->createService($runStore);
        $result = $service->repair($runId, true, Uuid::v4()->toRfc4122());
        $this->assertTrue($result->staleCancellationRepaired);

        $decoded = $this->readEvents($runId);
        $appended = \array_slice($decoded, $prefix);
        $this->assertSame(0, $this->countInSlice($appended, RunEventTypeEnum::LlmStepAborted->value));
        $this->assertGreaterThanOrEqual(1, $this->countInSlice($appended, RunEventTypeEnum::ToolExecutionEnd->value));
    }

    public function testNoEventsRefusalLogsStructuredRefusal(): void
    {
        $runId = 'no-events';
        $logger = new TestLogger();
        $service = $this->createService(logger: $logger);
        $result = $service->repair($runId, true, Uuid::v4()->toRfc4122());

        $this->assertSame(SessionRepairRefusalReasonEnum::NoEvents, $result->refusalReason);
        $this->assertCount(1, $logger->records);
        $this->assertSame('session_repair.refused', $logger->records[0]['message']);
        $this->assertSame('no_events', $logger->records[0]['context']['refusal_reason']);
        $this->assertSame($runId, $logger->records[0]['context']['run_id']);
    }

    public function testMultiTurnLlmAbortTargetsOnlyLatestIncompletePhase(): void
    {
        $runId = 'multi-turn-llm';
        $factory = new EventFactory();
        $firstStep = 'follow_up-first';
        $secondStep = 'follow_up-second';
        $events = $factory->eventsFromSpecs($runId, 33, 1, [
            ['type' => RunEventTypeEnum::RunStarted->value, 'payload' => ['messages' => []]],
            ['type' => RunEventTypeEnum::TurnAdvanced->value, 'payload' => ['turn_no' => 1, 'step_id' => $firstStep]],
            ['type' => RunEventTypeEnum::LlmStepCompleted->value, 'payload' => ['step_id' => $firstStep, 'assistant_message' => ['role' => 'assistant', 'content' => 'done']]],
            ['type' => RunEventTypeEnum::TurnAdvanced->value, 'payload' => ['turn_no' => 33, 'step_id' => $secondStep]],
            ['type' => RunEventTypeEnum::AgentCommandApplied->value, 'payload' => ['kind' => 'cancel']],
        ]);
        $this->persistRunEvents($runId, $events);

        $runStore = new TestActiveRunContext();
        $runStore->loadRecovered(new RunState(
            runId: $runId,
            status: RunStatus::Cancelling,
            turnNo: 33,
            lastSeq: \count($events),
            activeStepId: $secondStep,
            model: 'test-model'));

        $service = $this->createService($runStore);
        $prefix = \count($events);
        $service->repair($runId, true, Uuid::v4()->toRfc4122());
        $decoded = $this->readEvents($runId);
        $appended = \array_slice($decoded, $prefix);
        $this->assertSame(1, $this->countInSlice($appended, RunEventTypeEnum::LlmStepAborted->value));
        $abort = null;
        foreach ($appended as $row) {
            if (RunEventTypeEnum::LlmStepAborted->value === $row['type']) {
                $abort = $row;
            }
        }
        $this->assertNotNull($abort);
        $this->assertSame($secondStep, $abort['payload']['step_id'] ?? null);
    }

    private function persistRunEvents(string $runId, array $events): void
    {
        $normalizer = new EventPayloadNormalizer();
        $lines = [];
        foreach ($events as $event) {
            $lines[] = json_encode($normalizer->normalizeRunEvent($event), \JSON_THROW_ON_ERROR);
        }
        $this->writeEvents($runId, $lines);
    }

    private function seedStaleCancellationHistory(string $runId, bool $unresolvedTool): void
    {
        $events = $this->buildStaleCancellationEvents($runId, $unresolvedTool);
        $this->persistRunEvents($runId, $events);
    }

    /**
     * @return list<RunEvent>
     */
    private function buildStaleCancellationEvents(string $runId, bool $unresolvedTool): array
    {
        $turnNo = 33;
        $factory = new EventFactory();
        $specs = [
            ['type' => RunEventTypeEnum::RunStarted->value, 'payload' => ['messages' => []]],
            ['type' => RunEventTypeEnum::AgentCommandApplied->value, 'payload' => ['kind' => 'follow_up', 'payload' => ['text' => 'run subagent']]],
            ['type' => RunEventTypeEnum::TurnAdvanced->value, 'payload' => ['turn_no' => $turnNo, 'step_id' => 'follow_up-abc']],
            ['type' => RunEventTypeEnum::LlmStepCompleted->value, 'payload' => [
                'step_id' => self::STEP_ID,
                'assistant_message' => [
                    'role' => 'assistant',
                    'content' => null,
                    'tool_calls' => [[
                        'id' => self::TOOL_CALL_ID,
                        'name' => 'subagent',
                        'arguments' => [],
                        'order_index' => 0,
                    ]],
                ],
            ]],
        ];

        if ($unresolvedTool) {
            $specs[] = [
                'type' => RunEventTypeEnum::ToolExecutionStart->value,
                'payload' => [
                    'tool_call_id' => self::TOOL_CALL_ID,
                    'tool_name' => 'subagent',
                    'order_index' => 0,
                    'mode' => 'async',
                    'step_id' => self::STEP_ID,
                ],
            ];
        } else {
            $specs = array_merge($specs, $this->canonicalCompletedToolGroupSpecs(
                runId: $runId,
                turnNo: $turnNo,
                stepId: self::STEP_ID,
                toolCallId: self::TOOL_CALL_ID,
                toolName: 'subagent',
                orderIndex: 0,
                resultText: 'done',
                isError: false,
            ));
        }

        $specs[] = ['type' => RunEventTypeEnum::AgentCommandApplied->value, 'payload' => ['kind' => 'cancel']];
        $specs[] = ['type' => RunEventTypeEnum::AgentCommandRejected->value, 'payload' => ['reason' => 'Command "follow_up" rejected because cancellation is in progress.']];

        return $factory->eventsFromSpecs($runId, $turnNo, 1, $specs);
    }

    /**
     * @return list<RunEvent>
     */
    private function buildCanonicalToolTurnPrefix(string $runId, bool $includeToolStart, bool $includeCompletedToolGroup): array
    {
        $turnNo = 33;
        $factory = new EventFactory();
        $specs = [
            ['type' => RunEventTypeEnum::RunStarted->value, 'payload' => ['messages' => []]],
            ['type' => RunEventTypeEnum::TurnAdvanced->value, 'payload' => ['turn_no' => $turnNo, 'step_id' => self::STEP_ID]],
            ['type' => RunEventTypeEnum::LlmStepCompleted->value, 'payload' => [
                'step_id' => self::STEP_ID,
                'assistant_message' => [
                    'role' => 'assistant',
                    'content' => null,
                    'tool_calls' => [[
                        'id' => self::TOOL_CALL_ID,
                        'name' => 'read',
                        'arguments' => [],
                        'order_index' => 0,
                    ]],
                ],
            ]],
        ];

        if ($includeToolStart) {
            $specs[] = [
                'type' => RunEventTypeEnum::ToolExecutionStart->value,
                'payload' => [
                    'tool_call_id' => self::TOOL_CALL_ID,
                    'tool_name' => 'read',
                    'order_index' => 0,
                    'mode' => 'async',
                    'step_id' => self::STEP_ID,
                ],
            ];
        }

        if ($includeCompletedToolGroup) {
            $specs = array_merge($specs, $this->canonicalCompletedToolGroupSpecs(
                runId: $runId,
                turnNo: $turnNo,
                stepId: self::STEP_ID,
                toolCallId: self::TOOL_CALL_ID,
                toolName: 'read',
                orderIndex: 0,
                resultText: 'file content',
                isError: false,
            ));
        }

        return $factory->eventsFromSpecs($runId, $turnNo, 1, $specs);
    }

    /**
     * @return list<array{type: string, payload: array<string, mixed>}>
     */
    private function canonicalCompletedToolGroupSpecs(
        string $runId,
        int $turnNo,
        string $stepId,
        string $toolCallId,
        string $toolName,
        int $orderIndex,
        string $resultText,
        bool $isError,
    ): array {
        $normalizer = new AgentMessageNormalizer();
        $toolResult = new ToolCallResult(
            runId: $runId,
            turnNo: $turnNo,
            stepId: $stepId,
            attempt: 1,
            idempotencyKey: hash('sha256', $toolCallId.'-result'),
            toolCallId: $toolCallId,
            orderIndex: $orderIndex,
            result: [
                'tool_name' => $toolName,
                'content' => [['type' => 'text', 'text' => $resultText]],
            ],
            isError: $isError,
            error: $isError ? ['type' => 'error', 'message' => $resultText] : null,
        );

        return [
            [
                'type' => RunEventTypeEnum::ToolExecutionStart->value,
                'payload' => [
                    'tool_call_id' => $toolCallId,
                    'tool_name' => $toolName,
                    'order_index' => $orderIndex,
                    'mode' => 'async',
                    'step_id' => $stepId,
                ],
            ],
            [
                'type' => RunEventTypeEnum::ToolExecutionEnd->value,
                'payload' => (new ToolExecutionEndPayloadCodec(AttributeSerializerValidatorTestFactory::serializer()))->toEventPayload($toolResult),
            ],
            [
                'type' => RunEventTypeEnum::ToolBatchCommitted->value,
                'payload' => [
                    'count' => 1,
                    'turn_no' => $turnNo,
                    'step_id' => $stepId,
                ],
            ],
        ];
    }

    /**
     * @param list<string> $lines
     */
    private function writeEvents(string $runId, array $lines): void
    {
        $dir = $this->projectDir.'/.hatfield/sessions/'.$runId;
        TestDirectoryIsolation::ensureDirectory($dir);
        file_put_contents($dir.'/events.jsonl', implode("\n", $lines)."\n");
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function readEvents(string $runId): array
    {
        $decoded = [];
        foreach ($this->readRawLines($runId) as $line) {
            $decoded[] = json_decode($line, true, 512, \JSON_THROW_ON_ERROR);
        }

        return $decoded;
    }

    /**
     * @return list<string>
     */
    private function readRawLines(string $runId): array
    {
        $path = $this->projectDir.'/.hatfield/sessions/'.$runId.'/events.jsonl';
        $contents = file_get_contents($path);
        $this->assertNotFalse($contents);

        $lines = [];
        foreach (explode("\n", $contents) as $line) {
            $trimmed = trim($line);
            if ('' !== $trimmed) {
                $lines[] = $trimmed;
            }
        }

        return $lines;
    }

    private function persistActiveToolBatchEvents(string $runId, string $stepId, bool $waitingHuman = false): void
    {
        $factory = new EventFactory();
        $specs = [
            ['type' => RunEventTypeEnum::RunStarted->value, 'payload' => ['payload' => ['messages' => []]]],
            ['type' => RunEventTypeEnum::TurnAdvanced->value, 'payload' => ['turn_no' => 3, 'step_id' => $stepId]],
            ['type' => RunEventTypeEnum::LlmStepCompleted->value, 'payload' => ['assistant_message' => [
                'role' => 'assistant',
                'content' => null,
                'tool_calls' => [['id' => 'call-pending', 'name' => 'read', 'arguments' => [], 'order_index' => 0]],
            ]]],
        ];
        if ($waitingHuman) {
            $specs[] = ['type' => RunEventTypeEnum::WaitingHuman->value, 'payload' => [
                'kind' => 'tool_call',
                'tool_call_id' => 'call-human',
                'tool_name' => 'ask_human',
                'question_id' => 'question-1',
                'prompt' => 'Continue?',
                'schema' => ['type' => 'string'],
                'continuation_ref' => [],
            ]];
        }

        $this->persistRunEvents($runId, $factory->eventsFromSpecs($runId, 3, 1, $specs));
    }

    private function createEventStore(): SessionRunEventStore
    {
        $appConfig = new AppConfig(
            tui: new TuiConfig(theme: 'default'),
            logging: new LoggingConfig(),
            cwd: $this->projectDir,
        );
        $hatfieldSessionStore = new HatfieldSessionStore(
            appConfig: $appConfig,
            entityManager: self::getContainer()->get(EntityManagerInterface::class),
            dispatcher: new EventDispatcher(), lockFactory: new LockFactory(new FlockStore()));
        $lockDir = $this->projectDir.'/.hatfield/locks';
        TestDirectoryIsolation::ensureDirectory($lockDir);

        return HistoryEventStoreFactory::create($hatfieldSessionStore, locks: new LockFactory(new FlockStore($lockDir)));
    }

    private function createService(?ActiveRunContextInterface $activeRunContext = null, ?TestLogger $logger = null, ?MessageBusInterface $dispatcherBus = null, ?ToolBatchStoreInterface $toolBatchStore = null, ?MessageBusInterface $commandBus = null): SessionRepairService
    {
        $activeRunContext ??= new TestActiveRunContext();
        $dispatcherBus ??= new TestMessageBus();
        $commandBus ??= new TestMessageBus();
        $toolBatchStore ??= $this->createStub(ToolBatchStoreInterface::class);

        $appConfig = new AppConfig(
            tui: new TuiConfig(theme: 'default'),
            logging: new LoggingConfig(),
            cwd: $this->projectDir,
        );

        $hatfieldSessionStore = new HatfieldSessionStore(
            appConfig: $appConfig,
            entityManager: self::getContainer()->get(EntityManagerInterface::class),
            dispatcher: new EventDispatcher(), lockFactory: new LockFactory(new FlockStore()));

        $lockDir = $this->projectDir.'/.hatfield/locks';
        TestDirectoryIsolation::ensureDirectory($lockDir);
        $locks = new RunLockManager(new LockFactory(new FlockStore($lockDir)));
        $dispatcherEvents = new EventDispatcher();
        $notifications = new EffectDispatchFailureSubscriber($this->notifications, consumerStdoutEvents: true);
        $dispatcherEvents->addListener(EffectDispatchFailedEvent::class, $notifications->onFailure(...));

        $eventStore = HistoryEventStoreFactory::create($hatfieldSessionStore, locks: new LockFactory(new FlockStore($lockDir)));

        return new SessionRepairService(
            eventStore: $eventStore,
            activeRunContext: $activeRunContext,
            runStateReducer: new RunStateReducer(AttributeSerializerValidatorTestFactory::denormalizer(), new ToolExecutionEndPayloadCodec(AttributeSerializerValidatorTestFactory::serializer()), messageNormalizer: new AgentMessageNormalizer(), assistantMessageFactory: new ReplayAssistantMessageFactory()),
            replayEventPreparer: new ReplayEventPreparer(),
            eventFactory: new EventFactory(),
            toolCallSequenceValidator: new AgentMessageToolCallSequenceValidator(),
            lockManager: $locks,
            logger: $logger ?? new NullLogger(),
            toolBatchStore: $toolBatchStore,
            serializer: AttributeSerializerValidatorTestFactory::create()[0],
            mailbox: self::getContainer()->get(CommandMailboxPolicy::class),
            runCommit: new RunCommit(
                activeRunContext: $activeRunContext,
                eventStore: $eventStore,
                logger: new NullLogger(),
                finalizer: TestTransitionFinalizerFactory::create($eventStore, new StepDispatcher($commandBus, $dispatcherBus, new TestLogger(), events: $dispatcherEvents), locks: $locks),
                hookDispatcher: new HookDispatcher([]),
                tracer: new RunTracer(new NullLogger()),
                actionValidator: self::getContainer()->get(CoordinationActionValidator::class),
            ),
            deferredBatches: self::getContainer()->get(DeferredSubagentBatchRepository::class),
            deferred: self::getContainer()->get(DeferredToolCompletionRepository::class),
            sources: new class($eventStore) implements RunHistorySourceProviderInterface {
                public function __construct(private SessionRunEventStore $store)
                {
                }

                public function historySource(string $runId): RunHistorySourceDTO
                {
                    return $this->store->historySource($runId);
                }
            },
        );
    }

    private function createStaleCancellationRunStore(string $runId, bool $unresolvedTool): TestActiveRunContext
    {
        $runStore = new TestActiveRunContext();
        $eventCount = \count($this->buildStaleCancellationEvents($runId, $unresolvedTool));
        $runStore->loadRecovered(new RunState(
            runId: $runId,
            status: RunStatus::Cancelling,
            turnNo: 33,
            lastSeq: $eventCount,
            pendingToolCalls: $unresolvedTool ? [self::TOOL_CALL_ID => false] : [self::TOOL_CALL_ID => true],
            activeStepId: self::STEP_ID,
            model: 'test-model'));

        return $runStore;
    }

    /**
     * @param list<array<string, mixed>> $events
     */
    private function countEvents(array $events, string $type, ?string $toolCallId = null, ?string $role = null): int
    {
        $count = 0;
        foreach ($events as $row) {
            if (($row['type'] ?? null) !== $type) {
                continue;
            }
            if (null !== $toolCallId && ($row['payload']['tool_call_id'] ?? null) !== $toolCallId) {
                continue;
            }
            if (null !== $role && ($row['payload']['message_role'] ?? null) !== $role) {
                continue;
            }
            ++$count;
        }

        return $count;
    }

    /**
     * @param list<array<string, mixed>> $slice
     */
    private function countInSlice(array $slice, string $type, ?string $toolCallId = null): int
    {
        return $this->countEvents($slice, $type, $toolCallId);
    }

    /**
     * @return list<AgentMessage>
     */
    private function replayMessages(string $runId): array
    {
        $appConfig = new AppConfig(
            tui: new TuiConfig(theme: 'default'),
            logging: new LoggingConfig(),
            cwd: $this->projectDir,
        );
        $hatfieldSessionStore = new HatfieldSessionStore(
            appConfig: $appConfig,
            entityManager: self::getContainer()->get(EntityManagerInterface::class),
            dispatcher: new EventDispatcher(), lockFactory: new LockFactory(new FlockStore()));
        $lockDir = $this->projectDir.'/.hatfield/locks';
        TestDirectoryIsolation::ensureDirectory($lockDir);
        $eventStore = HistoryEventStoreFactory::create($hatfieldSessionStore, locks: new LockFactory(new FlockStore($lockDir)));

        $events = $eventStore->allFor($runId);
        $replayed = (new RunStateReducer(AttributeSerializerValidatorTestFactory::denormalizer(), new ToolExecutionEndPayloadCodec(AttributeSerializerValidatorTestFactory::serializer()), messageNormalizer: new AgentMessageNormalizer(), assistantMessageFactory: new ReplayAssistantMessageFactory()))->replay(RunState::queued($runId), $events);

        return $replayed->messages;
    }

    private function assertReplayStatus(string $runId, RunStatus $expected): void
    {
        $appConfig = new AppConfig(
            tui: new TuiConfig(theme: 'default'),
            logging: new LoggingConfig(),
            cwd: $this->projectDir,
        );
        $hatfieldSessionStore = new HatfieldSessionStore(
            appConfig: $appConfig,
            entityManager: self::getContainer()->get(EntityManagerInterface::class),
            dispatcher: new EventDispatcher(), lockFactory: new LockFactory(new FlockStore()));
        $lockDir = $this->projectDir.'/.hatfield/locks';
        TestDirectoryIsolation::ensureDirectory($lockDir);
        $eventStore = HistoryEventStoreFactory::create($hatfieldSessionStore, locks: new LockFactory(new FlockStore($lockDir)));

        $events = $eventStore->allFor($runId);
        $replayed = (new RunStateReducer(AttributeSerializerValidatorTestFactory::denormalizer(), new ToolExecutionEndPayloadCodec(AttributeSerializerValidatorTestFactory::serializer()), messageNormalizer: new AgentMessageNormalizer(), assistantMessageFactory: new ReplayAssistantMessageFactory()))->replay(RunState::queued($runId), $events);
        $this->assertSame($expected, $replayed->status);
    }

    /**
     * @param list<string> $lines
     */
    private function assertContiguousSequences(array $lines): void
    {
        $expected = 1;
        foreach ($lines as $line) {
            $payload = json_decode($line, true, 512, \JSON_THROW_ON_ERROR);
            $this->assertSame($expected, $payload['seq']);
            ++$expected;
        }
    }
}
