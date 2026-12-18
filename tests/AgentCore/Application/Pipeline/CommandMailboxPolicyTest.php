<?php

declare(strict_types=1);

namespace Ineersa\AgentCore\Tests\Application\Orchestrator;

use Ineersa\AgentCore\Application\Handler\CoordinationActionValidator;
use Ineersa\AgentCore\Application\Handler\HookDispatcher;
use Ineersa\AgentCore\Application\Handler\RunLockManager;
use Ineersa\AgentCore\Application\Handler\RunTracer;
use Ineersa\AgentCore\Application\Handler\StepDispatcher;
use Ineersa\AgentCore\Application\Handler\ToolBatchCollector;
use Ineersa\AgentCore\Application\Pipeline\AdvanceRunHandler;
use Ineersa\AgentCore\Application\Pipeline\ApplyCommandHandler;
use Ineersa\AgentCore\Application\Pipeline\CommandMailboxPolicy;
use Ineersa\AgentCore\Application\Pipeline\LlmStepResultHandler;
use Ineersa\AgentCore\Application\Pipeline\RunCommit;
use Ineersa\AgentCore\Application\Pipeline\RunMessageProcessor;
use Ineersa\AgentCore\Application\Pipeline\RunOrchestrator;
use Ineersa\AgentCore\Application\Pipeline\StartRunHandler;
use Ineersa\AgentCore\Application\Pipeline\ToolCallExtractor;
use Ineersa\AgentCore\Application\Pipeline\ToolCallResultHandler;
use Ineersa\AgentCore\Application\Replay\LlmInputDigestCodec;
use Ineersa\AgentCore\Contract\CommandConsumptionPolicyInterface;
use Ineersa\AgentCore\Contract\Compaction\PreLlmCompactionGuardInterface;
use Ineersa\AgentCore\Contract\History\HistoryTailDiscardInterface;
use Ineersa\AgentCore\Contract\Tool\ToolLaunchInputStoreInterface;
use Ineersa\AgentCore\Domain\Command\DTO\CommandConsumptionDecisionDTO;
use Ineersa\AgentCore\Domain\Command\PendingCommand;
use Ineersa\AgentCore\Domain\Event\EventFactory;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Domain\Event\RunEventTypeEnum;
use Ineersa\AgentCore\Domain\Message\AdvanceRun;
use Ineersa\AgentCore\Domain\Message\AgentMessage;
use Ineersa\AgentCore\Domain\Message\AgentMessageNormalizer;
use Ineersa\AgentCore\Domain\Message\ApplyCommand;
use Ineersa\AgentCore\Domain\Message\ExecuteLlmStepReference;
use Ineersa\AgentCore\Domain\Message\LlmStepResult;
use Ineersa\AgentCore\Domain\Message\StartRun;
use Ineersa\AgentCore\Domain\Message\StartRunPayload;
use Ineersa\AgentCore\Domain\Run\PendingHumanInputRequestDTO;
use Ineersa\AgentCore\Domain\Run\RunMetadata;
use Ineersa\AgentCore\Domain\Run\RunState;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\AgentCore\Tests\Support\AttributeSerializerValidatorTestFactory;
use Ineersa\AgentCore\Tests\Support\Builder\RunStateBuilder;
use Ineersa\AgentCore\Tests\Support\InMemoryCommandStore;
use Ineersa\AgentCore\Tests\Support\InMemoryEventStore;
use Ineersa\AgentCore\Tests\Support\PlatformCollaborators;
use Ineersa\AgentCore\Tests\Support\TestActiveRunContext;
use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\AgentCore\Tests\Support\TestMessageBus;
use Ineersa\AgentCore\Tests\Support\TestSerializerFactory;
use Ineersa\AgentCore\Tests\Support\TestToolBatchStore;
use Ineersa\AgentCore\Tests\Support\TestTransitionFinalizerFactory;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Messenger\Envelope;

final class CommandMailboxPolicyTest extends TestCase
{
    private string $basePath;

    protected function setUp(): void
    {
        $this->basePath = sys_get_temp_dir().'/agent-core-mailbox-'.uniqid('', true);
        mkdir($this->basePath, recursive: true);
    }

    protected function tearDown(): void
    {
        $this->deleteDirectory($this->basePath);
    }

