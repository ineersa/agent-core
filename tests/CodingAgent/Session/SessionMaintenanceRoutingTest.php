<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Session;

use Amp\DeferredFuture;
use Amp\TimeoutCancellation;
use Doctrine\ORM\EntityManagerInterface;
use Ineersa\AgentCore\Application\Handler\ExecuteCompactionStepWorker;
use Ineersa\AgentCore\Application\Handler\ExecuteLlmStepWorker;
use Ineersa\AgentCore\Application\Handler\HookDispatcher;
use Ineersa\AgentCore\Application\Handler\RunLockManager;
use Ineersa\AgentCore\Application\Handler\RunTracer;
use Ineersa\AgentCore\Application\Pipeline\ApplyCommandHandler;
use Ineersa\AgentCore\Application\Pipeline\HandlerResult;
use Ineersa\AgentCore\Application\Pipeline\PendingTransitionRecovery;
use Ineersa\AgentCore\Application\Pipeline\RunCommit;
use Ineersa\AgentCore\Application\Pipeline\RunMessageHandler;
use Ineersa\AgentCore\Application\Pipeline\RunMessageProcessor;
use Ineersa\AgentCore\Contract\ActiveRunContextInterface;
use Ineersa\AgentCore\Contract\AgentRunnerInterface;
use Ineersa\AgentCore\Contract\ApplicationDbTransactionInterface;
use Ineersa\AgentCore\Contract\CommandStoreInterface;
use Ineersa\AgentCore\Contract\Compaction\CompactionPrepareResult;
use Ineersa\AgentCore\Contract\Compaction\CompactionServiceInterface;
use Ineersa\AgentCore\Contract\EventStoreInterface;
use Ineersa\AgentCore\Contract\Exception\RunContextNotLoadedException;
use Ineersa\AgentCore\Contract\Extension\HookSubscriberInterface;
use Ineersa\AgentCore\Contract\History\HistorySelectionServiceInterface;
use Ineersa\AgentCore\Contract\History\HistoryTailDiscardInterface;
use Ineersa\AgentCore\Contract\Model\PlatformInterface;
use Ineersa\AgentCore\Contract\Model\RunModelResolverInterface;
use Ineersa\AgentCore\Contract\PreparedTransitionEventStoreInterface;
use Ineersa\AgentCore\Contract\Replay\RunStateRebuilderInterface;
use Ineersa\AgentCore\Contract\RunOperationalStatusReaderInterface;
use Ineersa\AgentCore\Contract\Tool\DeferredToolCompletionRepositoryInterface;
use Ineersa\AgentCore\Contract\Tool\ToolPayloadStoreInterface;
use Ineersa\AgentCore\Domain\Command\CoreCommandKind;
use Ineersa\AgentCore\Domain\Coordination\DispatchCoordinationMessageDTO;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Domain\Extension\AfterTurnCommitHookContext;
use Ineersa\AgentCore\Domain\Message\AbstractAgentBusMessage;
use Ineersa\AgentCore\Domain\Message\AdvanceRun;
use Ineersa\AgentCore\Domain\Message\AgentMessage;
use Ineersa\AgentCore\Domain\Message\ApplyCommand;
use Ineersa\AgentCore\Domain\Message\ApplyShellCommand;
use Ineersa\AgentCore\Domain\Message\CompactionStepResult;
use Ineersa\AgentCore\Domain\Message\CompactRun;
use Ineersa\AgentCore\Domain\Message\ExecuteCompactionStep;
use Ineersa\AgentCore\Domain\Message\ExecuteLlmStep;
use Ineersa\AgentCore\Domain\Message\ExecuteToolCall;
use Ineersa\AgentCore\Domain\Message\LlmStepResult;
use Ineersa\AgentCore\Domain\Message\ToolCallResult;
use Ineersa\AgentCore\Domain\Message\ToolPayloadMessage;
use Ineersa\AgentCore\Domain\Model\ModelInvocationRequest;
use Ineersa\AgentCore\Domain\Model\PlatformInvocationResult;
use Ineersa\AgentCore\Domain\Run\PendingHumanInputRequestDTO;
use Ineersa\AgentCore\Domain\Run\RunState;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\AgentCore\Domain\Tool\DeferredToolCompletionCorrelation;
use Ineersa\AgentCore\Schema\EventPayloadNormalizer;
use Ineersa\AgentCore\Tests\Support\PreparedEventStoreSeeder;
use Ineersa\AgentCore\Tests\Support\SymfonyAiTestMessages;
use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\CodingAgent\Agent\Artifact\AgentArtifactRegistry;
use Ineersa\CodingAgent\Agent\Artifact\AgentChildRunEventStoreFactory;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Completion\DeferredSubagentBatchCompletionDispatcher;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Completion\DeferredSubagentBatchCompletionService;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Launch\DeferredSubagentBatchChildIntentDTO;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Launch\DeferredSubagentBatchIdentityFactory;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Lifecycle\DeferredSubagentBatchLifecycleService;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Lifecycle\DeliverDeferredSubagentBatchLifecycleMessage;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Observation\DeferredSubagentBatchChildTurnHookSubscriber;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Progress\DeferredSubagentBatchProgressDeliveryService;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Deferred\DeferredChildRunEventProjector;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Deferred\DeferredChildRunLifecycleProjectionDTO;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Deferred\DeferredSubagentInterruptionKindEnum;
use Ineersa\CodingAgent\Application\BackgroundCompletion\BackgroundCompletionRunHandler;
use Ineersa\CodingAgent\Application\Message\AttachRun;
use Ineersa\CodingAgent\Application\Message\DTO\DeliverBackgroundCompletionDTO;
use Ineersa\CodingAgent\Application\Message\RepairDeferredChildObligationDTO;
use Ineersa\CodingAgent\Application\Message\RepairDeferredChildrenDTO;
use Ineersa\CodingAgent\Application\Message\RepairSession;
use Ineersa\CodingAgent\Application\Message\SelectHistoryEntry;
use Ineersa\CodingAgent\Application\Pipeline\CompactRunHandler;
use Ineersa\CodingAgent\Application\Pipeline\SessionMaintenanceHandler;
use Ineersa\CodingAgent\Compaction\AutoCompactionHookSubscriber;
use Ineersa\CodingAgent\Compaction\ProviderContextUsageResolver;
use Ineersa\CodingAgent\Config\AppConfig;
use Ineersa\CodingAgent\Config\CompactionConfig;
use Ineersa\CodingAgent\Entity\DeferredSubagentBatchRepository;
use Ineersa\CodingAgent\Entity\DeferredSubagentChildRepository;
use Ineersa\CodingAgent\Extension\ExtensionHookRegistry;
use Ineersa\CodingAgent\Repository\RunRelationshipReaderInterface;
use Ineersa\CodingAgent\Runtime\Messenger\FiberMessageExecutionStrategy;
use Ineersa\CodingAgent\Runtime\Messenger\OwnerRunInitializationMiddleware;
use Ineersa\CodingAgent\Runtime\Process\JsonlProcessAgentSessionClient;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEvent;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventTypeEnum;
use Ineersa\CodingAgent\Session\Bootstrap\SessionBootstrapProducer;
use Ineersa\CodingAgent\Session\Contract\RunSequenceAllocatorInterface;
use Ineersa\CodingAgent\Session\Event\RunEventPublishedEvent;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Session\History\RunPresentationProjectorFactory;
use Ineersa\CodingAgent\Session\Repair\SessionRepairServiceInterface;
use Ineersa\CodingAgent\Session\SessionAgentArtifactPathResolver;
use Ineersa\CodingAgent\Tests\Support\RecordingRuntimeEventSink;
use Ineersa\CodingAgent\Tests\TestCase\PerMethodIsolatedKernelTestCase;
use Ineersa\CodingAgent\Tool\ToolFilterRuntimeConfig;
use Ineersa\CodingAgent\Tool\ToolSurfaceModeEnum;
use Ineersa\Hatfield\ExtensionApi\Compaction\BeforeCompactionHookInterface;
use Ineersa\Hatfield\ExtensionApi\Compaction\BeforeCompactionHookResultDTO;
use Ineersa\Tui\Listener\BackgroundProcessCommandHandler;
use Ineersa\Tui\Runtime\TuiSessionState;
use Ineersa\Tui\Tests\Support\TuiRuntimeContextBuilderTrait;
use Ineersa\Tui\Tests\Support\VirtualTuiHarness;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\SharedLockInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\SendMessageToTransportsEvent;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Exception\UnrecoverableExceptionInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Worker;
use Symfony\Component\Tui\Event\TickEvent;

use function Amp\async;

final class SessionMaintenanceRoutingTest extends PerMethodIsolatedKernelTestCase
{
    use TuiRuntimeContextBuilderTrait;

    /** @var list<object> */
    private array $autoCompactionBusMessages = [];
    private int $afterTurnCount = 0;
    private RecordingRuntimeEventSink $sink;

    protected function setUp(): void
    {
        parent::setUp();
        // The model's tool calls here are read calls, which exist on the direct surface; a cli run with bash has none.
        self::getContainer()->get(ToolFilterRuntimeConfig::class)->surface = ToolSurfaceModeEnum::Direct;
    }