    public function testTurnStartAppliesSteersFifoAndContinuesWhileAnotherCommandIsDeferred(): void
    {
        $policy = $this->createStub(CommandConsumptionPolicyInterface::class);
        $policy->method('prepare')->willReturnCallback(static fn (RunState $state, PendingCommand $command): ?CommandConsumptionDecisionDTO => 'deferred' === $command->idempotencyKey ? new CommandConsumptionDecisionDTO(defer: true) : null);
        $fixture = $this->createFixture(consumption: $policy);
        $runId = 'run-mailbox-steer-turn-start';

        $fixture->activeRunContext->createNew($runId);
        $fixture->orchestrator->onStartRun($this->startRun($runId));

        // Two distinct steers durably queued before the turn-start boundary snapshot.
        $fixture->orchestrator->onApplyCommand($this->steerCommand($runId, 'steer-1', 'first steer'));
        $fixture->orchestrator->onApplyCommand($this->steerCommand($runId, 'steer-2', 'second steer'));
        $fixture->orchestrator->onApplyCommand($this->steerCommand($runId, 'deferred', 'later steer'));

        $fixture->orchestrator->onAdvanceRun(new AdvanceRun(
            runId: $runId,
            turnNo: 0,
            stepId: 'advance-1',
            attempt: 1,
            idempotencyKey: 'advance-idemp-1',
        ));

        $state = $fixture->activeRunContext->requireLoaded($runId);
        $this->assertNotNull($state);

        $userMessages = array_values(array_filter(
            $state->messages,
            static fn (object $message): bool => $message instanceof AgentMessage
                && 'user' === $message->role,
        ));

        // start_run user + both steers, FIFO queued order.
        $this->assertCount(3, $userMessages);
        $this->assertSame('hello', $userMessages[0]->content[0]['text']);
        $this->assertSame('first steer', $userMessages[1]->content[0]['text']);
        $this->assertSame('second steer', $userMessages[2]->content[0]['text']);

        $events = $fixture->eventStore->allFor($runId);

        $appliedSteerKeys = [];
        foreach ($events as $event) {
            if ('agent_command_applied' !== $event->type) {
                continue;
            }
            if ('steer' !== ($event->payload['kind'] ?? null)) {
                continue;
            }
            $appliedSteerKeys[] = (string) ($event->payload['idempotency_key'] ?? '');
        }

        $this->assertSame(['steer-1', 'steer-2'], $appliedSteerKeys);

        $this->assertSame(['deferred'], array_column($fixture->commandStore->pending($runId), 'idempotencyKey'));

        $llmSteps = array_values(array_filter(
            $fixture->executionBus->messages,
            static function (object $message): bool {
                if ($message instanceof Envelope) {
                    $message = $message->getMessage();
                }

                return $message instanceof ExecuteLlmStepReference;
            },
        ));
        $this->assertCount(1, $llmSteps, 'Turn-start must schedule exactly one LLM continuation for the drained batch.');
    }

    public function testFullMailboxCannotBlockTheAnswerNeededToDrainIt(): void
    {
        $fixture = $this->createFixture(maxPendingCommands: 1);
        $runId = 'full-while-waiting';
        $fixture->activeRunContext->loadRecovered(new RunState($runId, RunStatus::WaitingHuman, pendingHumanInputRequests: [
            PendingHumanInputRequestDTO::modelTurnFromInterruptPayload(['question_id' => 'q']),
        ]));
        $fixture->commandStore->enqueue(new PendingCommand($runId, 'follow_up', 'mail', []));
        $fixture->orchestrator->onApplyCommand(new ApplyCommand($runId, 0, 'answer', 1, 'answer', 'human_response', ['question_id' => 'q', 'answer' => 'yes']));

        $this->assertSame(RunStatus::Running, $fixture->activeRunContext->requireLoaded($runId)->status);
        $this->assertSame(['mail'], $fixture->commandStore->pendingKeys($runId));
    }