    public function testActiveWorkCompactsAfterCompleteToolBatchBeforeNextModelRequest(): void
    {
        $container = self::getContainer();
        $activeModel = 'openai-codex/gpt-6.1-sol';
        $threshold = $container->get(CompactionConfig::class)->resolveRuntimeSettings($activeModel)->compactAfterTokens;
        $container->get(AppConfig::class)->compaction = new CompactionConfig(compactAfterTokens: $threshold, keepRecentTokens: 10, model: 'llama_cpp_test/test');
        $bus = $container->get('agent.command.bus');
        $ownerTransport = $container->get('messenger.transport.run_control');
        $llmTransport = $container->get('messenger.transport.llm');
        $toolTransport = $container->get('messenger.transport.tool');
        $registry = $container->get(ActiveRunContextInterface::class);
        $store = $container->get(PreparedTransitionEventStoreInterface::class);
        $run = $container->get(HatfieldSessionStore::class)->createSession('active compaction');
        PreparedEventStoreSeeder::append($store, RunEvent::forAppend($run, 0, 'run_started', ['payload' => ['metadata' => ['model' => $activeModel, 'session' => []], 'messages' => [
            ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'OLD_CONTEXT '.str_repeat('Continue this task through multiple tools. ', 60)]]],
        ]]]));
        $requests = [];
        $responses = [
            new PlatformInvocationResult(SymfonyAiTestMessages::assistantWithToolCalls([['id' => 'first-read', 'name' => 'read', 'arguments' => ['path' => './first.txt']]]), usage: ['input_tokens' => $threshold - 1], stopReason: 'tool_call'),
            new PlatformInvocationResult(SymfonyAiTestMessages::assistantWithToolCalls([
                ['id' => 'second-read', 'name' => 'read', 'arguments' => ['path' => './second.txt']],
                ['id' => 'third-read', 'name' => 'read', 'arguments' => ['path' => './third.txt']],
            ]), usage: ['input_tokens' => $threshold], stopReason: 'tool_call'),
            new PlatformInvocationResult(SymfonyAiTestMessages::assistantText('COMPACTED_HISTORY')),
            new PlatformInvocationResult(SymfonyAiTestMessages::assistantText('Work continued.')),
        ];
        $platform = $this->createMock(PlatformInterface::class);
        $platform->expects($this->exactly(4))->method('invoke')->willReturnCallback(static function (ModelInvocationRequest $request) use (&$requests, $responses): PlatformInvocationResult {
            $requests[] = $request;

            return $responses[\count($requests) - 1];
        });
        $container->set(ExecuteLlmStepWorker::class, new ExecuteLlmStepWorker($container->get('agent.command.bus'), $platform, tracer: new RunTracer(new NullLogger()), logger: new NullLogger()));
        $container->set(ExecuteCompactionStepWorker::class, new ExecuteCompactionStepWorker($container->get('agent.command.bus'), $platform, tracer: new RunTracer(new NullLogger()), logger: new NullLogger()));
        $consumeOwner = static function () use ($bus, $ownerTransport): void {
            $sent = $ownerTransport->getSent();
            $bus->dispatch($sent[array_key_last($sent)]->with(new ReceivedStamp('run_control')));
        };
        $consumeLlm = static function () use ($container, $llmTransport): void {
            $sent = $llmTransport->getSent();
            $container->get('agent.execution.bus')->dispatch($sent[array_key_last($sent)]->with(new ReceivedStamp('llm')));
        };
        $resolveTool = function (Envelope $envelope) use ($run): void {
            $tool = $this->executionMessage($envelope);
            $this->assertInstanceOf(ExecuteToolCall::class, $tool);
            $this->completeExecution($envelope, new ToolCallResult(
                $run,
                $tool->turnNo(),
                $tool->stepId(),
                1,
                $tool->idempotencyKey(),
                $tool->toolCallId,
                $tool->orderIndex,
                result: ['content' => [['type' => 'text', 'text' => str_repeat('Collected tool output. ', 30)]]],
            ));
        };
        $bus->dispatch(new AdvanceRun($run, 0, 'first-advance', 1, 'first-advance'));
        $consumeOwner();
        $consumeLlm();
        $consumeOwner();
        $resolveTool($toolTransport->getSent()[0]);
        $consumeOwner();
        $belowThreshold = $llmTransport->getSent()[1]->getMessage();
        $this->assertInstanceOf(ExecuteLlmStep::class, $belowThreshold, 'Below threshold, the next tool cycle must run without compaction.');
        $consumeLlm();
        $consumeOwner();
        $this->assertCount(3, $toolTransport->getSent());
        $secondTool = $this->executionMessage($toolTransport->getSent()[1]);
        $thirdTool = $this->executionMessage($toolTransport->getSent()[2]);
        $this->assertInstanceOf(ExecuteToolCall::class, $secondTool);
        $this->assertInstanceOf(ExecuteToolCall::class, $thirdTool);
        $resolveTool($toolTransport->getSent()[1]);
        // Even an early scheduler delivery cannot compact an unresolved batch.
        $state = $registry->requireLoaded($run);
        $bus->dispatch(new AdvanceRun($run, $state->turnNo, 'early-advance', 1, 'early-advance'));
        $consumeOwner();
        $this->assertCount(2, $llmTransport->getSent());
        $this->assertSame([], $this->autoCompactionBusMessages);
        $resolveTool($toolTransport->getSent()[2]);
        $consumeOwner();
        $sent = $ownerTransport->getSent();
        $compact = $sent[array_key_last($sent)]->getMessage();
        $this->assertInstanceOf(CompactRun::class, $compact);
        $this->assertTrue($compact->continueAfterCompaction);
        $consumeOwner();
        $compactionRequest = $llmTransport->getSent()[2]->getMessage();
        $this->assertInstanceOf(ExecuteCompactionStep::class, $compactionRequest);
        $consumeLlm();
        $consumeOwner();
        $consumeOwner();
        $this->assertSame(RunStatus::Running, $registry->requireLoaded($run)->status);
        $this->assertNotContains('agent_end', array_column($store->allFor($run), 'type'));
        $this->assertNotContains('agent_command_applied', array_column($store->allFor($run), 'type'), 'Continuation must not need another user command.');
        $consumeLlm();
        $this->assertFalse($requests[2]->options->toolsEnabled, 'Only the compaction request disables tools.');
        $this->assertNotFalse($requests[3]->options->toolsEnabled);
        $nextHistory = array_map(static fn ($message): array => $message->toArray(), $requests[3]->input->messages);
        $this->assertStringContainsString('COMPACTED_HISTORY', json_encode($nextHistory, \JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('OLD_CONTEXT', json_encode($nextHistory, \JSON_THROW_ON_ERROR));
        $declared = [];
        $resolved = [];
        foreach ($requests[3]->input->messages as $message) {
            foreach ($message->metadata['tool_calls'] ?? [] as $call) {
                $declared[] = $call['id'];
            }
            if ('tool' === $message->role) {
                $resolved[] = $message->toolCallId;
            }
        }
        $this->assertSame(['second-read', 'third-read'], $declared);
        $this->assertSame($declared, $resolved);
    }

    public function testCancellationAheadOfPostToolCompactionStopsAllFurtherExecution(): void
    {
        $container = self::getContainer();
        $run = $this->completeToolBatchAtCompactionThreshold();
        $registry = $container->get(ActiveRunContextInterface::class);
        $ownerTransport = $container->get('messenger.transport.run_control');
        // The tool result queued AdvanceRun first. Its compaction effect must
        // go behind this cancellation on the same FIFO transport.
        $container->get(AgentRunnerInterface::class)->cancel($run);
        $this->assertInstanceOf(AdvanceRun::class, $this->consumeNextOwnerMessage());
        $tail = \array_slice($ownerTransport->getSent(), -2);
        $this->assertInstanceOf(ApplyCommand::class, $tail[0]->getMessage());
        $this->assertInstanceOf(CompactRun::class, $tail[1]->getMessage());
        $this->assertTrue($tail[1]->getMessage()->continueAfterCompaction);
        $this->assertInstanceOf(ApplyCommand::class, $this->consumeNextOwnerMessage());
        $cancelled = $registry->requireLoaded($run);
        $this->assertSame(RunStatus::Cancelled, $cancelled->status);
        $this->assertInstanceOf(CompactRun::class, $this->consumeNextOwnerMessage());
        $settled = $registry->requireLoaded($run);
        $this->assertSame(RunStatus::Cancelled, $settled->status);
        $this->assertSame($cancelled->lastSeq, $settled->lastSeq);
        $this->assertSame([], iterator_to_array($ownerTransport->get()));
        $this->assertSame([], $container->get('messenger.transport.llm')->getSent(), 'Neither compaction nor another model request may be dispatched.');
        $types = array_column($container->get(EventStoreInterface::class)->allFor($run), 'type');
        $this->assertContains('context_compaction_requested', $types);
        $this->assertSame('agent_end', $types[array_key_last($types)]);
        $this->assertNotContains('context_compaction_started', $types);
    }

    #[DataProvider('hookCompactionContinuationCases')]
    public function testHookReplacementSummaryPreservesLifecycleThroughColdOwnerRecovery(bool $continue): void
    {
        $container = self::getContainer();
        $hook = $this->createMock(BeforeCompactionHookInterface::class);
        $hook->expects($this->once())->method('beforeCompaction')->willReturn(BeforeCompactionHookResultDTO::replaceSummary('HOOK_SUMMARY'));
        $container->get(ExtensionHookRegistry::class)->addBeforeCompactionHook($hook);
        $store = $container->get(PreparedTransitionEventStoreInterface::class);
        if ($continue) {
            $run = $this->completeToolBatchAtCompactionThreshold();
            $this->assertInstanceOf(AdvanceRun::class, $this->consumeNextOwnerMessage());
        } else {
            $container->get(AppConfig::class)->compaction = new CompactionConfig(keepRecentTokens: 10, model: 'llama_cpp_test/test');
            $run = $container->get(HatfieldSessionStore::class)->createSession('hook maintenance');
            $rawMessage = static fn (string $role, string $text): array => ['role' => $role, 'content' => [['type' => 'text', 'text' => $text]]];
            PreparedEventStoreSeeder::appendMany($store, [
                RunEvent::forAppend($run, 0, 'run_started', ['payload' => ['metadata' => ['model' => 'llama_cpp_test/test', 'session' => []], 'messages' => [
                    $rawMessage('user', 'OLD_CONTEXT '.str_repeat('previous conversation ', 60)),
                    $rawMessage('assistant', str_repeat('previous answer ', 60)),
                    $rawMessage('user', 'Recent question'),
                    $rawMessage('assistant', 'Recent answer'),
                ]]]),
                RunEvent::forAppend($run, 0, 'agent_end', ['reason' => 'completed']),
            ]);
            $container->get(AgentRunnerInterface::class)->compact($run);
            $this->assertInstanceOf(ApplyCommand::class, $this->consumeNextOwnerMessage());
        }
        $request = $this->consumeNextOwnerMessage();
        $this->assertInstanceOf(CompactRun::class, $request);
        $this->assertSame($continue, $request->continueAfterCompaction);
        $registry = $container->get(ActiveRunContextInterface::class);
        $warm = $registry->requireLoaded($run);
        $expectedStatus = $continue ? RunStatus::Running : RunStatus::Completed;
        $this->assertSame($expectedStatus, $warm->status);
        $this->assertSame([], $container->get('messenger.transport.llm')->getSent(), 'A hook replacement must bypass the compaction worker.');
        $registry->release($run);
        $cold = $container->get(RunStateRebuilderInterface::class)->rebuildIfStale(RunState::queued($run), $run)->rebuiltState;
        $this->assertNotNull($cold);
        $this->assertSame($expectedStatus, $cold->status);
        $this->assertEquals($warm->messages, $cold->messages);
        if ($continue) {
            // Leave the registry empty: consuming the queued successor must
            // enter the real owner-initialization middleware and replay again.
            $this->assertInstanceOf(AdvanceRun::class, $this->consumeNextOwnerMessage());
            $this->assertSame(RunStatus::Running, $registry->requireLoaded($run)->status);
            $llmTransport = $container->get('messenger.transport.llm');
            $envelopes = iterator_to_array($llmTransport->get());
            $this->assertCount(1, $envelopes);
            $continuation = $envelopes[0]->getMessage();
            $this->assertInstanceOf(ExecuteLlmStep::class, $continuation);
            $platform = $this->createMock(PlatformInterface::class);
            $platform->expects($this->once())->method('invoke')->willReturnCallback(function (ModelInvocationRequest $request): PlatformInvocationResult {
                $history = json_encode(array_map(static fn ($message): array => $message->toArray(), $request->input->messages), \JSON_THROW_ON_ERROR);
                $this->assertStringContainsString('HOOK_SUMMARY', $history);
                $this->assertStringNotContainsString('OLD_CONTEXT', $history);

                return new PlatformInvocationResult(SymfonyAiTestMessages::assistantText('Work continued.'));
            });
            $container->set(ExecuteLlmStepWorker::class, new ExecuteLlmStepWorker($container->get('agent.command.bus'), $platform, tracer: new RunTracer(new NullLogger()), logger: new NullLogger()));
            $container->get('agent.execution.bus')->dispatch($envelopes[0]->with(new ReceivedStamp('llm')));
            $llmTransport->ack($envelopes[0]);
            $this->assertNotContains('agent_command_applied', array_column($store->allFor($run), 'type'), 'Cold continuation must not require another user command.');
        } else {
            $this->assertSame([], iterator_to_array($container->get('messenger.transport.run_control')->get()));
        }
    }

    /** @return iterable<string, array{bool}> */
    public static function hookCompactionContinuationCases(): iterable
    {
        yield 'post-tool continuation' => [true];
        yield 'manual maintenance' => [false];
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testRepairUsesRetainedStatusAfterLostFollowUpWake(bool $selectFirstPrompt): void
    {
        $c = self::getContainer();
        $run = $this->seedSessionOverTheCompactionThreshold('lost wake', 'completed');
        $this->recoverCold($run);
        $maintenance = $c->get(SessionMaintenanceHandler::class);
        if ($selectFirstPrompt) {
            $reply = $maintenance->select(new SelectHistoryEntry($run, 1, 'first'));
            $this->assertSame(RuntimeEventTypeEnum::RunHistoryPositionChanged->value, $reply->type);
        }
        $turn = $c->get(ActiveRunContextInterface::class)->requireLoaded($run)->turnNo;
        $bus = $c->get('agent.command.bus');
        $bus->dispatch(new ApplyCommand($run, $turn, 'follow', 1, 'follow', 'follow_up', ['message' => ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'continue']]]]));
        $this->handleEverythingQueuedForTheOwner($selectFirstPrompt ? AdvanceRun::class : CompactRun::class);
        $owner = $c->get('messenger.transport.run_control');
        $lost = iterator_to_array($owner->get());
        $this->assertCount(1, $lost);
        $this->assertInstanceOf($selectFirstPrompt ? AdvanceRun::class : CompactRun::class, self::coordinationMessageOf($lost[0]));
        $owner->reset();
        $this->recoverCold($run);
        $this->assertSame($selectFirstPrompt ? RunStatus::Completed : RunStatus::Running, $c->get(ActiveRunContextInterface::class)->requireLoaded($run)->status);
        $this->assertSame(1, $maintenance->repair($this->repairCommand($run, true, 'retry'))->activeOperationsRedriven);
        $this->assertInstanceOf(AdvanceRun::class, $this->consumeNextOwnerMessage());
        $this->assertSame([], $c->get(CommandStoreInterface::class)->pending($run));
        if (!$selectFirstPrompt) {
            $this->assertInstanceOf(CompactRun::class, self::coordinationMessageOf(iterator_to_array($owner->get())[0]));
        }
    }

    public function testRepairRestoresOnlyPendingShellAfterSelectingFirstPrompt(): void
    {
        $c = self::getContainer();
        $run = $this->seedSessionOverTheCompactionThreshold('shell after selection', 'completed');
        $this->recoverCold($run);
        $maintenance = $c->get(SessionMaintenanceHandler::class);
        $this->assertSame(RuntimeEventTypeEnum::RunHistoryPositionChanged->value, $maintenance->select(new SelectHistoryEntry($run, 1, 'first'))->type);
        $shell = new ApplyShellCommand($run, 0, 'shell-step', 1, 'shell-key', '!pwd');
        $c->get('agent.command.bus')->dispatch($shell, [new ReceivedStamp('run_control')]);
        $tools = $c->get('messenger.transport.tool');
        $this->assertCount(1, $tools->getSent());
        $expected = $tools->getSent()[0]->getMessage()->reference;
        $this->assertSame('shell', $expected->kind);
        $tools->reset(); // Lose the send before a worker receives it.
        $this->recoverCold($run);
        $state = $c->get(ActiveRunContextInterface::class)->requireLoaded($run);
        $this->assertSame(RunStatus::Completed, $state->status);
        $this->assertSame([$expected->toolCallId => true], $state->pendingShellToolCalls);
        $maintenance->repair($this->repairCommand($run, false, 'preview'));
        $this->assertSame([], $tools->getSent());
        $repair = $this->repairCommand($run, true, 'retry');
        $this->assertSame(1, $maintenance->repair($repair)->activeOperationsRedriven);
        $this->assertNotNull($maintenance->repair($repair)->refusalReason);
        $this->assertCount(1, $tools->getSent());
        $this->assertEquals($expected, $tools->getSent()[0]->getMessage()->reference);
        $this->assertSame([], $c->get('messenger.transport.llm')->getSent());
        $this->assertSame([], $c->get('messenger.transport.run_control')->getSent());
    }

    public function testRepairRedrivesCommittedManualCompactionAfterTerminalEnd(): void
    {
        $c = self::getContainer();
        $state = $this->completedForInterruptedDispatch();
        $run = $state->runId;
        $command = new CompactRun($run, 1, 'compact-test', 1, 'manual-key');
        $result = $c->get(CompactRunHandler::class)->handle($command, $state);
        $this->assertSame('context_compaction_started', $result->events[0]->type);
        PreparedEventStoreSeeder::commitBeforePublication($c, $run, 3, $result->events, $result->postCommitActions);
        $bus = $c->get('agent.command.bus');
        $preview = $this->repairCommand($run, false, 'preview');
        $bus->dispatch($preview, [new ReceivedStamp('run_control')]);
        $this->assertSame($preview->expectedTransition, $c->get(ApplicationDbTransactionInterface::class)->committedTransition($run));
        $bus->dispatch($command, [new ReceivedStamp('run_control')]);
        $llm = $c->get('messenger.transport.llm');
        $this->assertSame([], $llm->getSent());
        $redrive = new Envelope($this->repairCommand($run, true, 'retry'), [new ReceivedStamp('run_control')]);
        $events = $c->get('event_dispatcher');
        $fail = static function (SendMessageToTransportsEvent $event): void {
            if ($event->getEnvelope()->getMessage() instanceof ExecuteCompactionStep) {
                throw new \RuntimeException('Compaction transport unavailable.');
            }
        };
        $events->addListener(SendMessageToTransportsEvent::class, $fail);
        try {
            $this->assertSame(1, $bus->dispatch($redrive)->last(HandledStamp::class)->getResult()->activeOperationsRedriven);
        } finally {
            $events->removeListener(SendMessageToTransportsEvent::class, $fail);
        }
        $this->assertNotNull($bus->dispatch($redrive)->last(HandledStamp::class)->getResult()->refusalReason);
        $this->assertSame([], $llm->getSent());
        $bus->dispatch($this->repairCommand($run, true, 'fresh'), [new ReceivedStamp('run_control')]);
        $this->assertCount(1, $llm->getSent());
        $this->assertEquals($result->effects[0], $llm->getSent()[0]->getMessage());
        $this->assertSame(4, $c->get(PreparedTransitionEventStoreInterface::class)->latestSequenceFor($run));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testRepairAdvancesTerminalMailboxAfterLostWakeOnlyOnce(bool $background): void
    {
        $c = self::getContainer();
        $state = $this->completedForInterruptedDispatch();
        $run = $state->runId;
        if ($background) {
            $command = new DeliverBackgroundCompletionDTO($run, 'lost-wake', 'background result', origin: ['kind' => 'bash', 'process_id' => 71]);
            $result = $c->get(BackgroundCompletionRunHandler::class)->handle($command, $state);
        } else {
            $command = new ApplyCommand($run, 1, 'follow', 1, 'lost-wake', 'follow_up', ['message' => ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'continue']]]]);
            $result = $c->get(ApplyCommandHandler::class)->handle($command, $state);
        }
        PreparedEventStoreSeeder::commitBeforePublication($c, $run, 3, $result->events, $result->postCommitActions);
        $bus = $c->get('agent.command.bus');
        $owner = $c->get('messenger.transport.run_control');
        $bus->dispatch($command, [new ReceivedStamp('run_control')]);
        $bus->dispatch($this->repairCommand($run, false, 'preview'), [new ReceivedStamp('run_control')]);
        $this->assertSame([], $owner->getSent());
        $repair = $this->repairCommand($run, true, 'retry');
        $bus->dispatch($repair, [new ReceivedStamp('run_control')]);
        $this->assertCount(1, $owner->getSent());
        $wake = $owner->getSent()[0]->getMessage();
        $this->assertInstanceOf(AdvanceRun::class, $wake);
        $bus->dispatch($this->repairCommand($run, true, 'repeat'), [new ReceivedStamp('run_control')]);
        $this->assertEquals($wake, $owner->getSent()[1]->getMessage());
        foreach ([$wake, $owner->getSent()[1]->getMessage(), $result->postCommitActions[array_key_last($result->postCommitActions)]->message] as $advance) {
            $bus->dispatch($advance, [new ReceivedStamp('run_control')]);
        }
        $this->assertSame([], $c->get(CommandStoreInterface::class)->pending($run));
        // The old mailbox repair must not resend the new turn's live invocation.
        $stale = $bus->dispatch($repair, [new ReceivedStamp('run_control')])->last(HandledStamp::class)->getResult();
        $this->assertNotNull($stale->refusalReason);
        $this->assertCount(1, $c->get('messenger.transport.llm')->getSent());
        $this->assertCount(1, array_filter($c->get(PreparedTransitionEventStoreInterface::class)->allFor($run), static fn ($event) => 'agent_command_applied' === $event->type));
    }

    public function testManualCompactionAfterCancelledToolRecoversColdOwnerAndReplacesCanonicalHistory(): void
    {
        $container = self::getContainer();
        $container->get(AppConfig::class)->compaction = new CompactionConfig(autoEnabled: false, keepRecentTokens: 10, model: 'llama_cpp_test/test');
        $bus = $container->get('agent.command.bus');
        $ownerTransport = $container->get('messenger.transport.run_control');
        $llmTransport = $container->get('messenger.transport.llm');
        $toolTransport = $container->get('messenger.transport.tool');
        $run = $container->get(HatfieldSessionStore::class)->createSession('cancelled maintenance');
        $store = $container->get(PreparedTransitionEventStoreInterface::class);
        $registry = $container->get(ActiveRunContextInterface::class);
        $rawMessage = static fn (string $role, string $text): array => ['role' => $role, 'content' => [['type' => 'text', 'text' => $text]]];
        PreparedEventStoreSeeder::appendMany($store, [
            RunEvent::forAppend($run, 0, 'run_started', ['payload' => ['metadata' => ['model' => 'llama_cpp_test/test', 'session' => []], 'messages' => [
                $rawMessage('user', 'OLD_CONTEXT '.str_repeat('previous conversation ', 60)),
                $rawMessage('assistant', str_repeat('previous answer ', 60)),
                $rawMessage('user', 'Read the recent file.'),
            ]]]),
            RunEvent::forAppend($run, 1, 'turn_advanced', ['turn_no' => 1, 'step_id' => 'old-step', 'operation_attempt' => 1, 'operation_idempotency_key' => 'old-key']),
        ]);
        $toolRequest = new LlmStepResult($run, 1, 'old-step', 1, 'old-key',
            assistantMessage: SymfonyAiTestMessages::assistantWithToolCalls([['id' => 'cancelled-read', 'name' => 'read', 'arguments' => ['path' => './recent.txt']]]),
            stopReason: 'tool_call',
        );
        $bus->dispatch($bus->dispatch($toolRequest)->with(new ReceivedStamp('run_control')));
        $this->assertCount(1, $toolTransport->getSent());
        $toolEnvelope = $toolTransport->getSent()[0];
        $tool = $this->executionMessage($toolEnvelope);
        $this->assertInstanceOf(ExecuteToolCall::class, $tool);
        $cancel = new ApplyCommand($run, 1, 'cancel', 1, 'cancel-key', CoreCommandKind::Cancel);
        $bus->dispatch($bus->dispatch($cancel)->with(new ReceivedStamp('run_control')));
        $this->assertSame(RunStatus::Cancelling, $registry->requireLoaded($run)->status);
        // Resolve the cancelled worker without executing its read or starting another turn.
        $this->completeExecution($toolEnvelope, new ToolCallResult(
            $run,
            1,
            $tool->stepId(),
            1,
            $tool->idempotencyKey(),
            $tool->toolCallId,
            0,
            result: ['content' => [['type' => 'text', 'text' => 'Tool call cancelled.']], 'details' => ['cancelled' => true]],
            isError: true,
        ));
        $cancelled = $registry->requireLoaded($run);
        $this->assertSame(RunStatus::Cancelled, $cancelled->status);
        $this->assertNull($cancelled->currentOperation);
        $checkpoint = $store->latestSequenceFor($run);
        $archiveBefore = $store->allFor($run);
        $ownerTransport->reset();
        $toolTransport->reset();
        $llmTransport->reset();
        $registry->release($run);

        $platform = $this->createMock(PlatformInterface::class);
        $platform->expects($this->once())->method('invoke')->with($this->callback(static fn (ModelInvocationRequest $request): bool => !$request->options->toolsEnabled && !$request->options->streamObserverEnabled && $run === $request->input->runId))
            ->willReturn(new PlatformInvocationResult(SymfonyAiTestMessages::assistantText('COMPACTED_HISTORY')));
        $container->set(ExecuteCompactionStepWorker::class, new ExecuteCompactionStepWorker($container->get('agent.command.bus'), $platform, tracer: new RunTracer(new NullLogger()), logger: new NullLogger()));

        $compact = new ApplyCommand($run, 1, 'manual-compact', 1, 'manual-compact-key', CoreCommandKind::Compact);
        $queued = $bus->dispatch($compact);
        $this->assertSame($checkpoint, $store->latestSequenceFor($run));
        $bus->dispatch($queued->with(new ReceivedStamp('run_control')));
        $sent = $ownerTransport->getSent();
        $this->assertCount(2, $sent);
        $request = $sent[1]->getMessage();
        $this->assertInstanceOf(CompactRun::class, $request);
        $this->assertFalse($request->continueAfterCompaction);
        $this->assertSame('manual', $request->trigger);
        $this->assertSame(RunStatus::Cancelled, $registry->requireLoaded($run)->status);
        $bus->dispatch($sent[1]->with(new ReceivedStamp('run_control')));
        $this->assertSame(RunStatus::Compacting, $registry->requireLoaded($run)->status);
        $this->assertCount(1, $llmTransport->getSent());
        $workerEnvelope = $llmTransport->getSent()[0];
        $reference = $workerEnvelope->getMessage();
        $this->assertInstanceOf(ExecuteCompactionStep::class, $reference);
        $this->assertSame($run, $reference->runId());
        $container->get('agent.execution.bus')->dispatch($workerEnvelope->with(new ReceivedStamp('llm')));
        $sent = $ownerTransport->getSent();
        $this->assertCount(3, $sent);
        $notification = $sent[2]->getMessage();
        $this->assertInstanceOf(CompactionStepResult::class, $notification);
        $bus->dispatch($sent[2]->with(new ReceivedStamp('run_control')));

        $completed = $registry->requireLoaded($run);
        $this->assertSame(RunStatus::Completed, $completed->status);
        $this->assertSame(1, $completed->turnNo);
        $this->assertNull($completed->currentOperation);
        $this->assertSame([], $toolTransport->getSent());
        $this->assertSame([], array_values(array_filter($ownerTransport->getSent(), static fn ($envelope): bool => ($message = $envelope->getMessage()) instanceof CompactRun ? 'auto' === $message->trigger : ($message instanceof DispatchCoordinationMessageDTO && $message->message instanceof CompactRun && 'auto' === $message->message->trigger))));
        $archiveAfter = $store->allFor($run);
        $this->assertEquals($archiveBefore, \array_slice($archiveAfter, 0, \count($archiveBefore)));
        $this->assertSame(['agent_command_applied', 'context_compaction_started', 'context_compacted'], array_column(\array_slice($archiveAfter, \count($archiveBefore)), 'type'));
        $compactedEvent = $archiveAfter[array_key_last($archiveAfter)];
        $this->assertStringContainsString('COMPACTED_HISTORY', json_encode($compactedEvent->payload['messages'], \JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('OLD_CONTEXT', json_encode($compactedEvent->payload['messages'], \JSON_THROW_ON_ERROR));
        $this->assertEquals(array_map(static fn ($message): array => $message->toArray(), $completed->messages), $compactedEvent->payload['messages']);
        $replay = $container->get(RunStateRebuilderInterface::class)->rebuildIfStale(RunState::queued($run), $run)->rebuiltState;
        $this->assertEquals($completed->messages, $replay->messages);
        $this->assertSame($completed->status, $replay->status);
        $this->assertSame($completed->lastSeq, $replay->lastSeq);
        // Repeating the completed worker result must not revive old work.
        $container->get('cache.app')->clear();
        $registry->release($run);
        $bus->dispatch($sent[2]->with(new ReceivedStamp('run_control')));
        $this->assertSame($completed->lastSeq, $store->latestSequenceFor($run));
        $this->assertCount(3, $ownerTransport->getSent(), 'Manual compaction must not dispatch AdvanceRun.');
        $this->assertCount(1, $llmTransport->getSent());
        $this->assertSame([], $toolTransport->getSent());
    }

    /** An upgrade abandons the `agent` queue of an older release, together with a launch no worker had taken. */
    public function testRepairRedrivesASubagentLaunchLeftInAQueueNobodyReads(): void
    {
        $container = self::getContainer();
        $run = $container->get(HatfieldSessionStore::class)->createSession('abandoned launch');
        PreparedEventStoreSeeder::appendMany($container->get(PreparedTransitionEventStoreInterface::class), [
            RunEvent::forAppend($run, 0, 'run_started', ['payload' => ['metadata' => ['model' => 'llama_cpp_test/test', 'session' => []], 'messages' => [
                ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'Delegate this task.']]],
            ]]]),
            RunEvent::forAppend($run, 1, 'turn_advanced', ['turn_no' => 1, 'step_id' => 'parent-step', 'operation_attempt' => 1, 'operation_idempotency_key' => 'parent-key']),
        ]);
        $bus = $container->get('agent.command.bus');
        $bus->dispatch(new LlmStepResult($run, 1, 'parent-step', 1, 'parent-key', assistantMessage: SymfonyAiTestMessages::assistantWithToolCalls([['id' => 'launch', 'name' => 'subagent', 'arguments' => ['agent' => 'scout', 'task' => 'Look around.']]]), model: 'llama_cpp_test/test', stopReason: 'tool_call', toolsRef: 'default'));
        $this->assertInstanceOf(LlmStepResult::class, $this->consumeNextOwnerMessage());
        $tools = $container->get('messenger.transport.tool');
        $abandoned = $this->executionMessage(iterator_to_array($tools->get())[0]);
        $tools->reset();
        $this->recoverCold($run);
        $this->assertSame([], iterator_to_array($tools->get()), 'Reopening alone does not find the launch.');

        $this->assertSame(1, $container->get(SessionMaintenanceHandler::class)->repair($this->repairCommand($run, true, 'abandoned-launch'))->activeOperationsRedriven);

        $queued = iterator_to_array($tools->get());
        $this->assertCount(1, $queued);
        $this->assertEquals($abandoned, $this->executionMessage($queued[0]));
    }

    #[DataProvider('deferredRepairCases')]
    public function testRepairCancelsExistingDeferredChildrenAfterOwnerRestart(int $children, bool $completedSibling, bool $completedOrdinaryTool = false): void
    {
        [$run, $batchId, $childIds] = $this->seedDeferredRepair($children, $completedSibling, $completedOrdinaryTool);
        $container = self::getContainer();
        $bus = $container->get('agent.command.bus');
        $llm = $container->get('messenger.transport.llm');
        $tools = $container->get('messenger.transport.tool');
        $registry = $container->get(ActiveRunContextInterface::class);
        $store = $container->get(EventStoreInterface::class);
        if (2 === $children && !$completedSibling) {
            // The first child is idle: cancellation finishes and evicts it synchronously.
            PreparedEventStoreSeeder::append($store, RunEvent::forAppend($childIds[0], 1, 'llm_step_completed', ['step_id' => 'child-step-0']));
        }
        $before = [];
        foreach ([$run, ...$childIds] as $id) {
            $before[$id] = $store->allFor($id);
            $registry->release($id);
        }
        $keys = array_map($container->get(DeferredSubagentChildRepository::class)->findProviderCacheKey(...), $childIds);
        $this->assertCount(0, $llm->getSent());
        $preview = $bus->dispatch($this->repairCommand($run, false, 'deferred-preview'));
        $bus->dispatch($preview->with(new ReceivedStamp('run_control')));
        $this->assertCount(0, $llm->getSent());
        $this->assertCount($children + ($completedOrdinaryTool ? 1 : 0), $tools->getSent(), 'Preview must not requeue the parent subagent invocation.');
        foreach ($before as $id => $events) {
            $this->assertEquals($events, $store->allFor((string) $id));
            $registry->release((string) $id);
        }
        $apply = $bus->dispatch($this->repairCommand($run, true, 'deferred-apply'));
        $handled = $bus->dispatch($apply->with(new ReceivedStamp('run_control')));
        $result = $handled->last(HandledStamp::class)->getResult();
        $expected = $completedSibling ? [$childIds[0]] : $childIds;
        $this->assertCount(0, $llm->getSent(), 'Repair must cancel unfinished children without retrying their provider requests.');
        $this->assertSame($completedSibling ? 'Deferred child result delivery requested.' : 'Deferred children cancelled by session repair.', $result->message);
        $this->assertNull($result->refusalReason);
        $this->assertCount($children + ($completedOrdinaryTool ? 1 : 0), $tools->getSent(), 'Do not launch or requeue another child.');
        foreach ($expected as $childId) {
            $this->assertSame(RunStatus::Cancelled, $container->get(RunOperationalStatusReaderInterface::class)->findOperationalStatus($childId)->status);
            $cold = $container->get(RunStateRebuilderInterface::class)->rebuildIfStale(RunState::queued($childId), $childId)->rebuiltState;
            $this->assertSame(RunStatus::Cancelled, $cold->status, 'Cancellation must survive owner recreation.');
            $this->assertNull($cold->currentOperation);
        }
        $rows = array_map($container->get(DeferredSubagentChildRepository::class)->findByChildRunId(...), $childIds);
        $this->assertSame($childIds, array_column($rows, 'childRunId'));
        $this->assertSame($keys, array_map($container->get(DeferredSubagentChildRepository::class)->findProviderCacheKey(...), $childIds));
        foreach ($before as $id => $events) {
            $after = $store->allFor((string) $id);
            $this->assertEquals($events, \array_slice($after, 0, \count($events)), 'Repair must preserve all prior canonical events.');
            if (!\in_array((string) $id, $expected, true)) {
                $this->assertEquals($events, $after, 'Parent and completed sibling histories must remain unchanged.');
            }
        }
    }

    public function testManualRepairCannotCancelChildReboundBeforeRelease(): void
    {
        [$run, $batch, [$child]] = $this->seedDeferredRepair(1);
        $c = self::getContainer();
        $store = $c->get(PreparedTransitionEventStoreInterface::class);
        $before = $store->allFor($child);
        $next = (new DeferredSubagentBatchIdentityFactory())->batchLifecycleId($run, 'resume');
        $c->get(RunLockManager::class)->synchronized($run, static function () use ($c, $run, $batch, $child, $next): void {
            $state = $c->get(ActiveRunContextInterface::class)->requireLoaded($run);
            $cancel = new RepairDeferredChildObligationDTO($batch, 1, $child);
            $c->get(RunCommit::class)->commit($state, $state, [], dispatchAfterTurnHooks: false, postCommitActions: [new RepairDeferredChildrenDTO($run, 'stale', [$cancel])]);

            // Resume reuses the run and artifact while the old batch header survives.
            $row = $c->get(DeferredSubagentChildRepository::class)->findByChildRunId($child);
            $intent = new DeferredSubagentBatchChildIntentDTO($child, $row->artifactId, 'scout', 'New work.', 'llama_cpp_test/test', 'medium');
            $batches = $c->get(DeferredSubagentBatchRepository::class);
            $batches->reserveBatch($next, $run, 2, 'resume', 0, Clock::get()->now()->modify('+1 hour'), $intent);
            $batches->applyLaunchSuccessState($next, Clock::get()->now());
        });
        $this->assertSame($next, $c->get(DeferredSubagentChildRepository::class)->findByChildRunId($child)->batchLifecycleId);
        $this->assertEquals($before, $store->allFor($child));
    }

    public function testInterruptedChildRepairRetriesOnlyRemainingChildren(): void
    {
        [$run, , $ids] = $this->seedDeferredRepair(3, true);
        $container = self::getContainer();
        $store = $container->get(PreparedTransitionEventStoreInterface::class);
        $completed = $store->allFor($ids[1]);
        $bus = $container->get('agent.command.bus');
        $events = $container->get('event_dispatcher');
        $stop = static function (RunEventPublishedEvent $published) use ($ids): void {
            if ($ids[0] === $published->event->runId && 'agent_end' === $published->event->type) {
                throw new \RuntimeException('Interrupted after first cancellation.');
            }
        };
        $original = $bus->dispatch($this->repairCommand($run, true, 'partial'))->with(new ReceivedStamp('run_control'));
        $events->addListener(RunEventPublishedEvent::class, $stop);
        try {
            $bus->dispatch($original);
            $this->fail('First cancellation should interrupt the manual operation.');
        } catch (HandlerFailedException $error) {
            $this->assertInstanceOf(UnrecoverableExceptionInterface::class, $error->getPrevious());
            $this->assertStringContainsString('Interrupted after first cancellation.', $error->getMessage());
        } finally {
            $events->removeListener(RunEventPublishedEvent::class, $stop);
        }
        $first = $store->allFor($ids[0]);
        $this->assertSame('cancelled', $first[array_key_last($first)]->payload['reason']);
        $this->assertSame(2, $store->latestSequenceFor($ids[2]));
        $this->assertNull($store->verifiedPendingTransition($run));
        $stale = $bus->dispatch($original)->last(HandledStamp::class)->getResult();
        $this->assertSame(2, $store->latestSequenceFor($ids[2]), 'An unacked repair cannot resume the child plan.');
        $this->assertNotNull($stale->refusalReason);
        $bus->dispatch($this->repairCommand($run, true, 'explicit-retry'), [new ReceivedStamp('run_control')]);
        $this->assertEquals($first, $store->allFor($ids[0]));
        $this->assertEquals($completed, $store->allFor($ids[1]));
        $last = $store->allFor($ids[2]);
        $this->assertSame('cancelled', $last[array_key_last($last)]->payload['reason']);
        $this->assertCount(3, $container->get('messenger.transport.tool')->getSent());
        $this->assertSame([], $container->get('messenger.transport.llm')->getSent());
    }

    #[DataProvider('settledChildRepairCases')]
    public function testRepairReconcilesSettledChildWithoutReopeningParent(string $parentReason, bool $childEnded, ?string $contention = null): void
    {
        $c = self::getContainer();
        $run = $c->get(HatfieldSessionStore::class)->createSession('settled child repair');
        $store = $c->get(PreparedTransitionEventStoreInterface::class);
        PreparedEventStoreSeeder::appendMany($store, [
            RunEvent::forAppend($run, 0, 'run_started', ['payload' => ['metadata' => ['model' => 'llama_cpp_test/test', 'session' => []], 'messages' => []]]),
            RunEvent::forAppend($run, 0, 'agent_end', ['reason' => $parentReason]),
        ]);
        $factory = new DeferredSubagentBatchIdentityFactory();
        // A child recorded by the removed fork tool is repaired and listed as a plain agent child.
        $batchId = $factory->batchLifecycleId($run, 'old-fork');
        $identity = $factory->childIdentity($run, 'old-fork');
        $child = $identity['childRunId'];
        $c->get(AgentArtifactRegistry::class)->create($run, $identity['artifactId'], $child, 'fork');
        $batches = $c->get(DeferredSubagentBatchRepository::class);
        $children = $c->get(DeferredSubagentChildRepository::class);
        $batches->reserveBatch($batchId, $run, 0, 'old-fork', 0, new \DateTimeImmutable('+1 hour'), new DeferredSubagentBatchChildIntentDTO($child, $identity['artifactId'], 'fork', 'STALE_FORK', 'llama_cpp_test/test', 'medium'));
        $batches->applyLaunchSuccessState($batchId, new \DateTimeImmutable());
        $batches->markBackgrounded($batchId, new \DateTimeImmutable());
        PreparedEventStoreSeeder::appendMany($store, [
            RunEvent::forAppend($child, 0, 'run_started', ['payload' => ['metadata' => ['model' => 'llama_cpp_test/test', 'session' => ['kind' => 'agent_child', 'child_kind' => 'fork', 'parent_run_id' => $run, 'artifact_id' => $identity['artifactId']]], 'messages' => []]]),
            RunEvent::forAppend($child, 0, 'agent_command_applied', ['kind' => 'cancel', 'idempotency_key' => 'cancel-old', 'options' => []]),
        ]);
        $cursor = 1; // The stored projection predates the canonical cancel command.
        $batches->applyBatchChildLifecycleProjection($batchId, new DeferredChildRunLifecycleProjectionDTO(RunStatus::Running, 0, $cursor, 'llama_cpp_test/test', 'medium'), $children->findByChildRunId($child)->projectionVersion, $batches->findByLifecycleId($batchId)->projectionVersion);
        $batches->claimInterruption($batchId, DeferredSubagentInterruptionKindEnum::ParentCancelled);
        $batches->markTerminalCompletionEnqueued($batchId, new \DateTimeImmutable(), $batches->findByLifecycleId($batchId)->projectionVersion);
        $foreignBatch = $factory->batchLifecycleId('other-owner', 'old-fork');
        $foreignChild = $factory->childIdentity('other-owner', 'old-fork');
        $batches->reserveBatch($foreignBatch, 'other-owner', 0, 'old-fork', 0, new \DateTimeImmutable('+1 hour'), new DeferredSubagentBatchChildIntentDTO($foreignChild['childRunId'], $foreignChild['artifactId'], 'fork', 'FOREIGN_FORK', 'llama_cpp_test/test', 'medium'));
        $batches->applyLaunchSuccessState($foreignBatch, new \DateTimeImmutable());
        $batches->markTerminalCompletionEnqueued($foreignBatch, new \DateTimeImmutable(), $batches->findByLifecycleId($foreignBatch)->projectionVersion);
        if ($childEnded) {
            PreparedEventStoreSeeder::append($store, RunEvent::forAppend($child, 0, 'agent_end', ['reason' => 'cancelled']));
        }
        $beforeChild = $store->allFor($child);
        $beforeParent = $store->allFor($run);
        $marker = $batches->findByLifecycleId($batchId)->terminalCompletionEnqueuedAt;
        $harness = new VirtualTuiHarness(columns: 100, rows: 20, sessionId: $run);
        $state = new TuiSessionState($run);
        $state->sessionReady = true;
        // Fresh native adapters avoid elapsed-time polling in this deterministic
        // test while sharing the catalog's observed child identity across repair.
        $render = function () use ($c, $harness, $state): string {
            $context = $this->buildTuiContext()->withTui($harness->tui())->withScreen($harness->screen())->withState($state)->withClient($c->get(JsonlProcessAgentSessionClient::class))->withSessionStore($c->get(HatfieldSessionStore::class))->build();
            new BackgroundProcessCommandHandler($context, new TestLogger());
            $context->ticks->dispatch(new TickEvent());

            return $harness->plainScreenText();
        };
        $this->assertFalse($c->get(EntityManagerInterface::class)->getConnection()->fetchOne('SELECT status FROM run_operational_state WHERE run_id = ?', [$child]), 'No operational status may mask the lifecycle projection.');
        $this->assertMatchesRegularExpression('/agent \[running\] [a-z]+-[0-9]{4} fork/', $render());
        $bus = $c->get('agent.command.bus');
        $preview = $bus->dispatch($this->repairCommand($run, false, 'settled-preview'));
        $previewResult = $bus->dispatch($preview->with(new ReceivedStamp('run_control')))->last(HandledStamp::class)->getResult();
        $this->assertSame('Deferred child lifecycle projections would be reconciled.', $previewResult->message);
        $this->assertSame(0, $previewResult->activeOperationsRedriven);
        $this->assertSame($cursor, $children->findByChildRunId($child)->childEventCursor, 'Preview must not reconcile projections.');
        $this->assertNull($children->findByChildRunId($child)->terminalStatus);
        $version = null;
        foreach (['settled-apply', 'settled-repeat'] as $id) {
            $command = $bus->dispatch($this->repairCommand($run, true, $id));
            if ('settled-apply' === $id && null !== $contention) {
                $this->consumeContendedRepair($command, $child, 'refuse' === $contention);
                $stale = $bus->dispatch($command->with(new ReceivedStamp('run_control')))->last(HandledStamp::class)->getResult();
                $this->assertNotNull($stale->refusalReason);
                $command = $bus->dispatch($this->repairCommand($run, true, 'explicit-retry'));
            }
            $handled = $bus->dispatch($command->with(new ReceivedStamp('run_control')));
            $result = $handled->last(HandledStamp::class)->getResult();
            $this->assertNull($result->refusalReason);
            $alreadyReconciled = $childEnded && ('settled-repeat' === $id || 'release' === $contention);
            $this->assertSame($alreadyReconciled ? 0 : 1, $result->activeOperationsRedriven);
            $row = $children->findByChildRunId($child);
            $this->assertSame($childEnded ? 'cancelled' : null, $row->terminalStatus);
            $this->assertSame($childEnded ? RunStatus::Cancelled : RunStatus::Cancelling, $row->childLifecycleProjection->childStatus);
            $this->assertEquals($marker, $batches->findByLifecycleId($batchId)->terminalCompletionEnqueuedAt);
            $this->assertEquals($beforeChild, $store->allFor($child), 'Projection reconciliation must not cancel or rerun the child.');
            $this->assertEquals($beforeParent, $store->allFor($run), 'The settled parent must not receive another handoff.');
            $this->assertSame($childEnded ? [] : [$batchId], array_column($batches->findSettledHeadersWithUnfinishedChildren($run), 'lifecycleId'));
            $this->assertCount($childEnded ? 0 : 1, $batches->findOwnedChildStatuses($run));
            if (null !== $version) {
                $this->assertSame($version, $row->projectionVersion, 'Repeated repair must not rewrite an unchanged child projection.');
            }
            $version = $row->projectionVersion;
            if ($childEnded) {
                $this->assertStringNotContainsString('STALE_FORK', $render());
            } else {
                $this->assertMatchesRegularExpression('/agent \[cancelling\] [a-z]+-[0-9]{4} fork/', $render());
            }
        }
        $this->assertSame([], $c->get('messenger.transport.llm')->getSent());
        $this->assertSame([], $c->get('messenger.transport.tool')->getSent());
        $this->assertSame(0, $children->findByChildRunId($foreignChild['childRunId'])->childEventCursor, 'Another owner must not be reconciled.');
        foreach ($c->get('messenger.transport.run_control')->getSent() as $envelope) {
            $this->assertNotInstanceOf(DeliverDeferredSubagentBatchLifecycleMessage::class, $envelope->getMessage());
        }
        if (!$childEnded) {
            PreparedEventStoreSeeder::append($store, RunEvent::forAppend($child, 0, 'agent_end', ['reason' => 'cancelled']));
            $last = $bus->dispatch($this->repairCommand($run, true, 'settled-final'));
            $bus->dispatch($last->with(new ReceivedStamp('run_control')));
            $this->assertSame('cancelled', $children->findByChildRunId($child)->terminalStatus);
            $this->assertStringNotContainsString('STALE_FORK', $render());
        }
    }

    public static function settledChildRepairCases(): iterable
    {
        yield 'cancelled parent, terminal child' => ['cancelled', true];
        yield 'idle parent, pending cancellation' => ['completed', false];
        yield 'worker progresses during child lock contention' => ['completed', true, 'release'];
        yield 'refused child lock requires explicit repair retry' => ['completed', true, 'refuse'];
    }

    public static function deferredRepairCases(): iterable
    {
        yield 'independent child invocations' => [2, false];
        yield 'completed sibling stays completed' => [2, true];
        yield 'completed ordinary tool does not block child repair' => [1, false, true];
    }

    public function testDeferredRepairCancellationUnblocksQueuedParentInputAndRejectsLateChildResult(): void
    {
        $container = self::getContainer();
        [$run, $batchId, $children] = $this->seedDeferredRepair(1);
        $registry = $container->get(ActiveRunContextInterface::class);
        $registry->release($run);
        $registry->release($children[0]);
        $bus = $container->get('agent.command.bus');
        $owner = $container->get('messenger.transport.run_control');
        $followUp = $bus->dispatch(new ApplyCommand($run, 1, 'queued-input', 1, 'queued-input', CoreCommandKind::FollowUp, ['message' => ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'Continue after abandoning the fork.']]]]));
        $bus->dispatch($followUp->with(new ReceivedStamp('run_control')));
        $owner->ack($followUp);
        $repair = $bus->dispatch($this->repairCommand($run, true, 'unblock-parent'));
        $bus->dispatch($repair->with(new ReceivedStamp('run_control')));
        $owner->ack($repair);
        $llm = $container->get('messenger.transport.llm');
        $this->assertSame([], $llm->getSent(), 'No child provider request may be retried.');
        $store = $container->get(EventStoreInterface::class);
        $beforeLateResult = $store->allFor($children[0]);
        $late = $bus->dispatch(new LlmStepResult($children[0], 1, 'child-step-0', 1, 'child-key-0', assistantMessage: SymfonyAiTestMessages::assistantText('Late child response.'), stopReason: 'stop'));
        $bus->dispatch($late->with(new ReceivedStamp('run_control')));
        $owner->ack($late);
        $this->assertEquals($beforeLateResult, $store->allFor($children[0]), 'Late results from an abandoned request must not revive the child.');
        // Drain real cancellation/completion messages without invoking a child
        // provider. This is a bounded queue drain, not a timing race.
        for ($i = 0; $i < 16 && [] !== ($pending = iterator_to_array($owner->get())); ++$i) {
            foreach ($pending as $envelope) {
                $bus->dispatch($envelope->with(new ReceivedStamp('run_control')));
                $owner->ack($envelope);
            }
        }
        $this->assertSame([], iterator_to_array($owner->get()), 'Owner completion messages must drain without a cycle.');
        $this->assertSame([], $registry->requireLoaded($run)->pendingToolCalls);
        $this->assertSame(RunStatus::Cancelled, $container->get(RunOperationalStatusReaderInterface::class)->findOperationalStatus($children[0])->status);
        $this->assertSame(RunStatus::Running, $registry->requireLoaded($run)->status, 'Repair must not cancel the parent.');
        $this->assertNotNull($container->get(DeferredSubagentBatchRepository::class)->findByLifecycleId($batchId)->terminalCompletionEnqueuedAt);
        $next = iterator_to_array($llm->get());
        $this->assertCount(1, $next);
        $parentRequest = $this->executionMessage($next[0]);
        $this->assertInstanceOf(ExecuteLlmStep::class, $parentRequest);
        $this->assertSame($run, $parentRequest->runId(), 'The parent must continue after receiving the repaired child result.');
        $messages = json_encode(array_map(static fn ($message): array => $message->toArray(), $parentRequest->messages), \JSON_THROW_ON_ERROR);
        $this->assertStringContainsString('Continue after abandoning the fork.', $messages);
        $this->assertStringContainsString('cancelled', $messages);
        $this->assertStringNotContainsString('Late child response.', $messages);
    }

    public function testDeferredRepairPreviewLeavesHumanWaitAndCompletedSiblingUntouched(): void
    {
        [$run, $batchId, $childIds] = $this->seedDeferredRepair(3, true);
        $c = self::getContainer();
        $human = $childIds[0];
        $active = $childIds[2];
        $completed = $childIds[1];
        $registry = $c->get(ActiveRunContextInterface::class);
        $store = $c->get(EventStoreInterface::class);
        $c->get(OwnerRunInitializationMiddleware::class)->initializeForOwner($human, $this->repairCommand($human, false, 'human-setup'));
        $humanRequest = PendingHumanInputRequestDTO::toolCallFromPayload(
            ['question_id' => 'child-human', 'prompt' => 'Need confirmation?'],
            ['run_id' => $human, 'turn_no' => 1, 'step_id' => 'child-step-0', 'tool_call_id' => 'ask'],
        );
        $registry->replaceCurrent($registry->requireLoaded($human)->with([
            'status' => RunStatus::WaitingHuman,
            'pendingHumanInputRequests' => [$humanRequest],
            'pendingToolCalls' => ['ask' => false],
            'activeStepId' => 'child-step-0',
        ]));
        $before = [
            (string) $run => $store->allFor($run),
            (string) $human => $store->allFor($human),
            (string) $completed => $store->allFor($completed),
            (string) $active => $store->allFor($active),
        ];
        $bus = $c->get('agent.command.bus');
        $preview = $bus->dispatch($this->repairCommand($run, false, 'human-preview'));
        $previewHandled = $bus->dispatch($preview->with(new ReceivedStamp('run_control')));
        $this->assertStringContainsString('would be cancelled', $previewHandled->last(HandledStamp::class)->getResult()->message);
        foreach ($before as $id => $events) {
            $this->assertEquals($events, $store->allFor((string) $id));
        }
        $this->assertSame(RunStatus::WaitingHuman, $registry->requireLoaded($human)->status);
        $this->assertSame(RunStatus::Completed, $c->get(RunOperationalStatusReaderInterface::class)->findOperationalStatus($completed)->status);
        foreach ([$run, $human, $completed, $active] as $id) {
            $registry->release($id);
        }
        $c->get(OwnerRunInitializationMiddleware::class)->initializeForOwner($human, $this->repairCommand($human, false, 'human-restore'));
        $registry->replaceCurrent($registry->requireLoaded($human)->with([
            'status' => RunStatus::WaitingHuman,
            'pendingHumanInputRequests' => [$humanRequest],
            'pendingToolCalls' => ['ask' => false],
            'activeStepId' => 'child-step-0',
        ]));
        $apply = $bus->dispatch($this->repairCommand($run, true, 'human-apply'));
        $applyHandled = $bus->dispatch($apply->with(new ReceivedStamp('run_control')));
        $this->assertStringContainsString('cancelled', $applyHandled->last(HandledStamp::class)->getResult()->message);
        $this->assertSame(RunStatus::WaitingHuman, $registry->requireLoaded($human)->status);
        $this->assertSame(RunStatus::Completed, $c->get(RunOperationalStatusReaderInterface::class)->findOperationalStatus($completed)->status);
        $this->assertSame(RunStatus::Cancelled, $c->get(RunOperationalStatusReaderInterface::class)->findOperationalStatus($active)->status);
        $this->assertEquals($before[(string) $completed], $store->allFor($completed));
        for ($i = 0; $i < 16 && [] !== ($pending = iterator_to_array($c->get('messenger.transport.run_control')->get())); ++$i) {
            foreach ($pending as $envelope) {
                $bus->dispatch($envelope->with(new ReceivedStamp('run_control')));
                $c->get('messenger.transport.run_control')->ack($envelope);
            }
        }
        $this->assertNull($c->get(DeferredSubagentBatchRepository::class)->findByLifecycleId($batchId)->terminalCompletionEnqueuedAt, 'A live human wait must keep the parent batch unsettled.');
        $this->assertNotSame([], $registry->requireLoaded($run)->pendingToolCalls);
    }

    public function testOwnerRepairApplyCommitsTerminalStateAndCorrelatedReply(): void
    {
        $run = $this->seed();
        $store = self::getContainer()->get(PreparedTransitionEventStoreInterface::class);
        PreparedEventStoreSeeder::append($store, RunEvent::forAppend($run, 1, 'agent_command_applied', ['kind' => 'cancel']));
        $active = self::getContainer()->get(ActiveRunContextInterface::class);
        $active->loadRecovered($active->requireLoaded($run)->with(['status' => RunStatus::Cancelling, 'lastSeq' => $store->latestSequenceFor($run)]));
        $before = $store->latestSequenceFor($run);
        $bus = self::getContainer()->get('agent.command.bus');
        $queued = $bus->dispatch($this->repairCommand($run, true, 'apply-id'));
        $this->assertSame($before, $store->latestSequenceFor($run));
        $handled = $bus->dispatch($queued->with(new ReceivedStamp('run_control')));
        $result = $handled->last(HandledStamp::class)->getResult();
        $this->assertTrue($result->staleCancellationRepaired);
        $this->assertGreaterThan($before, $store->latestSequenceFor($run));
        $this->assertSame(RunStatus::Cancelled, $active->requireLoaded($run)->status);
        $this->assertSame($store->latestSequenceFor($run), $active->requireLoaded($run)->lastSeq);
        $events = $this->sink->drain($run);
        $reply = $events[array_key_last($events)];
        $this->assertSame('apply-id', $reply->payload['commandId']);
        $this->assertTrue($reply->payload['stale_cancellation_repaired']);
        $this->assertMaintenanceDidNotScheduleCompaction($run);
    }

    public function testDiscardCannotCompactAheadOfPendingUserAdvance(): void
    {
        $run = $this->seed();
        $active = self::getContainer()->get(ActiveRunContextInterface::class);
        $active->replaceCurrent($active->requireLoaded($run)->with(['turnNo' => 0]));
        $sessions = self::getContainer()->get(HatfieldSessionStore::class);
        $handler = $this->createMock(RunMessageHandler::class);
        $handler->method('supports')->willReturn(true);
        $handler->expects($this->once())->method('handle')->willReturn(new HandlerResult(postCommitActions: [new DispatchCoordinationMessageDTO(new AdvanceRun($run, 0, 'user-advance', 1, 'user-advance'))]));
        $processor = new RunMessageProcessor(
            $active,
            self::getContainer()->get(RunLockManager::class),
            self::getContainer()->get(RunCommit::class),
            [$handler],
            self::getContainer()->get(CommandStoreInterface::class),
            self::getContainer()->get(HistoryTailDiscardInterface::class),
        );
        $processor->process('user-command', new ApplyCommand($run, 0, 'steer', 1, 'steer', 'steer'));
        $sent = self::getContainer()->get('messenger.transport.run_control')->getSent();
        $this->assertCount(1, $sent);
        $this->assertInstanceOf(AdvanceRun::class, $sent[0]->getMessage());
        $this->assertSame(0, $this->afterTurnCount);
        $this->assertMaintenanceDidNotScheduleCompaction($run);
    }

    public function testSelectingHistoryRunsNoAfterTurnWorkEvenWhenTheUsageIsEligibleForCompaction(): void
    {
        $container = self::getContainer();
        $run = $this->seedSessionOverTheCompactionThreshold('selection under compaction pressure');
        $this->recoverCold($run);
        $this->assertSame(RunStatus::Failed, $container->get(ActiveRunContextInterface::class)->requireLoaded($run)->status);

        $reply = $container->get(SessionMaintenanceHandler::class)->select(new SelectHistoryEntry($run, 2, 'selection-under-pressure'));

        $this->assertSame(RuntimeEventTypeEnum::RunHistoryPositionChanged->value, $reply->type);
        // A selection is maintenance, not a turn: whatever the owner then handles is neither a compaction nor a
        // discard of the turns after the position.
        $this->assertSame([], $this->handleEverythingQueuedForTheOwner(), 'Selecting a position must queue no work for the owner.');
        $this->assertContains('context_refreshed', array_column(self::getContainer()->get(PreparedTransitionEventStoreInterface::class)->allFor($run), 'type'), 'The position still receives the context the session runs with now.');
        $this->assertNoCompactionAndNoDiscard($run);
        $this->assertMaintenanceDidNotScheduleCompaction($run);
    }

    public function testAttachingAfterASelectionRunsNoAfterTurnWorkEvenWhenTheUsageIsEligibleForCompaction(): void
    {
        $container = self::getContainer();
        $registry = $container->get(ActiveRunContextInterface::class);
        $maintenance = $container->get(SessionMaintenanceHandler::class);
        // The user rewound the failed session to its second prompt and closed it.
        $run = $this->seedSessionOverTheCompactionThreshold('attach after a selection');
        $this->recoverCold($run);
        $maintenance->select(new SelectHistoryEntry($run, 2, 'selection-before-close'));
        $this->assertSame(RunStatus::Completed, $registry->requireLoaded($run)->status);
        // Later a front-end loads the session again and attaches it.
        $registry->release($run);
        $this->recoverCold($run);

        $maintenance->attach(new AttachRun($run, [new AgentMessage('system', [['type' => 'text', 'text' => 'SYSTEM_PROMPT']])], 'attach-after-selection'));

        // Attaching is maintenance too: whatever the owner then handles is neither a compaction nor a discard of
        // the turns after the position.
        $this->assertSame([], $this->handleEverythingQueuedForTheOwner(), 'Attaching must queue no work for the owner.');
        $this->assertContains('context_refreshed', array_column(self::getContainer()->get(PreparedTransitionEventStoreInterface::class)->allFor($run), 'type'));
        $this->assertNoCompactionAndNoDiscard($run);
        $this->assertMaintenanceDidNotScheduleCompaction($run);
    }

    public function testANewPromptOfASessionOverTheThresholdIsCompactedBeforeItsModelRequestThoughAttachDidNotCompact(): void
    {
        $container = self::getContainer();
        $registry = $container->get(ActiveRunContextInterface::class);
        $run = $this->seedSessionOverTheCompactionThreshold('next prompt over the threshold');
        $this->recoverCold($run);
        $container->get(SessionMaintenanceHandler::class)->attach(new AttachRun($run, [new AgentMessage('system', [['type' => 'text', 'text' => 'SYSTEM_PROMPT']])], 'attach-over-threshold'));
        $this->assertSame([], $this->handleEverythingQueuedForTheOwner(), 'Automatic compaction never revives a failed run, so attaching it queues nothing.');

        // The user's next prompt. The owner handles it up to the compaction, which is left queued to be looked at.
        $owner = $container->get('messenger.transport.run_control');
        $container->get('agent.command.bus')->dispatch(new ApplyCommand($run, $registry->requireLoaded($run)->turnNo, 'next-prompt', 1, 'next-prompt', 'follow_up', ['message' => ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'NEXT_PROMPT']]]]));
        $this->handleEverythingQueuedForTheOwner(CompactRun::class);

        $pending = iterator_to_array($owner->get());
        $this->assertCount(1, $pending);
        $compact = self::coordinationMessageOf($pending[0]);
        $this->assertInstanceOf(CompactRun::class, $compact);
        $this->assertSame('auto', $compact->trigger);
        $this->assertTrue($compact->continueAfterCompaction, 'The compaction holds the request, and the turn continues once it is done.');
        $this->assertContains('context_compaction_requested', array_column(self::getContainer()->get(PreparedTransitionEventStoreInterface::class)->allFor($run), 'type'));
        $this->assertNotContains(ExecuteLlmStep::class, array_map(static fn ($envelope): string => $envelope->getMessage()::class, $container->get('messenger.transport.llm')->getSent()), 'No model request may leave before the compaction.');
    }

    public function testAsyncFifoAttachFinishesCleanupBeforeAlreadyQueuedFollowUp(): void
    {
        $container = self::getContainer();
        $sessions = $container->get(HatfieldSessionStore::class);
        $run = $sessions->createSession('attach FIFO');
        $events = $container->get(PreparedTransitionEventStoreInterface::class);
        PreparedEventStoreSeeder::appendMany($events, [
            RunEvent::forAppend($run, 0, 'run_started', ['payload' => ['metadata' => ['model' => 'test-model'], 'messages' => []]]),
            RunEvent::forAppend($run, 0, 'waiting_human', ['question_id' => 'old-question', 'prompt' => 'Continue?']),
        ]);
        $bus = $container->get('agent.command.bus');
        $bus->dispatch(new AttachRun($run, [], 'attach-id'));
        $bus->dispatch(new ApplyCommand($run, 0, 'follow-now', 1, 'follow-now', 'follow_up', ['message' => ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'Continue now']]]]));
        $transport = $container->get('messenger.transport.run_control');
        $queued = $transport->getSent();
        $this->assertCount(2, $queued);
        $this->assertInstanceOf(AttachRun::class, $queued[0]->getMessage());
        $this->assertInstanceOf(ApplyCommand::class, $queued[1]->getMessage());
        $bus->dispatch($queued[0]->with(new ReceivedStamp('run_control')));
        $state = $container->get(ActiveRunContextInterface::class)->requireLoaded($run);
        $this->assertSame(RunStatus::Cancelled, $state->status);
        $this->assertSame([], $state->pendingHumanInputRequests);
        $this->assertSame(0, $state->turnNo);
        $this->assertCount(2, $transport->getSent(), 'Attach must not enqueue its cleanup behind the follow-up.');
        $this->assertSame([], $container->get('messenger.transport.llm')->getSent());
        $cleanup = $events->allFor($run);
        $this->assertSame(['run_started', 'waiting_human', 'agent_command_applied', 'agent_end', 'context_refreshed'], array_column($cleanup, 'type'));
        $bus->dispatch($queued[1]->with(new ReceivedStamp('run_control')));
        $after = $events->allFor($run);
        $this->assertNotContains('agent_command_rejected', array_column($after, 'type'));
        $this->assertSame('agent_command_queued', $after[array_key_last($after)]->type);
        $this->assertSame('follow_up', $after[array_key_last($after)]->payload['kind']);
        $this->assertGreaterThan($cleanup[array_key_last($cleanup)]->seq, $after[array_key_last($after)]->seq);
    }

    public function testColdRecoveryFailureStillEmitsCorrelatedRepairReplyWithItsError(): void
    {
        $container = self::getContainer();
        $run = $container->get(HatfieldSessionStore::class)->createSession('invalid recovery');
        $store = $container->get(PreparedTransitionEventStoreInterface::class);
        // Sequence integrity is valid; execution recovery rejects an invalid human request.
        PreparedEventStoreSeeder::appendMany($store, [
            RunEvent::forAppend($run, 0, 'run_started', ['payload' => ['messages' => []]]),
            RunEvent::forAppend($run, 0, 'waiting_human', ['prompt' => 'private recovery content']),
        ]);
        $before = file_get_contents($this->archivePath($run));
        $bus = $container->get('agent.command.bus');
        $queued = $bus->dispatch($this->repairCommand($run, true, 'recovery-request'));
        try {
            $bus->dispatch($queued->with(new ReceivedStamp('run_control')));
            $this->fail('Invalid canonical recovery must fail.');
        } catch (HandlerFailedException $exception) {
            $this->assertNotEmpty($exception->getWrappedExceptions());
            $cause = $exception->getWrappedExceptions()[array_key_first($exception->getWrappedExceptions())];
        }
        $reply = $this->repairReply($run);
        $this->assertSame('recovery-request', $reply->payload['commandId']);
        $this->assertSame('failed', $reply->payload['status']);
        $this->assertSame(\InvalidArgumentException::class, $reply->payload['exception_class']);
        $this->assertSame($cause->getMessage(), $reply->payload['error']);
        $this->assertArrayNotHasKey('message', $reply->payload);
        $this->assertStringNotContainsString('private recovery content', json_encode($reply->payload, \JSON_THROW_ON_ERROR));
        $this->assertSame($before, file_get_contents($this->archivePath($run)));
        $this->assertNotAdmitted($run);
    }

    #[DataProvider('incompleteTailCases')]
    public function testRepairSavesAndCutsIncompleteTailSoUnloadedSessionAttachesAndAppendsAgain(string $tail, ?int $cursorAhead, int $expectedNext): void
    {
        $container = self::getContainer();
        $run = $this->seedInterruptedTurn();
        $archive = $this->archivePath($run);
        $complete = file_get_contents($archive);
        $lastKept = $container->get(PreparedTransitionEventStoreInterface::class)->latestSequenceFor($run);
        file_put_contents($archive, $tail, \FILE_APPEND);
        // After the reported reboot the cursor was ahead: sequences were reserved for
        // appends that never reached disk. A torn cursor is zero-filled or behind.
        $cursor = \dirname($archive).'/sequence.cursor';
        file_put_contents($cursor, null === $cursorAhead ? str_repeat("\0", 6) : ($lastKept + $cursorAhead)."\n");
        $bus = $container->get('agent.command.bus');
        $sink = $this->sink;

        $logger = new TestLogger();
        $this->maintenanceHandler($logger)->attach(new AttachRun($run, [], 'attach-torn'));
        $failures = array_values(array_filter($logger->records, static fn (array $record): bool => 'session.attach.failed' === $record['message']));
        $this->assertCount(1, $failures);
        $this->assertStringContainsString('incomplete record', $failures[0]['context']['exception_message']);
        $refused = array_values(array_filter(iterator_to_array($sink->drain($run)), static fn (RuntimeEvent $event): bool => RuntimeEventTypeEnum::ProtocolError->value === $event->type));
        $this->assertCount(1, $refused, 'A failed attach must answer the waiting client once with its cause.');
        $this->assertSame('attach-torn', $refused[0]->payload['command_id']);
        $this->assertStringContainsString('incomplete record', $refused[0]->payload['error']);
        $this->assertStringContainsString('Run /repair', $refused[0]->payload['error']);
        $this->assertNotAdmitted($run);

        $handled = $bus->dispatch(new Envelope($this->repairCommand($run, true, 'repair-torn'), [new ReceivedStamp('run_control')]));
        $result = $handled->last(HandledStamp::class)->getResult();
        $saved = $archive.'.incomplete-tail-'.\strlen($complete);
        $this->assertSame(\sprintf('Cut an incomplete tail of %d bytes left by an unclean shutdown and saved it to %s. History now ends at sequence %d; the next event is sequence %d.', \strlen($tail), $saved, $lastKept, $lastKept + $expectedNext), $result->tailRepair);
        // The interrupted turn continues: its lost model step is requested again.
        $this->assertSame(1, $result->activeOperationsRedriven);
        $this->assertSame([ExecuteLlmStep::class], array_map(static fn (Envelope $envelope): string => $envelope->getMessage()::class, $container->get('messenger.transport.llm')->getSent()));
        $this->assertNull($result->refusalReason);
        $this->assertSame($tail, file_get_contents($saved));
        $this->assertStringStartsWith($complete, file_get_contents($archive), 'Every complete record must survive the cut.');
        $reply = $this->repairReply($run);
        $this->assertSame('completed', $reply->payload['status']);
        $this->assertSame($result->tailRepair, $reply->payload['tail_repair']);

        $store = $container->get(PreparedTransitionEventStoreInterface::class);
        $appended = PreparedEventStoreSeeder::append($store, RunEvent::forAppend($run, 2, 'agent_command_applied', ['kind' => 'cancel']));
        $this->assertGreaterThanOrEqual($lastKept + $expectedNext, $appended->seq, 'Reserved sequences that never reached the log must not be reused.');
        $sequences = array_map(static fn (RunEvent $event): int => $event->seq, $store->allFor($run));
        $sorted = $sequences;
        sort($sorted);
        $this->assertSame(array_values(array_unique($sorted)), $sequences, 'Sequences after repair must be unique and increasing.');
        $this->assertSame([], array_values(array_filter($sequences, static fn (int $seq): bool => $seq > $lastKept && $seq < $lastKept + $expectedNext)));

        $container->get(ActiveRunContextInterface::class)->release($run);
        $bus->dispatch(new Envelope(new AttachRun($run, [], 'attach-repaired'), [new ReceivedStamp('run_control')]));
        $types = array_map(static fn (RuntimeEvent $event): string => $event->type, iterator_to_array($sink->drain($run)));
        $this->assertContains(RuntimeEventTypeEnum::BootstrapAvailable->value, $types);
        $this->assertNotContains(RuntimeEventTypeEnum::ProtocolError->value, $types);
    }

    public static function incompleteTailCases(): iterable
    {
        yield 'zero-filled block, cursor ahead' => [str_repeat("\0", 2927), 6, 7];
        yield 'partial record, cursor ahead' => ['{"v":1,"run_id":"x","seq":', 6, 7];
        yield 'partial record then zeros, cursor behind' => ['{"v":1,"run_id":"x"'.str_repeat("\0", 64), -2, 1];
        yield 'zero-filled block, zero-filled cursor' => [str_repeat("\0", 4096), null, 1];
    }

    #[DataProvider('invalidBeforeTailCases')]
    public function testRepairRefusesToCutWhenCompleteHistoryIsInvalid(string $corruption, string $expected): void
    {
        $container = self::getContainer();
        $run = $this->seedInterruptedTurn();
        $archive = $this->archivePath($run);
        $lines = explode("\n", rtrim((string) file_get_contents($archive), "\n"));
        array_splice($lines, 'last' === $corruption ? \count($lines) : 1, 0, ['{"not a record']);
        file_put_contents($archive, implode("\n", $lines)."\n".str_repeat("\0", 512));
        $before = file_get_contents($archive);

        try {
            $container->get('agent.command.bus')->dispatch(new Envelope($this->repairCommand($run, true, 'repair-invalid'), [new ReceivedStamp('run_control')]));
            $this->fail('An invalid complete record must fail repair loudly.');
        } catch (HandlerFailedException $exception) {
            $this->assertStringContainsString($expected, $exception->getWrappedExceptions()[array_key_first($exception->getWrappedExceptions())]->getMessage());
        }
        $this->assertSame('failed', $this->repairReply($run)->payload['status']);
        $this->assertStringContainsString('{"not a record', (string) file_get_contents($archive), 'An invalid record must never be cut.');
        if ('last' === $corruption) {
            $this->assertSame($before, file_get_contents($archive));
            $this->assertSame([], glob($archive.'.incomplete-tail-*'));
        }
        $this->assertNotAdmitted($run);
    }

    public static function invalidBeforeTailCases(): iterable
    {
        yield 'last complete record' => ['last', 'The last complete canonical record is invalid'];
        yield 'record in the middle' => ['middle', 'not parseable as JSON'];
    }

    public function testRepairPublishesRetainedSelectionAndNextInvocationExcludesDiscardedHistory(): void
    {
        $container = self::getContainer();
        $run = $container->get(HatfieldSessionStore::class)->createSession('selected repair');
        $store = $container->get(PreparedTransitionEventStoreInterface::class);
        $rawMessage = static fn (string $role, string $text): array => ['role' => $role, 'content' => [['type' => 'text', 'text' => $text]]];
        PreparedEventStoreSeeder::appendMany($store, [
            RunEvent::forAppend($run, 0, 'run_started', ['payload' => ['metadata' => ['model' => 'test-model'], 'messages' => [$rawMessage('user', 'RETAINED_PROMPT')]]]),
            RunEvent::forAppend($run, 1, 'turn_advanced', ['turn_no' => 1, 'step_id' => 'one']),
            RunEvent::forAppend($run, 1, 'llm_step_completed', ['assistant_message' => $rawMessage('assistant', 'RETAINED_ASSISTANT')]),
            RunEvent::forAppend($run, 1, 'agent_command_applied', ['kind' => 'follow_up', 'message' => $rawMessage('user', 'DISCARDED_PROMPT')]),
            RunEvent::forAppend($run, 2, 'turn_advanced', ['turn_no' => 2, 'step_id' => 'two']),
            RunEvent::forAppend($run, 2, 'llm_step_completed', ['assistant_message' => $rawMessage('assistant', 'DISCARDED_ASSISTANT')]),
            RunEvent::forAppend($run, 2, 'agent_end', ['reason' => 'completed']),
        ]);
        $replay = $container->get(RunStateRebuilderInterface::class);
        $registry = $container->get(ActiveRunContextInterface::class);
        $registry->loadRecovered($replay->rebuildIfStale(RunState::queued($run), $run)->rebuiltState);
        $maintenance = $container->get(SessionMaintenanceHandler::class);
        $attach = new AttachRun($run, [], 'attach-before-discard');
        $selection = new SelectHistoryEntry($run, 2, 'selection-before-discard');
        $maintenance->attach($attach);
        $this->assertSame(RuntimeEventTypeEnum::RunHistoryPositionChanged->value, $maintenance->select($selection)->type);
        $processor = $container->get(RunMessageProcessor::class);
        $processor->process('test', new ApplyCommand($run, 1, 'append-selected', 1, 'append-selected', 'append_message', ['message' => $rawMessage('user', 'NEW_CONTEXT')]));
        $this->assertContains('history_tail_discarded', array_column($store->allFor($run), 'type'));
        // Persist only the cancellation acceptance to reproduce interruption before terminalization.
        PreparedEventStoreSeeder::append($store, RunEvent::forAppend($run, 1, 'agent_command_applied', ['kind' => 'cancel']));
        $registry->loadRecovered($replay->rebuildIfStale(RunState::queued($run), $run)->rebuiltState);
        $result = $container->get(SessionRepairServiceInterface::class)->repair($run, true, 'repair-before-new-turn');
        $this->assertTrue($result->staleCancellationRepaired, $result->message);
        $immediate = $registry->requireLoaded($run);
        $cold = $replay->rebuildIfStale(RunState::queued($run), $run)->rebuiltState;
        $this->assertSame(1, $immediate->turnNo);
        $this->assertSame($store->latestSequenceFor($run), $immediate->lastSeq);
        $this->assertEquals($cold->messages, $immediate->messages);
        $this->assertSame($cold->status, $immediate->status);
        $this->assertSame($cold->turnNo, $immediate->turnNo);
        $processor->process('test', new ApplyCommand($run, 1, 'follow-after-repair', 1, 'follow-after-repair', 'follow_up', ['message' => $rawMessage('user', 'CONTINUE_RETAINED')]));
        $processor->process('test', new AdvanceRun($run, 1, 'invoke-retained', 1, 'invoke-retained'));
        $sent = $container->get('messenger.transport.llm')->getSent();
        $this->assertCount(1, $sent);
        $request = $sent[0]->getMessage();
        $this->assertInstanceOf(ExecuteLlmStep::class, $request);
        $texts = json_encode(array_map(static fn ($message): array => $message->toArray(), $request->messages), \JSON_THROW_ON_ERROR);
        $this->assertStringContainsString('RETAINED_ASSISTANT', $texts);
        $this->assertStringContainsString('CONTINUE_RETAINED', $texts);
        $this->assertStringNotContainsString('DISCARDED_PROMPT', $texts);
        $this->assertStringNotContainsString('DISCARDED_ASSISTANT', $texts);
    }

    /** @return iterable<string, array{string, string, string}> */
    protected function afterKernelBoot(): void
    {
        $container = self::getContainer();
        $compaction = $this->createStub(CompactionServiceInterface::class);
        $compaction->method('prepare')->willReturn(CompactionPrepareResult::ready(
            messagesToSummarize: [new AgentMessage('user', [['type' => 'text', 'text' => 'fresh conversation']])],
            retainedTailMessages: [], tokenEstimateBefore: 12000, messagesCompacted: 1, messagesRetained: 0, firstRetainedIndex: 1, priorSummaryPresent: false,
        ));
        $subscriber = new AutoCompactionHookSubscriber(
            $container->get(ProviderContextUsageResolver::class),
            new CompactionConfig(autoEnabled: true, compactAfterTokens: 11000, keepRecentTokens: 10),
            $this->createStub(RunModelResolverInterface::class),
            $compaction,
            $container->get(RunRelationshipReaderInterface::class),
            $container->get(HatfieldSessionStore::class),
        );
        $observer = new class($this->afterTurnCount) implements HookSubscriberInterface {
            public function __construct(private int &$count)
            {
            }

            public function handleAfterTurnCommit(AfterTurnCommitHookContext $context): AfterTurnCommitHookContext
            {
                ++$this->count;

                return $context;
            }
        };
        $childObserver = new DeferredSubagentBatchChildTurnHookSubscriber(
            $container->get(DeferredSubagentChildRepository::class),
            $container->get('agent.command.bus'),
            new NullLogger(),
        );
        $container->set(HookDispatcher::class, new HookDispatcher([$observer, $subscriber, $childObserver]));
        $this->sink = new RecordingRuntimeEventSink();
        $container->set(SessionMaintenanceHandler::class, new SessionMaintenanceHandler(
            $container->get(HistorySelectionServiceInterface::class),
            $container->get(SessionRepairServiceInterface::class),
            $this->sink,
            true,
            new NullLogger(),
            $container->get(ActiveRunContextInterface::class),
            $container->get(RunMessageProcessor::class),
            $container->get(OwnerRunInitializationMiddleware::class),
            $container->get(PendingTransitionRecovery::class),
            $container->get(DeferredSubagentBatchRepository::class),
            $container->get(SessionBootstrapProducer::class),
            $container->get(RunLockManager::class),
            $container->get(ApplicationDbTransactionInterface::class),
            $container->get(ClockInterface::class),
        ));
    }

    private function repairCommand(string $run, bool $apply, string $id): RepairSession
    {
        return new RepairSession($run, $apply, $id, self::getContainer()->get(ApplicationDbTransactionInterface::class)->committedTransition($run));
    }

    private function completedForInterruptedDispatch(): RunState
    {
        $c = self::getContainer();
        $run = $c->get(HatfieldSessionStore::class)->createSession('interrupted dispatch');
        $c->get(AppConfig::class)->compaction = new CompactionConfig(autoEnabled: false, keepRecentTokens: 10, model: 'llama_cpp_test/test');
        PreparedEventStoreSeeder::appendMany($c->get(PreparedTransitionEventStoreInterface::class), [
            RunEvent::forAppend($run, 0, 'run_started', ['payload' => ['metadata' => ['model' => 'llama_cpp_test/test', 'session' => []], 'messages' => [
                ['role' => 'user', 'content' => [['type' => 'text', 'text' => str_repeat('old question ', 100)]]],
                ['role' => 'assistant', 'content' => [['type' => 'text', 'text' => str_repeat('old answer ', 100)]]],
                ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'recent question']]],
            ]]]),
            RunEvent::forAppend($run, 1, 'turn_advanced', ['turn_no' => 1, 'step_id' => 'old-step']),
            RunEvent::forAppend($run, 1, 'agent_end', ['reason' => 'completed']),
        ]);
        $c->get(OwnerRunInitializationMiddleware::class)->initializeForOwner($run, $this->repairCommand($run, false, 'init'));
        $state = $c->get(ActiveRunContextInterface::class)->requireLoaded($run);
        $this->assertSame(RunStatus::Completed, $state->status);

        return $state;
    }

    private function consumeContendedRepair(Envelope $command, string $child, bool $refuse): void
    {
        $c = self::getContainer();
        $factory = $c->get(LockFactory::class);
        $held = $factory->createLock('hatfield-run-'.$child);
        $this->assertTrue($held->acquire(false));
        $probe = $factory->createLock('hatfield-run-'.$child);
        $entered = new DeferredFuture();
        $reject = false;
        $lock = $this->createMock(SharedLockInterface::class);
        $lock->expects($this->atLeastOnce())->method('acquire')->willReturnCallback(function (bool $blocking = false) use ($probe, $entered, &$reject): bool {
            $this->assertFalse($blocking, 'Child recovery must never block the cooperative worker.');
            if ($reject) {
                throw new LockConflictedException('Bounded child lock refusal.');
            }
            $acquired = $probe->acquire(false);
            if (!$acquired && !$entered->isComplete()) {
                $entered->complete();
            }

            return $acquired;
        });
        $lock->method('isAcquired')->willReturnCallback($probe->isAcquired(...));
        $lock->method('release')->willReturnCallback($probe->release(...));
        $observed = $this->createMock(LockFactory::class);
        $observed->expects($this->atLeastOnce())->method('createLock')->with('hatfield-run-'.$child)->willReturn($lock);
        $childStores = new AgentChildRunEventStoreFactory($c->get(SessionAgentArtifactPathResolver::class), $c->get(EventPayloadNormalizer::class), $observed, new TestLogger(), $c->get(RunSequenceAllocatorInterface::class), $c->get(RunPresentationProjectorFactory::class), new RunLockManager($observed, lockKeyPrefix: 'hatfield-run-'));
        $c->set(DeferredSubagentBatchLifecycleService::class, new DeferredSubagentBatchLifecycleService(
            $c->get(DeferredSubagentBatchRepository::class), $childStores, $c->get(DeferredChildRunEventProjector::class),
            $c->get(AgentRunnerInterface::class), $c->get(DeferredToolCompletionRepositoryInterface::class), $c->get(DeferredSubagentBatchProgressDeliveryService::class),
            $c->get(DeferredSubagentBatchCompletionService::class), $c->get(DeferredSubagentBatchCompletionDispatcher::class), $c->get('agent.command.bus'), $c->get(ClockInterface::class),
        ));
        $other = $c->get(HatfieldSessionStore::class)->createSession('unrelated repair');
        $store = $c->get(PreparedTransitionEventStoreInterface::class);
        PreparedEventStoreSeeder::appendMany($store, [RunEvent::forAppend($other, 0, 'run_started', ['payload' => ['metadata' => ['model' => 'llama_cpp_test/test', 'session' => []], 'messages' => []]]), RunEvent::forAppend($other, 0, 'agent_end', ['reason' => 'completed'])]);
        // A broker reserves receipts until settlement; the ordinary in-memory
        // transport instead returns unacked receipts again on each fetch.
        $transport = new class extends InMemoryTransport {
            private bool $received = false;

            public function get(): iterable
            {
                if ($this->received) {
                    return [];
                }
                $this->received = true;

                return parent::get(2);
            }
        };
        $transport->send($command);
        $transport->send(new Envelope($this->repairCommand($other, true, 'unrelated-repair')));
        $events = new EventDispatcher();
        $deadline = new TimeoutCancellation(5);
        $events->addListener(WorkerMessageReceivedEvent::class, static function (WorkerMessageReceivedEvent $event) use ($other, $entered, $deadline): void {
            if ($event->getEnvelope()->getMessage()->runId === $other) {
                // Admit the unrelated repair only once the first repair has tried the held lock.
                $entered->getFuture()->await($deadline);
            }
        });
        $progressed = false;
        $failure = null;
        $onDispatch = function (Envelope $envelope) use ($other, $entered, $held, $refuse, &$reject, &$progressed): void {
            if ($envelope->getMessage()->runId === $other) {
                $this->assertTrue($entered->isComplete(), 'The unrelated command must run after child lock contention begins.');
                $this->assertTrue($held->isAcquired());
                $progressed = true;
                if ($refuse) {
                    $reject = true;
                } else {
                    $held->release();
                }
            }
        };
        $events->addListener(WorkerMessageFailedEvent::class, static function (WorkerMessageFailedEvent $event) use (&$failure, $other): void {
            $failure = $event->getThrowable();
            if ($event->getEnvelope()->getMessage()->runId === $other) {
                throw $failure;
            }
        });
        $bus = new class($c->get('agent.command.bus'), $onDispatch) implements MessageBusInterface {
            public function __construct(private MessageBusInterface $inner, private \Closure $onDispatch)
            {
            }

            public function dispatch(object $message, array $stamps = []): Envelope
            {
                $result = $this->inner->dispatch($message, $stamps);
                ($this->onDispatch)($result);

                return $result;
            }
        };
        $worker = new Worker(['run_control' => $transport], $bus, $events, messageExecutionStrategy: new FiberMessageExecutionStrategy($bus));
        try {
            async(static fn () => $worker->run(['sleep' => 0, 'stop_when_empty' => true, 'fetch_size' => 2]))->await($deadline);
            $this->assertTrue($progressed);
            if ($refuse) {
                $this->assertNotNull($failure);
                $runId = $command->getMessage()->runId;
                $this->assertNull($store->verifiedPendingTransition($runId));
                $replies = array_filter($this->sink->drain($runId), static fn ($event): bool => RuntimeEventTypeEnum::SessionRepairCompleted->value === $event->type && 'settled-apply' === $event->payload['commandId']);
                $this->assertCount(1, $replies);
                $reply = array_values($replies)[0];
                $this->assertSame('failed', $reply->payload['status']);
                $this->assertStringContainsString('Bounded child lock refusal.', $reply->payload['error']);
                $reject = false;
            } else {
                $this->assertNull($failure);
            }
        } finally {
            $held->release();
            $probe->release();
        }
    }

    /** @return array{string, string, list<string>} */
    private function seedDeferredRepair(int $children, bool $completedSibling = false, bool $completedOrdinaryTool = false): array
    {
        $container = self::getContainer();
        $run = $container->get(HatfieldSessionStore::class)->createSession('deferred repair');
        $store = $container->get(PreparedTransitionEventStoreInterface::class);
        PreparedEventStoreSeeder::appendMany($store, [
            RunEvent::forAppend($run, 0, 'run_started', ['payload' => ['metadata' => ['model' => 'llama_cpp_test/test', 'session' => []], 'messages' => [
                ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'Finish this task.']]],
            ]]]),
            RunEvent::forAppend($run, 1, 'turn_advanced', ['turn_no' => 1, 'step_id' => 'parent-step', 'operation_attempt' => 1, 'operation_idempotency_key' => 'parent-key']),
        ]);
        $bus = $container->get('agent.command.bus');
        $calls = [];
        for ($i = 0; $i < $children; ++$i) {
            $calls[] = ['id' => 0 === $i ? 'subagent-current' : 'subagent-current-'.$i, 'name' => 'subagent', 'arguments' => ['agent' => 'scout', 'task' => 'Finish existing work.']];
        }
        if ($completedOrdinaryTool) {
            array_unshift($calls, ['id' => 'read-done', 'name' => 'read', 'arguments' => ['path' => './notes.txt']]);
        }
        $queued = $bus->dispatch(new LlmStepResult($run, 1, 'parent-step', 1, 'parent-key', assistantMessage: SymfonyAiTestMessages::assistantWithToolCalls($calls), model: 'llama_cpp_test/test', stopReason: 'tool_call', toolsRef: 'default'));
        $bus->dispatch($queued->with(new ReceivedStamp('run_control')));
        $container->get('messenger.transport.run_control')->ack($queued);
        if ($completedOrdinaryTool) {
            $readEnvelope = $container->get('messenger.transport.tool')->getSent()[0];
            $read = $this->executionMessage($readEnvelope);
            $this->assertInstanceOf(ExecuteToolCall::class, $read);
            $this->completeExecution($readEnvelope, new ToolCallResult(
                $run,
                $read->turnNo(),
                $read->stepId(),
                $read->attempt(),
                $read->idempotencyKey(),
                $read->toolCallId,
                $read->orderIndex,
                result: ['content' => [['type' => 'text', 'text' => 'Notes read.']]],
            ));
        }
        $factory = new DeferredSubagentBatchIdentityFactory();
        $batchId = $factory->batchLifecycleId($run, 'subagent-current');
        $childIds = [];
        for ($i = 0; $i < $children; ++$i) {
            $toolId = 0 === $i ? 'subagent-current' : 'subagent-current-'.$i;
            $lifecycle = $factory->batchLifecycleId($run, $toolId);
            $call = $this->executionMessage($container->get('messenger.transport.tool')->getSent()[$i + ($completedOrdinaryTool ? 1 : 0)]);
            $container->get(DeferredToolCompletionRepositoryInterface::class)->registerPending(new DeferredToolCompletionCorrelation(
                $lifecycle, $run, $call->turnNo(), $call->stepId(), $call->attempt(), $call->idempotencyKey(), $call->toolCallId, $call->toolName, $call->args, $call->orderIndex,
                $call->mode, $call->timeoutSeconds, argSchema: $call->argSchema, toolsRef: $call->toolsRef,
            ));
            $identity = $factory->childIdentity($run, $toolId);
            $childIds[] = $child = $identity['childRunId'];
            $container->get(AgentArtifactRegistry::class)->create($run, $identity['artifactId'], $child, 'scout');
            $intent = new DeferredSubagentBatchChildIntentDTO($child, $identity['artifactId'], 'scout', 'Finish existing work.', 'llama_cpp_test/test', 'medium');
            $batches = $container->get(DeferredSubagentBatchRepository::class);
            $batches->reserveBatch($lifecycle, $run, 1, $toolId, $call->orderIndex, Clock::get()->now()->modify('+1 hour'), $intent);
            $batches->applyLaunchSuccessState($lifecycle, Clock::get()->now());
            PreparedEventStoreSeeder::appendMany($store, [
                RunEvent::forAppend($child, 0, 'run_started', ['payload' => ['metadata' => ['model' => 'llama_cpp_test/test', 'reasoning' => 'medium', 'tools_scope' => ['allowed_tools' => []], 'session' => ['kind' => 'agent_child', 'parent_run_id' => $run, 'agent_name' => 'scout', 'artifact_id' => $identity['artifactId']]], 'messages' => [
                    ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'Finish child work.']]],
                ]]]),
                RunEvent::forAppend($child, 1, 'turn_advanced', ['turn_no' => 1, 'step_id' => 'child-step-'.$i, 'operation_attempt' => 1, 'operation_idempotency_key' => 'child-key-'.$i]),
            ]);
            if ($completedSibling && 1 === $i) {
                PreparedEventStoreSeeder::append($store, RunEvent::forAppend($child, 1, 'agent_end', ['reason' => 'completed']));
            }
        }

        return [$run, $batchId, $childIds];
    }

    private function completeToolBatchAtCompactionThreshold(): string
    {
        $container = self::getContainer();
        $model = 'openai-codex/gpt-6.1-sol';
        $threshold = $container->get(CompactionConfig::class)->resolveRuntimeSettings($model)->compactAfterTokens;
        $container->get(AppConfig::class)->compaction = new CompactionConfig(compactAfterTokens: $threshold, keepRecentTokens: 10, model: 'llama_cpp_test/test');
        $run = $container->get(HatfieldSessionStore::class)->createSession('post-tool compaction');
        PreparedEventStoreSeeder::appendMany($container->get(PreparedTransitionEventStoreInterface::class), [
            RunEvent::forAppend($run, 0, 'run_started', ['payload' => ['metadata' => ['model' => $model, 'session' => []], 'messages' => [
                ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'OLD_CONTEXT '.str_repeat('Continue this task through tools. ', 60)]]],
            ]]]),
            RunEvent::forAppend($run, 1, 'turn_advanced', ['turn_no' => 1, 'step_id' => 'tool-step', 'operation_attempt' => 1, 'operation_idempotency_key' => 'tool-step-key']),
        ]);
        $bus = $container->get('agent.command.bus');
        $bus->dispatch(new LlmStepResult($run, 1, 'tool-step', 1, 'tool-step-key',
            assistantMessage: SymfonyAiTestMessages::assistantWithToolCalls([['id' => 'read-call', 'name' => 'read', 'arguments' => ['path' => './file.txt']]]),
            usage: ['input_tokens' => $threshold], stopReason: 'tool_call',
        ));
        $this->assertInstanceOf(LlmStepResult::class, $this->consumeNextOwnerMessage());
        $toolTransport = $container->get('messenger.transport.tool');
        $envelopes = iterator_to_array($toolTransport->get());
        $this->assertCount(1, $envelopes);
        $tool = $this->executionMessage($envelopes[0]);
        $this->assertInstanceOf(ExecuteToolCall::class, $tool);
        $this->completeExecution($envelopes[0], new ToolCallResult(
            $run,
            $tool->turnNo(),
            $tool->stepId(),
            1,
            $tool->idempotencyKey(),
            $tool->toolCallId,
            $tool->orderIndex,
            result: ['content' => [['type' => 'text', 'text' => str_repeat('Collected tool output. ', 30)]]],
        ));
        $toolTransport->ack($envelopes[0]);
        $receivedResult = $this->consumeNextOwnerMessage();
        $this->assertInstanceOf(ToolPayloadMessage::class, $receivedResult);
        $this->assertSame('result', $receivedResult->reference->kind);
        $this->assertSame($tool->toolCallId, $receivedResult->reference->toolCallId);

        return $run;
    }

    private function consumeNextOwnerMessage(): object
    {
        $container = self::getContainer();
        $transport = $container->get('messenger.transport.run_control');
        $envelopes = iterator_to_array($transport->get());
        $this->assertCount(1, $envelopes);
        $container->get('agent.command.bus')->dispatch($envelopes[0]->with(new ReceivedStamp('run_control')));
        $transport->ack($envelopes[0]);

        return $envelopes[0]->getMessage();
    }

    /**
     * The last model answer reached the compaction threshold. The terminal
     * session must not compact until the next prompt.
     */
    private function seedSessionOverTheCompactionThreshold(string $prompt, string $reason = 'failed'): string
    {
        $container = self::getContainer();
        $store = $container->get(PreparedTransitionEventStoreInterface::class);
        $run = $container->get(HatfieldSessionStore::class)->createSession($prompt);
        $rawMessage = static fn (string $role, string $text): array => ['role' => $role, 'content' => [['type' => 'text', 'text' => $text]]];
        $usage = ['input_tokens' => max(12000, $container->get(CompactionConfig::class)->resolveRuntimeSettings('test-model')->compactAfterTokens)];
        PreparedEventStoreSeeder::appendMany($store, [
            RunEvent::forAppend($run, 0, 'run_started', ['payload' => ['metadata' => ['model' => 'test-model'], 'messages' => [
                $rawMessage('system', 'SYSTEM_PROMPT'), $rawMessage('user', 'FIRST_PROMPT'),
            ]]]),
            RunEvent::forAppend($run, 1, 'turn_advanced', ['turn_no' => 1, 'step_id' => 'one']),
            RunEvent::forAppend($run, 1, 'llm_step_completed', ['assistant_message' => $rawMessage('assistant', 'FIRST_ASSISTANT')]),
            RunEvent::forAppend($run, 1, 'agent_command_applied', ['kind' => 'follow_up', 'message' => $rawMessage('user', 'SECOND_PROMPT')]),
            RunEvent::forAppend($run, 2, 'turn_advanced', ['turn_no' => 2, 'step_id' => 'two']),
            RunEvent::forAppend($run, 2, 'llm_step_completed', ['assistant_message' => $rawMessage('assistant', 'SECOND_ASSISTANT'), 'usage' => $usage]),
            RunEvent::forAppend($run, 2, 'agent_end', ['reason' => $reason]),
        ]);

        return $run;
    }

    /** A front-end that loads a session finds it recovered from its history, not in an owner's memory. */
    private function recoverCold(string $run): void
    {
        $container = self::getContainer();
        $container->get(ActiveRunContextInterface::class)->loadRecovered(
            $container->get(RunStateRebuilderInterface::class)->rebuildIfStale(RunState::queued($run), $run)->rebuiltState,
        );
    }

    /**
     * Handles what is queued for the owner, as its consumer would, and returns what it handled. A message of the
     * given class is left queued for the caller to look at.
     *
     * @param class-string|null $leaveQueued
     *
     * @return list<object>
     */
    private function handleEverythingQueuedForTheOwner(?string $leaveQueued = null): array
    {
        $container = self::getContainer();
        $owner = $container->get('messenger.transport.run_control');
        $handled = [];
        for ($rounds = 0; $rounds < 16 && [] !== ($pending = iterator_to_array($owner->get())); ++$rounds) {
            $leftQueued = false;
            foreach ($pending as $envelope) {
                $message = self::coordinationMessageOf($envelope);
                if (null !== $leaveQueued && $message instanceof $leaveQueued) {
                    $leftQueued = true;
                    continue;
                }
                $handled[] = $message;
                $container->get('agent.command.bus')->dispatch($envelope->with(new ReceivedStamp('run_control')));
                $owner->ack($envelope);
            }
            if ($leftQueued) {
                break;
            }
        }

        return $handled;
    }

    private static function coordinationMessageOf(Envelope $envelope): object
    {
        $message = $envelope->getMessage();

        return $message instanceof DispatchCoordinationMessageDTO ? $message->message : $message;
    }

    /** No prompt was sent since the position was selected: nothing may have compacted the session or dropped the turns after it. */
    private function assertNoCompactionAndNoDiscard(string $run): void
    {
        $types = array_column(self::getContainer()->get(PreparedTransitionEventStoreInterface::class)->allFor($run), 'type');
        $this->assertNotContains('history_tail_discarded', $types);
        $this->assertSame([], array_values(array_filter($types, static fn (string $type): bool => str_starts_with($type, 'context_compaction'))), 'Nothing may have compacted the session.');
    }

    private function assertMaintenanceDidNotScheduleCompaction(string $run): void
    {
        $owner = self::getContainer()->get('messenger.transport.run_control');
        $before = array_values(array_filter(
            $owner->getSent(),
            static fn ($envelope): bool => $envelope->getMessage() instanceof CompactRun
                || ($envelope->getMessage() instanceof DispatchCoordinationMessageDTO
                    && $envelope->getMessage()->message instanceof CompactRun),
        ));
        $this->assertSame(0, $this->afterTurnCount, 'Maintenance must not invoke any after-turn subscriber.');
        $state = self::getContainer()->get(ActiveRunContextInterface::class)->requireLoaded($run);
        // Positive control: the same usage and real subscriber remain eligible
        // on an ordinary commit, rather than being disabled by the fixture.
        self::getContainer()->get(RunCommit::class)->commit($state, $state, [RunEvent::forAppend($run, $state->turnNo, 'llm_step_completed', ['usage' => ['input_tokens' => 12000]])]);
        $this->assertSame(1, $this->afterTurnCount);
        $after = array_values(array_filter(
            $owner->getSent(),
            static fn ($envelope): bool => $envelope->getMessage() instanceof CompactRun
                || ($envelope->getMessage() instanceof DispatchCoordinationMessageDTO
                    && $envelope->getMessage()->message instanceof CompactRun),
        ));
        $this->assertCount(\count($before) + 1, $after);
        $message = $after[array_key_last($after)]->getMessage();
        if ($message instanceof DispatchCoordinationMessageDTO) {
            $message = $message->message;
        }
        $this->assertInstanceOf(CompactRun::class, $message);
        $this->assertSame('auto', $message->trigger);
    }

    private function seed(): string
    {
        $run = self::getContainer()->get(HatfieldSessionStore::class)->createSession('maintenance');
        $store = self::getContainer()->get(PreparedTransitionEventStoreInterface::class);
        PreparedEventStoreSeeder::appendMany($store, [
            RunEvent::forAppend($run, 0, 'run_started', ['payload' => ['messages' => [['role' => 'user', 'content' => [['type' => 'text', 'text' => 'First prompt']]]]]]),
            RunEvent::forAppend($run, 1, 'turn_advanced', ['turn_no' => 1, 'step_id' => 'step']),
            RunEvent::forAppend($run, 1, 'llm_step_completed', ['usage' => ['input_tokens' => 12000], 'assistant_message' => ['role' => 'assistant', 'content' => [['type' => 'text', 'text' => 'Useful work']]]]),
            RunEvent::forAppend($run, 1, 'history_position_set', ['position_turn_no' => 1]),
        ]);
        self::getContainer()->get(ActiveRunContextInterface::class)->loadRecovered(new RunState($run, RunStatus::Running, turnNo: 1, lastSeq: $store->latestSequenceFor($run), model: 'test-model'));

        return $run;
    }

    private function maintenanceHandler(TestLogger $logger): SessionMaintenanceHandler
    {
        $c = self::getContainer();

        return new SessionMaintenanceHandler($c->get(HistorySelectionServiceInterface::class), $c->get(SessionRepairServiceInterface::class), $this->sink,
            true, $logger, $c->get(ActiveRunContextInterface::class), $c->get(RunMessageProcessor::class), $c->get(OwnerRunInitializationMiddleware::class),
            $c->get(PendingTransitionRecovery::class), $c->get(DeferredSubagentBatchRepository::class), $c->get(SessionBootstrapProducer::class), $c->get(RunLockManager::class), $c->get(ApplicationDbTransactionInterface::class), $c->get(ClockInterface::class));
    }

    /** Cold history ending where the reported session stopped: a turn advanced after tools, its model step in flight. */
    private function seedInterruptedTurn(): string
    {
        $run = self::getContainer()->get(HatfieldSessionStore::class)->createSession('torn tail');
        PreparedEventStoreSeeder::appendMany(self::getContainer()->get(PreparedTransitionEventStoreInterface::class), [
            RunEvent::forAppend($run, 0, 'run_started', ['payload' => ['metadata' => ['model' => 'test-model'], 'messages' => [['role' => 'user', 'content' => [['type' => 'text', 'text' => 'First prompt']]]]]]),
            RunEvent::forAppend($run, 1, 'turn_advanced', ['turn_no' => 1, 'step_id' => 'step-1']),
            RunEvent::forAppend($run, 1, 'llm_step_completed', ['step_id' => 'step-1', 'assistant_message' => ['role' => 'assistant', 'content' => [['type' => 'text', 'text' => 'Useful work']]]]),
            RunEvent::forAppend($run, 2, 'turn_advanced', ['turn_no' => 2, 'step_id' => 'step-2']),
            RunEvent::forAppend($run, 2, 'history_position_set', ['position_turn_no' => 2]),
        ]);

        return $run;
    }

    private function archivePath(string $run): string
    {
        return self::getContainer()->get(HatfieldSessionStore::class)->resolveSessionsBasePath().'/'.$run.'/events.jsonl';
    }

    private function repairReply(string $run): RuntimeEvent
    {
        $replies = array_values(array_filter($this->sink->drain($run), static fn ($event): bool => RuntimeEventTypeEnum::SessionRepairCompleted->value === $event->type));
        $this->assertCount(1, $replies);

        return $replies[0];
    }

    private function assertNotAdmitted(string $run): void
    {
        try {
            self::getContainer()->get(ActiveRunContextInterface::class)->requireLoaded($run);
            $this->fail('Refused maintenance must not admit state.');
        } catch (RunContextNotLoadedException $exception) {
            $this->assertStringContainsString($run, $exception->getMessage());
        }
    }

    private function executionMessage(Envelope $envelope): object
    {
        $message = $envelope->getMessage();
        $this->assertNotInstanceOf(ExecuteToolCall::class, $message, 'Tool transport must carry references, not inline invocations.');
        if ($message instanceof ToolPayloadMessage) {
            $this->assertSame('call', $message->reference->kind);

            return self::getContainer()->get(ToolPayloadStoreInterface::class)->read($message->reference);
        }

        return $message;
    }

    private function completeExecution(Envelope $envelope, AbstractAgentBusMessage $result): void
    {
        $bus = self::getContainer()->get('agent.command.bus');
        $bus->dispatch($bus->dispatch($result)->with(new ReceivedStamp('run_control')));
    }
}