    public function testQueueCapRejectsAdditionalFollowUp(): void
    {
        $fixture = $this->createFixture(maxPendingCommands: 1);
        $runId = 'run-mailbox-cap';

        $fixture->activeRunContext->createNew($runId);
        $fixture->orchestrator->onStartRun($this->startRun($runId));

        $fixture->orchestrator->onApplyCommand($this->steerCommand($runId, 'cap-steer-1', 'queued'));
        $fixture->orchestrator->onApplyCommand(new ApplyCommand(
            runId: $runId,
            turnNo: 0,
            stepId: 'follow-up-1',
            attempt: 1,
            idempotencyKey: 'cap-follow-up-1',
            kind: 'follow_up',
            payload: ['message' => [
                'role' => 'user',
                'content' => [['type' => 'text', 'text' => 'follow-up']],
            ]],
        ));

        $rejections = array_values(array_filter(
            $fixture->eventStore->allFor($runId),
            static fn (RunEvent $event): bool => 'agent_command_rejected' === $event->type
                && 'cap-follow-up-1' === ($event->payload['idempotency_key'] ?? null),
        ));

        $this->assertCount(1, $rejections);
        $this->assertStringContainsString('mailbox cap', (string) $rejections[0]->payload['reason']);
    }

    public function testStopBoundaryReturnsShouldContinueTrueWhenFollowUpApplied(): void
    {
        $fixture = $this->createFixture();
        $runId = 'run-stop-boundary-follow-up';

        $fixture->activeRunContext->createNew($runId);
        $fixture->orchestrator->onStartRun($this->startRun($runId));

        $fixture->orchestrator->onAdvanceRun(new AdvanceRun(
            runId: $runId,
            turnNo: 0,
            stepId: 'advance-1',
            attempt: 1,
            idempotencyKey: 'advance-idemp-1',
        ));

        // Queue a follow-up command (stored in command store, pending)
        $fixture->orchestrator->onApplyCommand(new ApplyCommand(
            runId: $runId,
            turnNo: $this->currentTurnNo($fixture, $runId),
            stepId: 'follow-up-1',
            attempt: 1,
            idempotencyKey: 'follow-up-1',
            kind: 'follow_up',
            payload: ['message' => [
                'role' => 'user',
                'content' => [['type' => 'text', 'text' => 'follow me up']],
            ]],
        ));

        // Send LLM result with stop_reason='stop', no tool calls, no error
        // This triggers the stop-boundary path in LlmStepResultHandler
        $fixture->orchestrator->onLlmStepResult(new LlmStepResult(
            runId: $runId,
            turnNo: $this->currentTurnNo($fixture, $runId),
            stepId: 'advance-1',
            attempt: 1,
            idempotencyKey: $fixture->activeRunContext->requireLoaded($runId)?->currentOperation?->idempotencyKey ?? throw new \LogicException('Expected active LLM operation.'),
            assistantMessage: null,
            usage: [],
            stopReason: 'stop',
            error: null,
        ));

        $state = $fixture->activeRunContext->requireLoaded($runId);
        $this->assertNotNull($state);
        // shouldContinue=true keeps the run Running
        $this->assertSame(RunStatus::Running, $state->status);

        $events = $fixture->eventStore->allFor($runId);
        $appliedFollowUp = array_values(array_filter(
            $events,
            static fn (RunEvent $event): bool => 'agent_command_applied' === $event->type
                && 'follow-up-1' === ($event->payload['idempotency_key'] ?? null),
        ));
        $this->assertCount(1, $appliedFollowUp);

        // shouldContinue should have dispatched a follow-up AdvanceRun
        $stopBoundaryAdvances = array_values(array_filter(
            $fixture->commandBus->messages,
            static fn (object $message): bool => $message instanceof AdvanceRun
                && str_starts_with($message->stepId(), 'stop-boundary-follow-up-'),
        ));
        // Exactly one stop-boundary continuation. StartRun also schedules an
        // initial AdvanceRun onto the shared observation bus; ignore that kickoff.
        $this->assertCount(1, $stopBoundaryAdvances);
    }

    public function testStopBoundaryDrainsAllQueuedSteersFifoWithOneAdvanceRun(): void
    {
        $fixture = $this->createFixture();
        $runId = 'run-stop-boundary-steer';

        $fixture->activeRunContext->createNew($runId);
        $fixture->orchestrator->onStartRun($this->startRun($runId));

        $fixture->orchestrator->onAdvanceRun(new AdvanceRun(
            runId: $runId,
            turnNo: 0,
            stepId: 'advance-1',
            attempt: 1,
            idempotencyKey: 'advance-idemp-1',
        ));

        // Two steers queued during the active LLM turn, before stop-boundary snapshot.
        $fixture->orchestrator->onApplyCommand($this->steerCommand($runId, 'stop-steer-1', 'first stop steer'));
        $fixture->orchestrator->onApplyCommand($this->steerCommand($runId, 'stop-steer-2', 'second stop steer'));

        $fixture->orchestrator->onLlmStepResult(new LlmStepResult(
            runId: $runId,
            turnNo: $this->currentTurnNo($fixture, $runId),
            stepId: 'advance-1',
            attempt: 1,
            idempotencyKey: $fixture->activeRunContext->requireLoaded($runId)?->currentOperation?->idempotencyKey ?? throw new \LogicException('Expected active LLM operation.'),
            assistantMessage: null,
            usage: [],
            stopReason: 'stop',
            error: null,
        ));

        $state = $fixture->activeRunContext->requireLoaded($runId);
        $this->assertNotNull($state);
        $this->assertSame(RunStatus::Running, $state->status, 'Run should remain Running after steers at stop boundary');

        $userMessages = array_values(array_filter(
            $state->messages,
            static fn (object $message): bool => $message instanceof AgentMessage
                && 'user' === $message->role,
        ));
        $this->assertCount(3, $userMessages);
        $this->assertSame('first stop steer', $userMessages[1]->content[0]['text']);
        $this->assertSame('second stop steer', $userMessages[2]->content[0]['text']);

        $events = $fixture->eventStore->allFor($runId);
        $appliedSteerKeys = [];
        foreach ($events as $event) {
            if ('agent_command_applied' !== $event->type) {
                continue;
            }
            if ('steer' !== ($event->payload['kind'] ?? null)) {
                continue;
            }
            $appliedSteerKeys[] = (string) ($event->payload['idempotency_key'] ?? '');
        }
        $this->assertSame(['stop-steer-1', 'stop-steer-2'], $appliedSteerKeys);

        $this->assertSame([], $fixture->commandStore->pending($runId));

        $stopBoundaryAdvances = array_values(array_filter(
            $fixture->commandBus->messages,
            static fn (object $message): bool => $message instanceof AdvanceRun
                && str_starts_with($message->stepId(), 'stop-boundary-follow-up-'),
        ));
        // Exactly one stop-boundary continuation for the drained batch.
        // Ignore StartRun's initial AdvanceRun on the shared observation bus.
        $this->assertCount(1, $stopBoundaryAdvances);
    }

    public function testStopBoundaryReturnsFalseWhenNoCommandsPending(): void
    {
        $fixture = $this->createFixture();
        $runId = 'run-stop-boundary-no-commands';

        $fixture->activeRunContext->createNew($runId);
        $fixture->orchestrator->onStartRun($this->startRun($runId));

        $fixture->orchestrator->onAdvanceRun(new AdvanceRun(
            runId: $runId,
            turnNo: 0,
            stepId: 'advance-1',
            attempt: 1,
            idempotencyKey: 'advance-idemp-1',
        ));

        // Send LLM result with stop_reason='stop', no tool calls, no error,
        // and NO pending commands -> shouldContinue=false
        $fixture->orchestrator->onLlmStepResult(new LlmStepResult(
            runId: $runId,
            turnNo: $this->currentTurnNo($fixture, $runId),
            stepId: 'advance-1',
            attempt: 1,
            idempotencyKey: $fixture->activeRunContext->requireLoaded($runId)?->currentOperation?->idempotencyKey ?? throw new \LogicException('Expected active LLM operation.'),
            assistantMessage: null,
            usage: [],
            stopReason: 'stop',
            error: null,
        ));

        $state = $fixture->activeRunContext->requireLoaded($runId);
        $this->assertNotNull($state);
        // shouldContinue=false should complete the run
        $this->assertSame(RunStatus::Completed, $state->status);

        // No stop-boundary follow-up AdvanceRun should have been dispatched.
        // StartRun still schedules its initial AdvanceRun on the shared observation bus.
        $stopBoundaryAdvances = array_values(array_filter(
            $fixture->commandBus->messages,
            static fn (object $message): bool => $message instanceof AdvanceRun
                && str_starts_with($message->stepId(), 'stop-boundary-follow-up-'),
        ));
        $this->assertCount(0, $stopBoundaryAdvances);
    }

    public function testMailboxApplicationJoinsMultipartTextWithNewline(): void
    {
        $commandStore = new InMemoryCommandStore();
        $policy = new CommandMailboxPolicy(
            commandStore: $commandStore,
        );

        $state = new RunState(
            runId: 'run-multipart-text',
            status: RunStatus::Running,
            model: 'test-model');

        $commandStore->enqueue(new PendingCommand(
            runId: 'run-multipart-text',
            kind: 'steer',
            idempotencyKey: 'steer-multipart',
            payload: [
                'message' => [
                    'role' => 'user',
                    'content' => [
                        ['type' => 'text', 'text' => 'first part'],
                        ['type' => 'text', 'text' => 'second part'],
                    ],
                ],
            ],
        ));

        $result = $policy->applyPendingTurnStartCommands($state);

        // Approved semantics: multi-part mailbox text renders as
        // newline-joined text in the canonical agent_command_applied
        // payload, matching the other content-part extraction paths.
        $applied = array_values(array_filter(
            $result->eventSpecs,
            static fn (array $spec): bool => 'agent_command_applied' === $spec['type'],
        ));
        $this->assertCount(1, $applied);
        $this->assertSame("first part\nsecond part", $applied[0]['payload']['text']);

        // The persisted message itself keeps its structured parts.
        $this->assertCount(1, $result->state->messages);
        $this->assertSame('first part', $result->state->messages[0]->content[0]['text']);
        $this->assertSame('second part', $result->state->messages[0]->content[1]['text']);
    }

    public function testMissingAndMalformedMessageEnvelopesAreRejectedWithExactReasons(): void
    {
        $commandStore = new InMemoryCommandStore();
        $policy = new CommandMailboxPolicy($commandStore);
        $runId = 'run-mailbox-envelope';

        $commandStore->enqueue(new PendingCommand(runId: $runId, kind: 'steer', idempotencyKey: 'env-missing'));
        $commandStore->enqueue(new PendingCommand(runId: $runId, kind: 'steer', idempotencyKey: 'env-malformed', payload: ['message' => ['role' => 'user']]));

        $result = $policy->applyPendingTurnStartCommands(RunStateBuilder::queued($runId)->withTurnNo(1)->build());

        $rejected = array_values(array_filter(
            $result->eventSpecs,
            static fn (array $spec): bool => RunEventTypeEnum::AgentCommandRejected->value === $spec['type'],
        ));

        $this->assertCount(2, $rejected, 'Rejection events keep store FIFO order.');
        $this->assertSame('env-missing', $rejected[0]['payload']['idempotency_key']);
        $this->assertSame('Invalid command payload: missing message envelope.', $rejected[0]['payload']['reason']);
        $this->assertSame('env-malformed', $rejected[1]['payload']['idempotency_key']);
        $this->assertSame('Invalid command payload: malformed message envelope.', $rejected[1]['payload']['reason']);
        $this->assertCount(2, $commandStore->pending($runId), 'Preparation must retain commands until canonical acceptance.');
    }

    private function currentTurnNo(CommandMailboxFixture $fixture, string $runId): int
    {
        $state = $fixture->activeRunContext->requireLoaded($runId);
        $this->assertNotNull($state);

        return $state->turnNo;
    }

    private function createFixture(int $maxPendingCommands = 100, ?CommandConsumptionPolicyInterface $consumption = null): CommandMailboxFixture
    {
        $activeRunContext = new TestActiveRunContext();
        $eventStore = new InMemoryEventStore();
        $commandStore = new InMemoryCommandStore();

        $commandBus = new TestMessageBus();
        $executionBus = new TestMessageBus();

        $commandMailboxPolicy = new CommandMailboxPolicy(
            commandStore: $commandStore,
            consumptionPolicies: null === $consumption ? [] : [$consumption],
        );
        $toolBatchCollector = new ToolBatchCollector($batchStore = new TestToolBatchStore());
        $stepDispatcher = new StepDispatcher($commandBus, $executionBus, new TestLogger(), events: new EventDispatcher());

        $runCommit = new RunCommit(
            activeRunContext: $activeRunContext,
            eventStore: $eventStore,
            logger: new NullLogger(),
            finalizer: TestTransitionFinalizerFactory::create(
                $eventStore,
                $stepDispatcher,
                batches: $batchStore,
                commands: $commandStore,
            ),
            hookDispatcher: new HookDispatcher([]),
            tracer: new RunTracer(new NullLogger()),
            actionValidator: new CoordinationActionValidator(),
        );

        $runMessageProcessor = new RunMessageProcessor(
            activeRunContext: $activeRunContext,
            runLockManager: new RunLockManager(new LockFactory(new InMemoryStore())),
            runCommit: $runCommit,
            handlers: [
                new StartRunHandler(
                    eventFactory: new EventFactory(),
                    normalizer: TestSerializerFactory::normalizer(),
                ),
                new ApplyCommandHandler(
                    commandStore: $commandStore,
                    eventFactory: new EventFactory(),
                    messageNormalizer: new AgentMessageNormalizer(),
                    toolBatchCollector: new ToolBatchCollector(new TestToolBatchStore()),
                    logger: new NullLogger(),
                    serializer: AttributeSerializerValidatorTestFactory::denormalizer(),
                    maxPendingCommands: $maxPendingCommands,
                ),
                new AdvanceRunHandler(
                    commandMailboxPolicy: $commandMailboxPolicy,
                    eventFactory: new EventFactory(),
                    tracer: new RunTracer(new NullLogger()),
                    preLlmCompactionGuard: $this->createStub(PreLlmCompactionGuardInterface::class),
                    llmInputDigestCodec: new LlmInputDigestCodec(),
                ),
                new LlmStepResultHandler(
                    commandMailboxPolicy: $commandMailboxPolicy,
                    eventFactory: new EventFactory(),
                    toolCallExtractor: new ToolCallExtractor(),
                    messageNormalizer: new AgentMessageNormalizer(),
                    normalizer: AttributeSerializerValidatorTestFactory::denormalizer(),
                    toolBatchCollector: $toolBatchCollector,
                    toolSetResolver: PlatformCollaborators::toolSetResolver(),
                    toolbox: $this->createStub(ToolboxInterface::class),
                    tracer: new RunTracer(new NullLogger()),
                    launchInputStore: $this->createStub(ToolLaunchInputStoreInterface::class),
                ),
                new ToolCallResultHandler(
                    toolBatchCollector: $toolBatchCollector,
                    eventFactory: new EventFactory(),
                    toolCallExtractor: new ToolCallExtractor(),
                    messageNormalizer: new AgentMessageNormalizer(),
                    serializer: AttributeSerializerValidatorTestFactory::denormalizer(),
                ),
            ],
            commands: $commandStore,
            historyTailDiscard: $this->createStub(HistoryTailDiscardInterface::class),
        );

        $orchestrator = new RunOrchestrator(
            runMessageProcessor: $runMessageProcessor, tracer: new RunTracer(new NullLogger()),
        );

        return new CommandMailboxFixture($orchestrator, $activeRunContext, $eventStore, $commandStore, $commandBus, $executionBus);
    }

    private function startRun(string $runId): StartRun
    {
        return new StartRun(
            runId: $runId,
            turnNo: 0,
            stepId: 'start-1',
            attempt: 1,
            idempotencyKey: 'start-idemp-1',
            payload: new StartRunPayload(
                messages: [new AgentMessage(
                    role: 'user',
                    content: [[
                        'type' => 'text',
                        'text' => 'hello',
                    ]],
                )],
                metadata: new RunMetadata(model: 'test-model'),
            ),
        );
    }

    private function steerCommand(string $runId, string $idempotencyKey, string $text): ApplyCommand
    {
        return new ApplyCommand(
            runId: $runId,
            turnNo: 0,
            stepId: 'steer-'.$idempotencyKey,
            attempt: 1,
            idempotencyKey: $idempotencyKey,
            kind: 'steer',
            payload: [
                'message' => [
                    'role' => 'user',
                    'content' => [[
                        'type' => 'text',
                        'text' => $text,
                    ]],
                ],
            ],
        );
    }

    private function deleteDirectory(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($iterator as $item) {
            if ($item->isDir()) {
                rmdir($item->getPathname());

                continue;
            }

            unlink($item->getPathname());
        }

        rmdir($path);
    }
}

final readonly class CommandMailboxFixture
{
    public function __construct(
        public RunOrchestrator $orchestrator,
        public TestActiveRunContext $activeRunContext,
        public InMemoryEventStore $eventStore,
        public InMemoryCommandStore $commandStore,
        public TestMessageBus $commandBus,
        public TestMessageBus $executionBus,
    ) {
    }
}
