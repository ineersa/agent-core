<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Agent\Execution;

use Doctrine\ORM\EntityManagerInterface;
use Ineersa\AgentCore\Application\Handler\RunLockManager;
use Ineersa\AgentCore\Application\Handler\ToolBatchCollector;
use Ineersa\AgentCore\Application\Pipeline\AgentRunner;
use Ineersa\AgentCore\Application\Pipeline\ApplyCommandHandler;
use Ineersa\AgentCore\Application\Pipeline\CommandMailboxPolicy;
use Ineersa\AgentCore\Application\Pipeline\ToolExecutionEndPayloadCodec;
use Ineersa\AgentCore\Application\Tool\StackToolExecutionContextAccessor;
use Ineersa\AgentCore\Application\Tool\ToolContext;
use Ineersa\AgentCore\Contract\AgentRunnerInterface;
use Ineersa\AgentCore\Contract\CommandStoreInterface;
use Ineersa\AgentCore\Contract\DTO\RunOperationalStatusDTO;
use Ineersa\AgentCore\Contract\EventStoreInterface;
use Ineersa\AgentCore\Contract\Hook\NullCancellationToken;
use Ineersa\AgentCore\Contract\RunOperationalStatusReaderInterface;
use Ineersa\AgentCore\Contract\Tool\ToolBatchStoreInterface;
use Ineersa\AgentCore\Contract\Tool\ToolCallException;
use Ineersa\AgentCore\Domain\Coordination\DTO\VerifiedTransitionDTO;
use Ineersa\AgentCore\Domain\Coordination\EnqueueCommandDTO;
use Ineersa\AgentCore\Domain\Event\EventFactory;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Domain\Extension\AfterTurnCommitEventSummary;
use Ineersa\AgentCore\Domain\Message\AgentMessage;
use Ineersa\AgentCore\Domain\Message\ApplyCommand;
use Ineersa\AgentCore\Domain\Message\ExecuteToolCall;
use Ineersa\AgentCore\Domain\Message\ToolCallResult;
use Ineersa\AgentCore\Domain\Run\RunState;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\AgentCore\Domain\Tool\DeferredToolCompletionOutcome;
use Ineersa\AgentCore\Schema\EventPayloadNormalizer;
use Ineersa\AgentCore\Tests\Support\PreparedEventStoreSeeder;
use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\AgentCore\Tests\Support\TestMessageBus;
use Ineersa\AgentCore\Tests\Support\TestToolBatchRegistration;
use Ineersa\CodingAgent\Agent\Artifact\AgentArtifactRegistry;
use Ineersa\CodingAgent\Agent\Artifact\AgentArtifactRetrievalService;
use Ineersa\CodingAgent\Agent\Artifact\AgentArtifactStatusEnum;
use Ineersa\CodingAgent\Agent\Artifact\AgentChildRunEventStoreFactory;
use Ineersa\CodingAgent\Agent\Artifact\AgentIdFactory;
use Ineersa\CodingAgent\Agent\Artifact\AgentRetrieveArgumentsDTO;
use Ineersa\CodingAgent\Agent\Artifact\ChildAwareEventStore;
use Ineersa\CodingAgent\Agent\Execution\AgentDepthGuard;
use Ineersa\CodingAgent\Agent\Execution\AgentResumeCommandReader;
use Ineersa\CodingAgent\Agent\Execution\AgentResumeExecutionService;
use Ineersa\CodingAgent\Agent\Execution\ChildRun\Contract\ChildRunIdentityDTO;
use Ineersa\CodingAgent\Agent\Execution\ChildRun\Contract\ChildRunTerminalOutcomeDTO;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Interruption\DeferredSubagentBatchInterruptionService;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Launch\DeferredSubagentBatchChildIntentDTO;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Launch\DeferredSubagentBatchIdentityFactory;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Launch\DeferredSubagentBatchLaunchStatusEnum;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Observation\ObserveDeferredSubagentBatchChildTurnHandler;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Observation\ObserveDeferredSubagentBatchChildTurnMessage;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Projection\DeferredSubagentChildLaunchStatusEnum;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Deferred\DeferredChildRunLifecycleProjectionDTO;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Deferred\DeferredSubagentInterruptionKindEnum;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Result\SubagentChildRunArtifactFinalizer;
use Ineersa\CodingAgent\Config\AgentsConfig;
use Ineersa\CodingAgent\Entity\DeferredSubagentBatch;
use Ineersa\CodingAgent\Entity\DeferredSubagentBatchRepository;
use Ineersa\CodingAgent\Entity\DeferredSubagentChild;
use Ineersa\CodingAgent\Entity\DeferredSubagentChildRepository;
use Ineersa\CodingAgent\Kernel;
use Ineersa\CodingAgent\Repository\RunOperationalProjectionRepository;
use Ineersa\CodingAgent\Repository\RunRelationshipReaderInterface;
use Ineersa\CodingAgent\Runtime\InProcess\InProcessAgentSessionClient;
use Ineersa\CodingAgent\Session\Contract\RunHistorySourceProviderInterface;
use Ineersa\CodingAgent\Session\Contract\RunSequenceAllocatorInterface;
use Ineersa\CodingAgent\Session\Event\ControllerSessionStartingEvent;
use Ineersa\CodingAgent\Session\FileRunSequenceAllocator;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Session\History\RunPresentationReader;
use Ineersa\CodingAgent\Session\SessionAgentArtifactPathResolver;
use Ineersa\CodingAgent\Tests\Support\HistoryEventStoreFactory;
use Ineersa\CodingAgent\Tests\Support\SqlLoggingKernel;
use Ineersa\CodingAgent\Tests\Support\StubRunRelationshipReader;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use Ineersa\CodingAgent\Tool\DTO\AgentResumeArgumentsDTO;
use Ineersa\Tui\Tests\Support\AgentTaskPresentationAssertionsTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\SharedLockInterface;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Focused eligibility coverage for agent_resume (no deferred wait / messenger loop).
 */
#[CoversClass(AgentResumeExecutionService::class)]
final class AgentResumeExecutionServiceTest extends IsolatedKernelTestCase
{
    use AgentTaskPresentationAssertionsTrait;

    public function testRejectsUnknownAgentId(): void
    {
        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('Unknown agent_id "otter-0001" in the current parent session.');

        $this->resume(
            parentRunId: $this->parentSession('unknown'),
            task: new AgentResumeArgumentsDTO(agent_id: 'otter-0001', task: 'continue'),
        );
    }

    public function testResumesChildWithUnmodifiedFollowUpAndPreservesHandoffHistory(): void
    {
        $parent = $this->parentSession('child-kind');
        $artifactId = 'agent_child_kind';
        $childRunId = 'child-child-kind';
        $this->seedTerminalChild(
            $parent,
            $artifactId,
            $childRunId,
            latestInputTokens: 10,
            contextWindow: 200_000,
            artifactStatus: AgentArtifactStatusEnum::Completed,
            agentName: 'worker',
        );
        $identity = new ChildRunIdentityDTO($parent, $childRunId, $artifactId, 'worker', 'implement slice');
        $inheritedHuman = 'Inherited requirement: preserve ownership'.str_repeat("\nInherited human detail.", 9)."\nInherited human final line.";
        $state = new RunState(
            runId: $childRunId,
            status: RunStatus::Completed,
            messages: [
                new AgentMessage('user', [['type' => 'text', 'text' => $inheritedHuman]]),
                new AgentMessage('assistant', [['type' => 'text', 'text' => 'Implementation handoff']]),
            ],
        );
        $originalMessages = $state->messages;
        $finalizer = self::getContainer()->get(SubagentChildRunArtifactFinalizer::class);
        $finalizer->apply(new ChildRunTerminalOutcomeDTO($identity, AgentArtifactStatusEnum::Completed, 'implemented slice'));
        $firstHandoffId = $this->registry()->listHandoffHistory($parent, $artifactId)[0]['id'];

        $commandBus = new TestMessageBus();
        $agentRunner = new AgentRunner($commandBus, self::getContainer()->get(SerializerInterface::class));

        $this->resume(
            parentRunId: $parent,
            task: new AgentResumeArgumentsDTO(agent_id: self::agentId($parent, $artifactId), task: 'Address review: fix ownership wording'),
            childRunId: $childRunId,
            agentRunner: $agentRunner,
            toolCallId: 'tc-child-resume-1',
        );

        $this->assertCount(1, $commandBus->messages);
        $command = $commandBus->messages[0];
        $this->assertInstanceOf(ApplyCommand::class, $command);
        $this->assertSame($childRunId, $command->runId());
        $followUpText = $command->payload['message']['content'][0]['text'];
        $this->assertSame('Address review: fix ownership wording', $followUpText);
        $this->assertSame('user', $command->payload['message']['role']);
        $this->assertSame(['agent_task' => ['artifact_id' => $artifactId]], $command->payload['message']['metadata']);

        $entry = $this->registry()->get($parent, $artifactId);
        $this->assertNotNull($entry);
        $this->assertSame($childRunId, $entry->agentRunId);
        $this->assertSame(AgentArtifactStatusEnum::Running, $entry->status);

        $mailbox = self::getContainer()->get(CommandMailboxPolicy::class);
        $handler = self::getContainer()->get(ApplyCommandHandler::class);
        $queued = $handler->handle($command, $state);
        $this->assertNotNull($queued->nextState);
        $enqueues = array_values(array_filter($queued->postCommitActions, static fn (object $action): bool => $action instanceof EnqueueCommandDTO));
        $this->assertCount(1, $enqueues);
        $enqueue = $enqueues[0];
        $this->assertInstanceOf(EnqueueCommandDTO::class, $enqueue);
        self::getContainer()->get(CommandStoreInterface::class)->enqueue($enqueue->command);
        $continued = $mailbox->applyPendingTurnStartCommands($queued->nextState);
        $state = $continued->state;
        $this->assertSame($originalMessages, \array_slice($state->messages, 0, 2));
        $this->assertSame($followUpText, $state->messages[2]->content[0]['text']);
        $this->assertSame([], $state->messages[0]->metadata);
        $this->assertAgentTaskPresentation([
            new RunEvent($childRunId, 0, 0, 'run_started', ['payload' => ['messages' => array_map(static fn (AgentMessage $message): array => $message->toArray(), $originalMessages)]]),
            ...new EventFactory()->eventsFromSpecs($childRunId, 0, 1, $continued->eventSpecs),
        ], $artifactId, $followUpText, $followUpText, $inheritedHuman);
        // Model execution is outside this proof. Finalize its deterministic review-fix result.
        $state = $state->with([
            'messages' => [...$state->messages, new AgentMessage('assistant', [['type' => 'text', 'text' => 'Review-fix handoff']])],
            'status' => RunStatus::Completed,
        ]);
        $finalizer->apply(new ChildRunTerminalOutcomeDTO($identity, AgentArtifactStatusEnum::Completed, 'review fixes applied'));

        $history = $this->registry()->listHandoffHistory($parent, $artifactId);
        $this->assertCount(2, $history);
        $secondHandoffId = $history[1]['id'];
        $this->assertSame($firstHandoffId, $history[0]['id']);
        $this->assertNotSame($firstHandoffId, $secondHandoffId);
        $this->assertStringContainsString('implemented slice', $this->registry()->readHandoffHistoryEntry($parent, $artifactId, $firstHandoffId));
        $this->assertStringContainsString('review fixes applied', $this->registry()->readHandoffHistoryEntry($parent, $artifactId, $secondHandoffId));

        $resumedEntry = $this->registry()->get($parent, $artifactId);
        $this->assertNotNull($resumedEntry);
        $this->assertSame($artifactId, $resumedEntry->artifactId);
        $this->assertSame($childRunId, $resumedEntry->agentRunId);
    }

    public function testHistoricalRegistryWithForkAndSubagentKindsHydratesRetrievesAndResumes(): void
    {
        $parent = $this->parentSession('historical-kinds');
        $this->seedTerminalChild($parent, 'agent_hist_fork', 'child-hist-fork', latestInputTokens: 10, contextWindow: 200_000, agentName: 'fork');
        $this->seedTerminalChild($parent, 'agent_hist_sub', 'child-hist-sub', latestInputTokens: 10, contextWindow: 200_000);
        // Registries written before forks were removed tag every entry with a kind discriminator;
        // older runs also recorded child_kind. Both keys must load as plain child entries.
        $path = self::getContainer()->get(SessionAgentArtifactPathResolver::class)->registryPath($parent);
        $stored = json_decode((string) file_get_contents($path), true, flags: \JSON_THROW_ON_ERROR);
        foreach ($stored['entries'] as $index => $entry) {
            $kind = 'agent_hist_fork' === $entry['artifact_id'] ? 'fork' : 'subagent';
            $stored['entries'][$index] += ['kind' => $kind, 'child_kind' => $kind];
        }
        file_put_contents($path, json_encode($stored, \JSON_THROW_ON_ERROR));
        $this->assertStringContainsString('"kind":"fork"', (string) file_get_contents($path));

        $entries = $this->registry()->list($parent);
        $this->assertSame(['agent_hist_fork', 'agent_hist_sub'], array_map(static fn ($entry): string => $entry->artifactId, $entries));
        $this->assertSame([AgentArtifactStatusEnum::Completed, AgentArtifactStatusEnum::Completed], array_map(static fn ($entry): AgentArtifactStatusEnum => $entry->status, $entries));

        $retrieval = new AgentArtifactRetrievalService(
            artifactRegistry: $this->registry(),
            presentationReader: self::getContainer()->get(RunPresentationReader::class),
            eventStore: $this->createStub(EventStoreInterface::class),
            logger: new NullLogger(),
            toolExecutionEndPayloadCodec: self::getContainer()->get(ToolExecutionEndPayloadCodec::class),
        );
        foreach (['agent_hist_fork' => 'child-hist-fork', 'agent_hist_sub' => 'child-hist-sub'] as $artifactId => $childRunId) {
            $metadata = $retrieval->retrieve($parent, new AgentRetrieveArgumentsDTO(agent_id: self::agentId($parent, $artifactId), mode: 'metadata'));
            $this->assertSame($childRunId, $retrieval->retrieve($parent, new AgentRetrieveArgumentsDTO(agent_id: self::agentId($parent, $artifactId), mode: 'debug'))['agent_run_id']);
            $this->assertSame('completed', $metadata['status']);
            $this->assertArrayNotHasKey('kind', $metadata);
        }

        $followUps = [];
        $agentRunner = $this->createMock(AgentRunnerInterface::class);
        $agentRunner->expects($this->once())->method('followUp')->willReturnCallback(static function (string $runId, AgentMessage $message) use (&$followUps): void {
            $followUps[$runId] = $message;
        });
        $this->resume(
            parentRunId: $parent,
            task: new AgentResumeArgumentsDTO(agent_id: self::agentId($parent, 'agent_hist_fork'), task: 'continue the historical child'),
            childRunId: 'child-hist-fork',
            agentRunner: $agentRunner,
            toolCallId: 'tc-historical-fork',
        );
        $this->assertSame('continue the historical child', $followUps['child-hist-fork']->content[0]['text']);
        $this->assertSame(AgentArtifactStatusEnum::Running, $this->registry()->get($parent, 'agent_hist_fork')?->status);
        $this->assertSame(AgentArtifactStatusEnum::Completed, $this->registry()->get($parent, 'agent_hist_sub')?->status);
    }

    public function testSubagentResumeKeepsRawFollowUpTaskText(): void
    {
        $parent = $this->parentSession('subagent-raw');
        $artifactId = 'agent_subagent_raw';
        $childRunId = 'child-subagent-raw';
        $this->seedTerminalChild($parent, $artifactId, $childRunId, latestInputTokens: 10, contextWindow: 200_000);

        $followUps = [];
        $agentRunner = $this->createMock(AgentRunnerInterface::class);
        $agentRunner->expects($this->once())
            ->method('followUp')
            ->willReturnCallback(static function (string $runId, AgentMessage $message) use (&$followUps): void {
                $followUps[$runId] = $message;
            });

        $this->resume(
            parentRunId: $parent,
            task: new AgentResumeArgumentsDTO(agent_id: self::agentId($parent, $artifactId), task: 'continue the scout notes'),
            childRunId: $childRunId,
            agentRunner: $agentRunner,
            toolCallId: 'tc-subagent-raw',
        );

        $this->assertSame('continue the scout notes', $followUps[$childRunId]->content[0]['text']);
    }

    public function testRejectsInFlightRunningArtifact(): void
    {
        $parent = $this->parentSession('running');
        $artifactId = 'agent_running';
        $childRunId = 'child-running';
        $this->registry()->create($parent, $artifactId, $childRunId, 'scout');
        $this->registry()->update($parent, $artifactId, status: AgentArtifactStatusEnum::Running);

        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('already in flight (status=running)');

        $this->resume(
            parentRunId: $parent,
            task: new AgentResumeArgumentsDTO(agent_id: self::agentId($parent, $artifactId), task: 'continue'),
            childRunId: $childRunId,
        );
    }

    public function testRejectsNeedsClarificationArtifact(): void
    {
        $parent = $this->parentSession('clarify');
        $artifactId = 'agent_clarify';
        $childRunId = 'child-clarify';
        $this->registry()->create($parent, $artifactId, $childRunId, 'scout');
        $this->registry()->update(
            $parent,
            $artifactId,
            status: AgentArtifactStatusEnum::NeedsClarification,
            needsClarification: 'need answer',
        );

        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('already in flight (status=needs_clarification)');

        $this->resume(
            parentRunId: $parent,
            task: new AgentResumeArgumentsDTO(agent_id: self::agentId($parent, $artifactId), task: 'continue'),
            childRunId: $childRunId,
        );
    }

    public function testRejectsChildMidCancellationFromOperationalStatus(): void
    {
        $parent = $this->parentSession('mid-cancel');
        $artifactId = 'agent-mid-cancel';
        $childRunId = 'child-mid-cancel';
        $this->seedTerminalChild($parent, $artifactId, $childRunId, latestInputTokens: 10, contextWindow: 200_000);
        $operationalStatusReader = $this->createMock(RunOperationalStatusReaderInterface::class);
        $operationalStatusReader->expects($this->once())
            ->method('findOperationalStatus')
            ->with($childRunId)
            ->willReturn(new RunOperationalStatusDTO(RunStatus::Cancelling, 1));

        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('mid-cancel and cannot be resumed yet');

        $this->resume(
            parentRunId: $parent,
            task: new AgentResumeArgumentsDTO(agent_id: self::agentId($parent, $artifactId), task: 'continue'),
            childRunId: $childRunId,
            operationalStatusReader: $operationalStatusReader,
        );
    }

    public function testRejectsRunningChildDespiteTerminalArtifact(): void
    {
        $parent = $this->parentSession('stale-child');
        $artifactId = 'agent_stale_child';
        $childRunId = 'child-stale-child';
        $this->seedTerminalChild($parent, $artifactId, $childRunId, latestInputTokens: 10, contextWindow: 200_000);
        $agentRunner = $this->createMock(AgentRunnerInterface::class);
        $agentRunner->expects($this->never())->method('followUp');

        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('is not terminal (status=running)');
        $this->resume(
            parentRunId: $parent,
            task: new AgentResumeArgumentsDTO(agent_id: self::agentId($parent, $artifactId), task: 'continue'),
            childRunId: $childRunId,
            runStatus: RunStatus::Running,
            agentRunner: $agentRunner,
        );
    }

    public function testRejectsOversizeContextWithUnknownWindowCutoff(): void
    {
        $parent = $this->parentSession('oversize-unknown-window');
        $artifactId = 'agent_oversize_unknown_window';
        $childRunId = 'child-oversize-unknown-window';
        $this->seedTerminalChild($parent, $artifactId, $childRunId, latestInputTokens: 200_000, contextWindow: null);

        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('threshold 200000');

        $this->resume(
            parentRunId: $parent,
            task: new AgentResumeArgumentsDTO(agent_id: self::agentId($parent, $artifactId), task: 'continue'),
            childRunId: $childRunId,
            runStatus: RunStatus::Completed,
        );
    }

    public function testRejectsOversizeContextAtSeventyFivePercentOfWindow(): void
    {
        $parent = $this->parentSession('oversize-window');
        $artifactId = 'agent_oversize_window';
        $childRunId = 'child-oversize-window';
        // 75% of a 240k window (180k) stays below the 200k absolute cap.
        $this->seedTerminalChild($parent, $artifactId, $childRunId, latestInputTokens: 180_000, contextWindow: 240_000);

        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('threshold 180000');

        $this->resume(
            parentRunId: $parent,
            task: new AgentResumeArgumentsDTO(agent_id: self::agentId($parent, $artifactId), task: 'continue'),
            childRunId: $childRunId,
            runStatus: RunStatus::Completed,
        );
    }

    public function testRejectsOversizeContextWhenLargeWindowIsCappedAtTwoHundredThousandTokens(): void
    {
        $parent = $this->parentSession('oversize-capped');
        $artifactId = 'agent_oversize_capped';
        $childRunId = 'child-oversize-capped';
        $this->seedTerminalChild($parent, $artifactId, $childRunId, latestInputTokens: 250_000, contextWindow: 1_050_000);

        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('threshold 200000');

        $this->resume(
            parentRunId: $parent,
            task: new AgentResumeArgumentsDTO(agent_id: self::agentId($parent, $artifactId), task: 'continue'),
            childRunId: $childRunId,
            runStatus: RunStatus::Completed,
        );
    }

    public function testResumesBelowTwoHundredThousandTokenCapWithLargeWindow(): void
    {
        $parent = $this->parentSession('below-cap');
        $artifactId = 'agent_below_cap';
        $childRunId = 'child-below-cap';
        $this->seedTerminalChild($parent, $artifactId, $childRunId, latestInputTokens: 199_999, contextWindow: 1_050_000);

        $agentRunner = $this->createMock(AgentRunnerInterface::class);
        $agentRunner->expects($this->once())->method('followUp');

        $this->resume(
            parentRunId: $parent,
            task: new AgentResumeArgumentsDTO(agent_id: self::agentId($parent, $artifactId), task: 'continue'),
            childRunId: $childRunId,
            agentRunner: $agentRunner,
        );

        $this->assertSame(AgentArtifactStatusEnum::Running, $this->registry()->get($parent, $artifactId)?->status);
    }

    public function testIndependentCallsResumeFailedAndCancelledArtifacts(): void
    {
        $parent = $this->parentSession('parallel');
        $failedArtifactId = 'agent_failed';
        $failedChildRunId = 'child-failed';
        $cancelledArtifactId = 'agent_cancelled';
        $cancelledChildRunId = 'child-cancelled';
        $this->seedTerminalChild($parent, $failedArtifactId, $failedChildRunId, latestInputTokens: 10, contextWindow: 200_000, artifactStatus: AgentArtifactStatusEnum::Failed);
        $this->seedTerminalChild($parent, $cancelledArtifactId, $cancelledChildRunId, latestInputTokens: 10, contextWindow: 200_000, artifactStatus: AgentArtifactStatusEnum::Cancelled);

        $followUps = [];
        $agentRunner = $this->createMock(AgentRunnerInterface::class);
        $agentRunner->expects($this->exactly(2))
            ->method('followUp')
            ->willReturnCallback(static function (string $runId, AgentMessage $message) use (&$followUps): void {
                $followUps[$runId] = $message;
            });

        $this->resume(
            parentRunId: $parent,
            task: new AgentResumeArgumentsDTO(agent_id: self::agentId($parent, $failedArtifactId), task: 'verify failure fix'),
            agentRunner: $agentRunner,
            toolCallId: 'tc-failed',
        );
        $this->resume(
            parentRunId: $parent,
            task: new AgentResumeArgumentsDTO(agent_id: self::agentId($parent, $cancelledArtifactId), task: 'continue cancellation-safe work'),
            agentRunner: $agentRunner,
            toolCallId: 'tc-cancelled',
        );

        $this->assertStringContainsString('verify failure fix', $followUps[$failedChildRunId]->content[0]['text']);
        $this->assertStringContainsString('continue cancellation-safe work', $followUps[$cancelledChildRunId]->content[0]['text']);
        $this->assertSame(AgentArtifactStatusEnum::Running, $this->registry()->get($parent, $failedArtifactId)?->status);
        $this->assertSame(AgentArtifactStatusEnum::Running, $this->registry()->get($parent, $cancelledArtifactId)?->status);

        $batch = self::getContainer()->get(DeferredSubagentBatchRepository::class)
            ->findByParentRunAndToolCall($parent, 'tc-failed');
        $this->assertNotNull($batch);
        $this->assertSame(DeferredSubagentBatchLaunchStatusEnum::Launched, $batch->launchStatus);
    }

    public function testRejectsNestedParentCaller(): void
    {
        $parent = $this->parentSession('nested');
        $artifactId = 'agent_nested';
        $childRunId = 'child-nested';
        $this->registry()->create($parent, $artifactId, $childRunId, 'scout');
        $this->registry()->update($parent, $artifactId, status: AgentArtifactStatusEnum::Completed, summary: 'done');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('is an agent child; nested launches are not supported');

        $this->resume(
            parentRunId: $parent,
            task: new AgentResumeArgumentsDTO(agent_id: self::agentId($parent, $artifactId), task: 'continue'),
            childRunId: $childRunId,
            relationshipReader: StubRunRelationshipReader::child($parent, 'grandparent'),
        );
    }

    public function testFollowUpFailureFailsTheInvocationAndLeavesTheChildAsItWas(): void
    {
        $parent = $this->parentSession('followup-fail');
        $artifactId = 'agent_followup_fail';
        $childRunId = 'child-followup-fail';
        $toolCallId = 'tc-followup-fail';
        $this->seedTerminalChild($parent, $artifactId, $childRunId, latestInputTokens: 10, contextWindow: 200_000);

        $childRow = self::getContainer()->get(DeferredSubagentChildRepository::class)->findRow($childRunId);
        $this->assertNotNull($childRow);

        $agentRunner = $this->createMock(AgentRunnerInterface::class);
        $agentRunner->expects($this->once())
            ->method('followUp')
            ->willThrowException(new \RuntimeException('follow_up boom'));

        try {
            $this->resume(
                parentRunId: $parent,
                task: new AgentResumeArgumentsDTO(agent_id: self::agentId($parent, $artifactId), task: 'continue'),
                childRunId: $childRunId,
                runStatus: RunStatus::Completed,
                agentRunner: $agentRunner,
                toolCallId: $toolCallId,
            );
            $this->fail('Expected ToolCallException');
        } catch (ToolCallException $e) {
            $this->assertStringContainsString('failed to follow_up', $e->getMessage());
        }

        $batch = self::getContainer()->get(DeferredSubagentBatchRepository::class)
            ->findByParentRunAndToolCall($parent, $toolCallId);
        $this->assertNotNull($batch);
        $this->assertSame(DeferredSubagentBatchLaunchStatusEnum::Failed, $batch->launchStatus);
        $this->assertSame($childRow, self::getContainer()->get(DeferredSubagentChildRepository::class)->findRow($childRunId));

        $entry = $this->registry()->get($parent, $artifactId);
        $this->assertNotNull($entry);
        // followUp failure reverts the Running mark back to the prior terminal status.
        $this->assertSame(AgentArtifactStatusEnum::Completed, $entry->status);
    }

    public function testLaunchSuccessPersistenceFailureLeavesDeferredResumeRecoverable(): void
    {
        $parent = $this->parentSession('launch-success-persist-failure');
        $artifactId = 'agent_launch_success_persist_failure';
        $childRunId = 'child-launch-success-persist-failure';
        $toolCallId = 'tc-launch-success-persist-failure';
        $this->seedTerminalChild($parent, $artifactId, $childRunId, latestInputTokens: 10, contextWindow: 200_000);

        $agentRunner = $this->createMock(AgentRunnerInterface::class);
        $agentRunner->expects($this->once())->method('followUp')->willReturnCallback(
            static function () use ($childRunId): void {
                self::getContainer()->get('doctrine')->getManager()->getConnection()->executeStatement(
                    'DELETE FROM deferred_subagent_child WHERE child_run_id = :child_run_id',
                    ['child_run_id' => $childRunId],
                );
            },
        );
        $logger = new TestLogger();

        $outcome = $this->resume(
            parentRunId: $parent,
            task: new AgentResumeArgumentsDTO(agent_id: self::agentId($parent, $artifactId), task: 'continue'),
            childRunId: $childRunId,
            agentRunner: $agentRunner,
            toolCallId: $toolCallId,
            logger: $logger,
        );

        $this->assertNotSame('', $outcome->deferredId);
        $batch = self::getContainer()->get(DeferredSubagentBatchRepository::class)
            ->findByParentRunAndToolCall($parent, $toolCallId);
        $this->assertNotNull($batch);
        $this->assertSame(DeferredSubagentBatchLaunchStatusEnum::Reserved, $batch->launchStatus);
        $this->assertSame('agent_resume.launch_success_persist_failed', $logger->records[0]['message'] ?? null);
        $this->assertSame($parent, $logger->records[0]['context']['session_id'] ?? null);
        $this->assertSame($toolCallId, $logger->records[0]['context']['tool_call_id'] ?? null);
    }

    public function testSameParentResumesItsOwnChildAfterControllerStartupCleanupAndAttach(): void
    {
        $parent = $this->parentSession('reattach');
        $artifactId = 'agent_reattach';
        $childRunId = 'child-reattach';
        $this->seedCompletedChildRun($parent, $artifactId, $childRunId);
        $siblingArtifactId = 'agent_reattach_sibling';
        $this->seedCompletedChildRun($parent, $siblingArtifactId, 'child-reattach-sibling');
        $reader = self::getContainer()->get(RunOperationalStatusReaderInterface::class);
        $this->assertSame(RunStatus::Completed, $reader->findOperationalStatus($childRunId)?->status);
        $launchLifetime = json_decode((string) file_get_contents($this->lifetimesPath($parent)), true, flags: \JSON_THROW_ON_ERROR)['artifact_lifetimes'][$artifactId];
        $this->assertNull($this->registry()->knownPriorLifetimeOf($parent, $artifactId), 'Before the reattach the child is of the current lifetime.');
        $commandBus = new TestMessageBus();
        $agentRunner = new AgentRunner($commandBus, self::getContainer()->get(SerializerInterface::class));

        // The actual controller startup disposal: the owner session's operational rows are cleared, then the
        // same parent attaches, which starts a new parent lifetime. Nothing recreates a terminal child's row.
        self::getContainer()->get(EventDispatcherInterface::class)->dispatch(new ControllerSessionStartingEvent($parent));
        $this->assertNull($reader->findOperationalStatus($childRunId));
        self::getContainer()->get(InProcessAgentSessionClient::class)->attach($parent);
        $this->assertFalse($this->registry()->belongsToCurrentParentLifetime($parent, $artifactId));
        $this->assertSame($launchLifetime, $this->registry()->knownPriorLifetimeOf($parent, $artifactId), 'Two distinct known lifetimes: positive evidence of an earlier one.');

        $this->resume(
            parentRunId: $parent,
            task: new AgentResumeArgumentsDTO(agent_id: self::agentId($parent, $artifactId), task: 'continue after reattach'),
            childRunId: $childRunId,
            agentRunner: $agentRunner,
            toolCallId: 'tc-reattach',
            operationalStatusReader: $reader,
            eventStore: self::getContainer()->get(AgentChildRunEventStoreFactory::class)->create($parent, $childRunId, $artifactId),
        );

        // The same child run continues under the same artifact; no replacement was launched.
        $this->assertCount(1, $commandBus->messages);
        $command = $commandBus->messages[0];
        $this->assertInstanceOf(ApplyCommand::class, $command);
        $this->assertSame($childRunId, $command->runId());
        $this->assertSame('continue after reattach', $command->payload['message']['content'][0]['text']);
        $entry = $this->registry()->get($parent, $artifactId);
        $this->assertNotNull($entry);
        $this->assertSame($artifactId, $entry->artifactId);
        $this->assertSame($childRunId, $entry->agentRunId);
        $this->assertSame(AgentArtifactStatusEnum::Running, $entry->status);
        // The continuation belongs to the current parent lifetime, so the live controls reach it; the
        // sibling that was not continued keeps its earlier binding.
        $this->assertTrue($this->registry()->belongsToCurrentParentLifetime($parent, $artifactId));
        $this->assertFalse($this->registry()->belongsToCurrentParentLifetime($parent, $siblingArtifactId));
    }

    #[DataProvider('reattachEvidenceGaps')]
    public function testReattachWithoutConsistentDurableTerminalEvidenceFailsClosed(string $gap, string $previous): void
    {
        $parent = $this->parentSession('reattach-gap');
        $artifactId = 'agent_reattach_gap';
        $childRunId = 'child-reattach-gap';
        $this->seedCompletedChildRun($parent, $artifactId, $childRunId, gap: $gap);
        $reader = self::getContainer()->get(RunOperationalStatusReaderInterface::class);
        self::getContainer()->get(EventDispatcherInterface::class)->dispatch(new ControllerSessionStartingEvent($parent));
        self::getContainer()->get(InProcessAgentSessionClient::class)->attach($parent);
        $runner = $this->createMock(AgentRunnerInterface::class);
        $runner->expects($this->never())->method('followUp');

        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('is unusable for resume');
        try {
            $this->resume(
                parentRunId: $parent,
                task: new AgentResumeArgumentsDTO(agent_id: self::agentId($parent, $artifactId), task: 'continue after reattach'),
                childRunId: $childRunId,
                agentRunner: $runner,
                toolCallId: 'tc-reattach-gap',
                operationalStatusReader: $reader,
                eventStore: self::getContainer()->get(AgentChildRunEventStoreFactory::class)->create($parent, $childRunId, $artifactId),
            );
        } catch (ToolCallException $exception) {
            $this->assertStringContainsString($previous, $exception->getPrevious()?->getMessage() ?? '');
            // A refused resume starts no continuation: the child keeps its earlier binding.
            $this->assertFalse($this->registry()->belongsToCurrentParentLifetime($parent, $artifactId));
            throw $exception;
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function reattachEvidenceGaps(): iterable
    {
        yield 'absent projection' => ['absent projection', 'status is unavailable'];
        yield 'nonterminal projection' => ['nonterminal projection', 'status is unavailable'];
        yield 'cancelling projection' => ['cancelling projection', 'status is unavailable'];
        yield 'terminal status mismatch' => ['terminal status mismatch', 'status is unavailable'];
        yield 'artifact mismatch' => ['artifact mismatch', 'status is unavailable'];
        yield 'foreign batch parent' => ['foreign batch parent', 'status is unavailable'];
        yield 'stale committed cursor' => ['stale committed cursor', 'status is not current'];
        yield 'empty canonical tail' => ['empty canonical tail', 'status is not current'];
    }

    public function testReattachDoesNotOverrideAStaleOperationalRow(): void
    {
        $parent = $this->parentSession('reattach-stale-row');
        $artifactId = 'agent_reattach_stale_row';
        $childRunId = 'child-reattach-stale-row';
        $this->seedCompletedChildRun($parent, $artifactId, $childRunId);
        $reader = self::getContainer()->get(RunOperationalStatusReaderInterface::class);
        self::getContainer()->get(EventDispatcherInterface::class)->dispatch(new ControllerSessionStartingEvent($parent));
        self::getContainer()->get(InProcessAgentSessionClient::class)->attach($parent);
        // A row that is present but behind the canonical tail wins over the consistent durable evidence and is refused as stale.
        self::getContainer()->get(RunOperationalProjectionRepository::class)
            ->replace(new RunState($childRunId, RunStatus::Completed, parentRunId: $parent, lastSeq: 4));
        $this->assertSame(4, $reader->findOperationalStatus($childRunId)?->lastEventSequence);
        $runner = $this->createMock(AgentRunnerInterface::class);
        $runner->expects($this->never())->method('followUp');

        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('is unusable for resume');
        try {
            $this->resume(
                parentRunId: $parent,
                task: new AgentResumeArgumentsDTO(agent_id: self::agentId($parent, $artifactId), task: 'continue after reattach'),
                childRunId: $childRunId,
                agentRunner: $runner,
                toolCallId: 'tc-reattach-stale-row',
                operationalStatusReader: $reader,
                eventStore: self::getContainer()->get(AgentChildRunEventStoreFactory::class)->create($parent, $childRunId, $artifactId),
            );
        } catch (ToolCallException $exception) {
            $this->assertStringContainsString('status is not current', $exception->getPrevious()?->getMessage() ?? '');
            throw $exception;
        }
    }

    public function testReattachKeepsTheOriginalCauseOfAFailingEvidenceRead(): void
    {
        $parent = $this->parentSession('reattach-unreadable');
        $artifactId = 'agent_reattach_unreadable';
        $childRunId = 'child-reattach-unreadable';
        $this->seedCompletedChildRun($parent, $artifactId, $childRunId);
        self::getContainer()->get(EventDispatcherInterface::class)->dispatch(new ControllerSessionStartingEvent($parent));
        self::getContainer()->get(InProcessAgentSessionClient::class)->attach($parent);
        self::getContainer()->get('doctrine')->getConnection()->executeStatement(
            'UPDATE deferred_subagent_child SET child_lifecycle_projection = ? WHERE child_run_id = ?', ['{"child_status": "not-a-status"}', $childRunId],
        );
        $runner = $this->createMock(AgentRunnerInterface::class);
        $runner->expects($this->never())->method('followUp');

        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('is unusable for resume');
        try {
            $this->resume(
                parentRunId: $parent,
                task: new AgentResumeArgumentsDTO(agent_id: self::agentId($parent, $artifactId), task: 'continue after reattach'),
                childRunId: $childRunId,
                agentRunner: $runner,
                toolCallId: 'tc-reattach-unreadable',
                operationalStatusReader: self::getContainer()->get(RunOperationalStatusReaderInterface::class),
                eventStore: self::getContainer()->get(AgentChildRunEventStoreFactory::class)->create($parent, $childRunId, $artifactId),
            );
        } catch (ToolCallException $exception) {
            // The projection read's own failure is the cause, not the generic missing-status refusal.
            $this->assertStringContainsString('Invalid deferred child lifecycle projection', $exception->getPrevious()?->getMessage() ?? '');
            throw $exception;
        }
    }

    #[DataProvider('unknownLifetimeEvidence')]
    public function testReattachWithUnknownLifetimeEvidenceFailsClosedWithoutMintingAnything(string $evidence): void
    {
        $parent = $this->parentSession('reattach-unknown-lifetime');
        $artifactId = 'agent_reattach_unknown_lifetime';
        $childRunId = 'child-reattach-unknown-lifetime';
        $this->seedCompletedChildRun($parent, $artifactId, $childRunId);
        $lifetimes = $this->lifetimesPath($parent);
        self::getContainer()->get(EventDispatcherInterface::class)->dispatch(new ControllerSessionStartingEvent($parent));
        self::getContainer()->get(InProcessAgentSessionClient::class)->attach($parent);
        $current = json_decode((string) file_get_contents($lifetimes), true, flags: \JSON_THROW_ON_ERROR);
        match ($evidence) {
            'missing metadata' => unlink($lifetimes),
            'corrupt metadata' => file_put_contents($lifetimes, '{not json'),
            'missing binding' => file_put_contents($lifetimes, json_encode(['current_id' => $current['current_id'], 'artifact_lifetimes' => []], \JSON_THROW_ON_ERROR)),
            'empty current lifetime' => file_put_contents($lifetimes, json_encode(['current_id' => '', 'artifact_lifetimes' => $current['artifact_lifetimes']], \JSON_THROW_ON_ERROR)),
            default => throw new \LogicException('Unknown evidence case.'),
        };
        $evidenceBefore = file_exists($lifetimes) ? file_get_contents($lifetimes) : null;
        $this->assertNull($this->registry()->knownPriorLifetimeOf($parent, $artifactId));
        $runner = $this->createMock(AgentRunnerInterface::class);
        $runner->expects($this->never())->method('followUp');

        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('is unusable for resume');
        try {
            $this->resume(
                parentRunId: $parent,
                task: new AgentResumeArgumentsDTO(agent_id: self::agentId($parent, $artifactId), task: 'continue after reattach'),
                childRunId: $childRunId,
                agentRunner: $runner,
                toolCallId: 'tc-reattach-unknown-lifetime',
                operationalStatusReader: self::getContainer()->get(RunOperationalStatusReaderInterface::class),
                eventStore: self::getContainer()->get(AgentChildRunEventStoreFactory::class)->create($parent, $childRunId, $artifactId),
            );
        } catch (ToolCallException $exception) {
            $this->assertStringContainsString('status is unavailable', $exception->getPrevious()?->getMessage() ?? '');
            // Unknown evidence is neither minted nor rewritten: a refused resume leaves the metadata exactly as found.
            $this->assertSame($evidenceBefore, file_exists($lifetimes) ? file_get_contents($lifetimes) : null);
            throw $exception;
        }
    }

    /** @return iterable<string, array{string}> */
    public static function unknownLifetimeEvidence(): iterable
    {
        yield 'missing metadata' => ['missing metadata'];
        yield 'corrupt metadata' => ['corrupt metadata'];
        yield 'missing binding' => ['missing binding'];
        yield 'empty current lifetime' => ['empty current lifetime'];
    }

    public function testContinuationIsNotDispatchedWhenTheLifetimeBindingFailsAndANewCallBindsFirst(): void
    {
        $parent = $this->parentSession('binding-fails');
        $artifactId = 'agent_binding_fails';
        $childRunId = 'child-binding-fails';
        $this->seedTerminalChild($parent, $artifactId, $childRunId, latestInputTokens: 10, contextWindow: 200_000);
        $lifetimes = $this->lifetimesPath($parent);
        // The binding write fails closed: its target is a directory.
        unlink($lifetimes);
        mkdir($lifetimes);
        $commandBus = new TestMessageBus();
        $agentRunner = new AgentRunner($commandBus, self::getContainer()->get(SerializerInterface::class));
        $task = new AgentResumeArgumentsDTO(agent_id: self::agentId($parent, $artifactId), task: 'continue');

        try {
            $this->resume(parentRunId: $parent, task: $task, childRunId: $childRunId, agentRunner: $agentRunner, toolCallId: 'tc-binding-fails');
            $this->fail('A continuation without its lifetime binding must not start.');
        } catch (ToolCallException $exception) {
            $this->assertStringContainsString('could not bind the continuation', $exception->getMessage());
            $this->assertStringContainsString('Failed to write agent parent lifetime', $exception->getPrevious()?->getMessage() ?? '');
        }
        $this->assertSame([], $commandBus->messages, 'Nothing is dispatched before the binding.');
        $this->assertSame(AgentArtifactStatusEnum::Completed, $this->registry()->get($parent, $artifactId)?->status, 'No stranded running artifact.');
        $this->assertDirectoryExists($lifetimes);
        $this->assertSame(DeferredSubagentBatchLaunchStatusEnum::Failed, self::getContainer()->get(DeferredSubagentBatchRepository::class)->findByParentRunAndToolCall($parent, 'tc-binding-fails')?->launchStatus);

        // The child is still resumable: a new call dispatches exactly once, bound first.
        rmdir($lifetimes);
        $this->resume(parentRunId: $parent, task: $task, childRunId: $childRunId, agentRunner: $agentRunner, toolCallId: 'tc-binding-works');
        $this->assertCount(1, $commandBus->messages);
        $this->assertSame($childRunId, $commandBus->messages[0]->runId());
        $this->assertTrue($this->registry()->belongsToCurrentParentLifetime($parent, $artifactId));
        $this->assertSame(AgentArtifactStatusEnum::Running, $this->registry()->get($parent, $artifactId)?->status);
    }

    public function testContinuationIsNotBoundNorDispatchedWhenTheRunningMarkFails(): void
    {
        $parent = $this->parentSession('running-mark-fails');
        $artifactId = 'agent_running_mark_fails';
        $childRunId = 'child-running-mark-fails';
        $this->seedTerminalChild($parent, $artifactId, $childRunId, latestInputTokens: 10, contextWindow: 200_000);
        $lifetimes = $this->lifetimesPath($parent);
        $lifetimesBefore = file_get_contents($lifetimes);
        // Registry reads keep working; the artifact write fails closed.
        $agentsDirectory = \dirname($lifetimes);
        chmod($agentsDirectory, 0o555);
        $commandBus = new TestMessageBus();
        $agentRunner = new AgentRunner($commandBus, self::getContainer()->get(SerializerInterface::class));
        $task = new AgentResumeArgumentsDTO(agent_id: self::agentId($parent, $artifactId), task: 'continue');

        try {
            $this->resume(parentRunId: $parent, task: $task, childRunId: $childRunId, agentRunner: $agentRunner, toolCallId: 'tc-running-mark-fails');
            $this->fail('A continuation that cannot be marked running must not start.');
        } catch (ToolCallException $exception) {
            $this->assertStringContainsString('could not mark the child running', $exception->getMessage());
            $this->assertNotNull($exception->getPrevious(), 'The actual write failure is preserved as the cause.');
        } finally {
            chmod($agentsDirectory, 0o755);
        }
        $this->assertSame([], $commandBus->messages);
        $this->assertSame(AgentArtifactStatusEnum::Completed, $this->registry()->get($parent, $artifactId)?->status);
        $this->assertSame($lifetimesBefore, file_get_contents($lifetimes), 'No binding without a started continuation.');

        // Once the write works again, a new call starts the continuation exactly once.
        $this->resume(parentRunId: $parent, task: $task, childRunId: $childRunId, agentRunner: $agentRunner, toolCallId: 'tc-running-mark-works');
        $this->assertCount(1, $commandBus->messages);
        $this->assertTrue($this->registry()->belongsToCurrentParentLifetime($parent, $artifactId));
        $this->assertSame(AgentArtifactStatusEnum::Running, $this->registry()->get($parent, $artifactId)?->status);
    }

    public function testMissingStatusInTheCurrentParentLifetimeStillFailsClosed(): void
    {
        $parent = $this->parentSession('reattach-same-lifetime');
        $artifactId = 'agent_reattach_same_lifetime';
        $childRunId = 'child-reattach-same-lifetime';
        $this->seedCompletedChildRun($parent, $artifactId, $childRunId);
        $reader = self::getContainer()->get(RunOperationalStatusReaderInterface::class);
        // The cleanup without a reattach: the child still belongs to the current parent lifetime.
        self::getContainer()->get(EventDispatcherInterface::class)->dispatch(new ControllerSessionStartingEvent($parent));
        $this->assertTrue($this->registry()->belongsToCurrentParentLifetime($parent, $artifactId));
        $runner = $this->createMock(AgentRunnerInterface::class);
        $runner->expects($this->never())->method('followUp');

        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('is unusable for resume');
        $this->resume(
            parentRunId: $parent,
            task: new AgentResumeArgumentsDTO(agent_id: self::agentId($parent, $artifactId), task: 'continue'),
            childRunId: $childRunId,
            agentRunner: $runner,
            toolCallId: 'tc-reattach-same-lifetime',
            operationalStatusReader: $reader,
            eventStore: self::getContainer()->get(AgentChildRunEventStoreFactory::class)->create($parent, $childRunId, $artifactId),
        );
    }

    public function testRejectsChildOfAnotherParent(): void
    {
        $owner = $this->parentSession('child-owner');
        $artifactId = 'agent_foreign_owner';
        $this->seedTerminalChild($owner, $artifactId, 'child-foreign-owner', latestInputTokens: 10, contextWindow: 200_000);
        $foreignAgentId = self::agentId($owner, $artifactId);
        $other = $this->parentSession('other-parent');
        $commandBus = new TestMessageBus();

        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage(\sprintf('Unknown agent_id "%s" in the current parent session.', $foreignAgentId));

        try {
            $this->resume(
                parentRunId: $other,
                task: new AgentResumeArgumentsDTO(agent_id: $foreignAgentId, task: 'continue'),
                childRunId: 'child-foreign-owner',
                agentRunner: new AgentRunner($commandBus, self::getContainer()->get(SerializerInterface::class)),
                toolCallId: 'tc-foreign-parent',
            );
        } catch (ToolCallException $exception) {
            $this->assertSame([], $commandBus->messages);
            throw $exception;
        }
    }

    public function testMissingOperationalStatusFailsClosed(): void
    {
        $parent = $this->parentSession('missing-status');
        $child = 'child-missing-status';
        $artifact = 'agent_missing_status';
        $this->seedTerminalChild($parent, $artifact, $child, latestInputTokens: 10, contextWindow: 200_000);
        $runner = $this->createMock(AgentRunnerInterface::class);
        $runner->expects($this->never())->method('followUp');
        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('is unusable for resume');
        $this->resume($parent, new AgentResumeArgumentsDTO(agent_id: self::agentId($parent, $artifact), task: 'continue'), agentRunner: $runner,
            operationalStatusReader: self::getContainer()->get(RunOperationalStatusReaderInterface::class));
    }

    public function testUnavailableOperationalStatusFailsClosed(): void
    {
        $parent = $this->parentSession('unavailable-status');
        $this->seedTerminalChild($parent, 'agent_unavailable', 'child-unavailable', latestInputTokens: 10, contextWindow: 200_000);
        $reader = $this->createMock(RunOperationalStatusReaderInterface::class);
        $reader->expects($this->once())->method('findOperationalStatus')->willThrowException(new \RuntimeException('projection unavailable'));
        $runner = $this->createMock(AgentRunnerInterface::class);
        $runner->expects($this->never())->method('followUp');
        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('is unusable for resume');
        $this->resume($parent, new AgentResumeArgumentsDTO(agent_id: self::agentId($parent, 'agent_unavailable'), task: 'continue'), agentRunner: $runner, operationalStatusReader: $reader);
    }

    public function testConfiguredOperationalReaderObservesTerminalStatusThenFreshRunningStatus(): void
    {
        $parent = $this->parentSession('fresh-status');
        $child = 'child-fresh-status';
        $artifact = 'agent_fresh_status';
        $this->seedTerminalChild($parent, $artifact, $child, latestInputTokens: 10, contextWindow: 200_000);
        $repository = self::getContainer()->get(RunOperationalProjectionRepository::class);
        $repository->replace(new RunState($child, RunStatus::Completed, parentRunId: $parent, lastSeq: 1));
        $reader = self::getContainer()->get(RunOperationalStatusReaderInterface::class);
        $runner = $this->createMock(AgentRunnerInterface::class);
        $runner->expects($this->once())->method('followUp')->with($child, $this->isInstanceOf(AgentMessage::class));
        $this->resume($parent, new AgentResumeArgumentsDTO(agent_id: self::agentId($parent, $artifact), task: 'continue'), agentRunner: $runner, operationalStatusReader: $reader);
        $this->registry()->update(parentRunId: $parent, artifactId: $artifact, status: AgentArtifactStatusEnum::Completed);
        self::getContainer()->get('doctrine')->getConnection()->executeStatement(
            'UPDATE run_operational_state SET status = ? WHERE run_id = ?', [RunStatus::Running->value, $child]);
        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('is not terminal (status=running)');
        // A later batch must re-run eligibility; reusing the launched invocation skips it.
        $this->resume($parent, new AgentResumeArgumentsDTO(agent_id: self::agentId($parent, $artifact), task: 'continue'), agentRunner: $runner, operationalStatusReader: $reader, toolCallId: 'tc-resume-2');
    }

    public function testCanonicalAppendWithoutProjectionPublicationRejectsResume(): void
    {
        $parent = $this->parentSession('behind-canonical');
        $child = 'child-behind-canonical';
        $artifact = 'agent_behind_canonical';
        $this->seedTerminalChild($parent, $artifact, $child, latestInputTokens: 10, contextWindow: 200_000);
        $readLog = new TestLogger();
        $factory = new AgentChildRunEventStoreFactory(
            self::getContainer()->get(SessionAgentArtifactPathResolver::class),
            self::getContainer()->get(EventPayloadNormalizer::class),
            self::getContainer()->get(LockFactory::class),
            $readLog,
            self::getContainer()->get(RunSequenceAllocatorInterface::class),
            presentations: HistoryEventStoreFactory::presentationFactory(),
            readLocks: new RunLockManager(self::getContainer()->get(LockFactory::class), lockKeyPrefix: 'hatfield-run-'));
        $store = $factory->create($parent, $child, $artifact);
        $history = [];
        for ($turn = 1; $turn <= 100; ++$turn) {
            $history[] = RunEvent::forAppend($child, $turn, 'turn_advanced');
        }
        PreparedEventStoreSeeder::appendMany($store, $history);
        $terminal = PreparedEventStoreSeeder::append($store, RunEvent::forAppend($child, 101, 'agent_end', ['status' => 'completed']));
        $repository = self::getContainer()->get(RunOperationalProjectionRepository::class);
        $repository->replace(new RunState($child, RunStatus::Completed, parentRunId: $parent, lastSeq: $terminal->seq));
        // Fault boundary: the next canonical append succeeds, but projection
        // publication never happens. Artifact and narrow status remain terminal.
        $newWork = PreparedEventStoreSeeder::append($store, RunEvent::forAppend($child, 2, 'turn_advanced'));
        $reader = self::getContainer()->get(RunOperationalStatusReaderInterface::class);
        $this->assertSame(RunStatus::Completed, $reader->findOperationalStatus($child)?->status);
        $this->assertGreaterThan($terminal->seq, $newWork->seq);
        $runner = $this->createMock(AgentRunnerInterface::class);
        $runner->expects($this->never())->method('followUp');
        $readLog->records = [];
        try {
            $this->resume($parent, new AgentResumeArgumentsDTO(agent_id: self::agentId($parent, $artifact), task: 'continue'),
                agentRunner: $runner, operationalStatusReader: $reader, eventStore: $store);
            $this->fail('A terminal projection behind canonical history must not authorize resume.');
        } catch (ToolCallException $e) {
            $this->assertStringContainsString('unusable for resume', $e->getMessage());
            $this->assertStringContainsString('not current; recovery required', $e->getPrevious()?->getMessage() ?? '');
        }
        $this->assertNull(self::getContainer()->get(DeferredSubagentBatchRepository::class)->findByParentRunAndToolCall($parent, 'tc-resume-1'));
        $reads = array_values(array_filter($readLog->records,
            static fn (array $record): bool => 'child_event_store.physical_read' === ($record['context']['event_type'] ?? null)));
        $this->assertCount(1, $reads);
        $read = $reads[0]['context'];
        $this->assertSame('reverseFor', $read['method']);
        $this->assertSame(1, $read['decoded_event_count']);
        $this->assertSame(8192, $read['archive_bytes_read']);
        $this->assertFalse($read['full_scan']);
        $path = self::getContainer()->get(SessionAgentArtifactPathResolver::class)->eventsPath($parent, $artifact);
        $this->assertGreaterThan($read['archive_bytes_read'], filesize($path));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testResumeAfterSettledTimeoutIgnoresPreviousTerminalTail(bool $completed): void
    {
        $c = self::getContainer();
        $parent = $this->parentSession('late timeout');
        $child = 'child-late-timeout';
        $artifact = 'agent_late_timeout';
        $this->registry()->create($parent, $artifact, $child, 'scout');
        $batches = $c->get(DeferredSubagentBatchRepository::class);
        $now = new \DateTimeImmutable();
        $batches->reserveBatch('old', $parent, 1, 'launch', 0, $now, new DeferredSubagentBatchChildIntentDTO(1, $child, $artifact, 'scout', 'inspect', 'test/model', 'medium'));
        $batches->applyLaunchSuccessState($parent, 'launch', 'old', $now);
        $batches->persistInterruptionIntent('old', DeferredSubagentInterruptionKindEnum::Timeout, $now, $batches->findByLifecycleId('old')->projectionVersion);
        $batches->markTerminalCompletionEnqueued('old', $now, $batches->findByLifecycleId('old')->projectionVersion);

        $store = $c->get(AgentChildRunEventStoreFactory::class)->create($parent, $child, $artifact);
        $end = PreparedEventStoreSeeder::append($store, RunEvent::forAppend($child, 1, 'agent_end', ['reason' => 'cancelled']));
        $c->get(RunOperationalProjectionRepository::class)->replace(new RunState($child, RunStatus::Cancelled, parentRunId: $parent, lastSeq: $end->seq));
        $this->registry()->update($parent, $artifact, status: AgentArtifactStatusEnum::Cancelled, summary: 'timed out');
        $c->get(ObserveDeferredSubagentBatchChildTurnHandler::class)(new ObserveDeferredSubagentBatchChildTurnMessage('old', 1, $child, RunStatus::Cancelled, 1, [new AfterTurnCommitEventSummary($end->seq, $end->type, $end->payload)]));
        $this->assertSame('cancelled', $batches->findByLifecycleId('old')->children[0]->terminalStatus, 'The stopped child is terminal without a repair.');

        $resume = $this->resume($parent, new AgentResumeArgumentsDTO(agent_id: self::agentId($parent, $artifact), task: 'continue'),
            operationalStatusReader: $c->get(RunOperationalStatusReaderInterface::class), eventStore: $store);
        // Cancellation may arrive before the new follow-up or after its own completion.
        if ($completed) {
            $end = PreparedEventStoreSeeder::append($store, RunEvent::forAppend($child, 2, 'agent_end', ['reason' => 'completed']));
        }
        $batch = $c->get(DeferredSubagentBatchInterruptionService::class)->claimInterruption($resume->deferredId, DeferredSubagentInterruptionKindEnum::ParentCancelled);
        $this->assertSame($completed ? null : DeferredSubagentInterruptionKindEnum::ParentCancelled, $batch->interruptionKind);
        $this->assertSame($end->seq, $batch->children[0]->childEventCursor);
        $this->assertSame($completed ? RunStatus::Completed : RunStatus::Running, $batch->children[0]->childLifecycleProjection->childStatus);
    }

    public function testActualTerminalTailAcceptsDespiteAllocationHoles(): void
    {
        $parent = $this->parentSession('allocation-holes');
        $child = 'child-allocation-holes';
        $artifact = 'agent_allocation_holes';
        $this->seedTerminalChild($parent, $artifact, $child, latestInputTokens: 10, contextWindow: 200_000);
        $store = self::getContainer()->get(AgentChildRunEventStoreFactory::class)->create($parent, $child, $artifact);
        $first = PreparedEventStoreSeeder::append($store, RunEvent::forAppend($child, 1, 'run_started'));
        $path = self::getContainer()->get(SessionAgentArtifactPathResolver::class)->eventsPath($parent, $artifact);
        $allocator = new FileRunSequenceAllocator();
        $allocator->allocateBlock(FileRunSequenceAllocator::counterPathForEventsLog($path), 5);
        $terminal = PreparedEventStoreSeeder::append($store, RunEvent::forAppend($child, 1, 'agent_end', ['status' => 'completed']));
        $this->assertSame($first->seq + 6, $terminal->seq);
        $allocated = $allocator->allocateBlock(FileRunSequenceAllocator::counterPathForEventsLog($path), 3);
        $this->assertGreaterThan($terminal->seq, $allocated[0]);
        $this->assertSame($terminal->seq, $store->latestSequenceFor($child));
        self::getContainer()->get(RunOperationalProjectionRepository::class)->replace(
            new RunState($child, RunStatus::Completed, parentRunId: $parent, lastSeq: $terminal->seq));
        $runner = $this->createMock(AgentRunnerInterface::class);
        $runner->expects($this->once())->method('followUp')->with($child, $this->isInstanceOf(AgentMessage::class));
        $outcome = $this->resume($parent, new AgentResumeArgumentsDTO(agent_id: self::agentId($parent, $artifact), task: 'continue'),
            agentRunner: $runner, operationalStatusReader: self::getContainer()->get(RunOperationalStatusReaderInterface::class), eventStore: $store);
        $this->assertNotNull(self::getContainer()->get(DeferredSubagentBatchRepository::class)->findByLifecycleId($outcome->deferredId));
    }

    public function testSameChildBatchDuplicatesRefuseBeforeReservationRegardlessOfArrivalOrder(): void
    {
        $parent = $this->parentSession('batch-dup');
        $artifact = 'agent_batch_dup';
        $child = 'child-batch-dup';
        $this->seedTerminalChild($parent, $artifact, $child, latestInputTokens: 10, contextWindow: 200_000);
        $followUps = 0;
        $runner = $this->createStub(AgentRunnerInterface::class);
        $runner->method('followUp')->willReturnCallback(static function () use (&$followUps): void {
            ++$followUps;
        });

        $this->seedTerminalChild($parent, 'agent_other', 'child-other', latestInputTokens: 10, contextWindow: 200_000);
        $stepId = 'dup-step';
        $store = self::getContainer()->get(ToolBatchStoreInterface::class);
        TestToolBatchRegistration::register(
            new ToolBatchCollector($store),
            $store,
            $parent,
            1,
            $stepId,
            [
                new ExecuteToolCall($parent, 1, $stepId, 1, hash('sha256', 'first'), 'resume-first', 'agent_resume', [
                    'agent_id' => self::agentId($parent, $artifact),
                    'task' => 'continue',
                ], 0, parentModel: 'test/model'),
                new ExecuteToolCall($parent, 1, $stepId, 1, hash('sha256', 'second'), 'resume-second', 'agent_resume', [
                    'agent_id' => self::agentId($parent, $artifact),
                    'task' => 'continue duplicate',
                ], 1, parentModel: 'test/model'),
                new ExecuteToolCall($parent, 1, $stepId, 1, hash('sha256', 'other'), 'resume-other', 'agent_resume', [
                    'agent_id' => self::agentId($parent, 'agent_other'),
                    'task' => 'other child',
                ], 2, parentModel: 'test/model'),
            ],
        );

        $context = new StackToolExecutionContextAccessor();
        $service = $this->service($runner, $parent, $context);
        $secondCall = new ExecuteToolCall($parent, 1, $stepId, 1, hash('sha256', 'second'), 'resume-second', 'agent_resume', [
            'agent_id' => self::agentId($parent, $artifact),
            'task' => 'continue duplicate',
        ], 1, parentModel: 'test/model');
        try {
            $context->with(new ToolContext($parent, 1, $secondCall->toolCallId, 'agent_resume', new NullCancellationToken(), 30, $secondCall->orderIndex, stepId: $stepId, parentModel: 'test/model'), static fn () => $service->resume($parent, self::getContainer()->get(SerializerInterface::class)->denormalize($secondCall->args, AgentResumeArgumentsDTO::class)));
            $second = null;
        } catch (\Throwable $error) {
            $second = $error;
        }
        $this->assertInstanceOf(ToolCallException::class, $second);
        $this->assertStringContainsString('Duplicate agent_resume', $second->getMessage());
        $this->assertSame(0, $followUps);
        $this->assertNull(self::getContainer()->get(DeferredSubagentBatchRepository::class)->findByParentRunAndToolCall($parent, 'resume-second'));

        $firstCall = new ExecuteToolCall($parent, 1, $stepId, 1, hash('sha256', 'first'), 'resume-first', 'agent_resume', [
            'agent_id' => self::agentId($parent, $artifact),
            'task' => 'continue',
        ], 0, parentModel: 'test/model');
        $first = $context->with(
            new ToolContext($parent, 1, 'resume-first', 'agent_resume', new NullCancellationToken(), 30, 0, stepId: $stepId, parentModel: 'test/model'),
            static fn () => $service->resume($parent, new AgentResumeArgumentsDTO(agent_id: self::agentId($parent, $artifact), task: 'continue')),
        );
        $this->assertSame(1, $followUps);
        $this->assertSame($first->deferredId, self::getContainer()->get(DeferredSubagentChildRepository::class)->findByChildRunId($child)?->batchLifecycleId);

        $otherCall = new ExecuteToolCall($parent, 1, $stepId, 1, hash('sha256', 'other'), 'resume-other', 'agent_resume', [
            'agent_id' => self::agentId($parent, 'agent_other'),
            'task' => 'other child',
        ], 2, parentModel: 'test/model');
        $other = $context->with(
            new ToolContext($parent, 1, 'resume-other', 'agent_resume', new NullCancellationToken(), 30, 2, stepId: $stepId, parentModel: 'test/model'),
            static fn () => $service->resume($parent, new AgentResumeArgumentsDTO(agent_id: self::agentId($parent, 'agent_other'), task: 'other child')),
        );
        $this->assertSame(2, $followUps);
        $this->assertNotSame($first->deferredId, $other->deferredId);

        // Completing the winner does not make the same-batch duplicate eligible.
        self::getContainer()->get(AgentArtifactRegistry::class)->update($parent, $artifact, status: AgentArtifactStatusEnum::Completed, summary: 'done again');
        try {
            $context->with(new ToolContext($parent, 1, $secondCall->toolCallId, 'agent_resume', new NullCancellationToken(), 30, $secondCall->orderIndex, stepId: $stepId, parentModel: 'test/model'), static fn () => $service->resume($parent, self::getContainer()->get(SerializerInterface::class)->denormalize($secondCall->args, AgentResumeArgumentsDTO::class)));
            $replay = null;
        } catch (\Throwable $error) {
            $replay = $error;
        }
        $this->assertInstanceOf(ToolCallException::class, $replay);
        $this->assertStringContainsString('Duplicate agent_resume', $replay->getMessage());
        $this->assertSame(2, $followUps);

        // A later tool batch may resume the same child again.
        $later = $this->resume($parent, new AgentResumeArgumentsDTO(agent_id: self::agentId($parent, $artifact), task: 'later batch'), agentRunner: $runner, toolCallId: 'resume-later');
        $this->assertSame(3, $followUps);
        $this->assertSame($later->deferredId, self::getContainer()->get(DeferredSubagentChildRepository::class)->findByChildRunId($child)?->batchLifecycleId);
    }

    public function testQueuedFollowUpDoesNotAdmitSameBatchDuplicate(): void
    {
        $parent = $this->parentSession('queued-dup');
        $artifact = 'agent_queued_dup';
        $child = 'child-queued-dup';
        $this->seedTerminalChild($parent, $artifact, $child, latestInputTokens: 10, contextWindow: 200_000);
        $commandBus = new TestMessageBus();
        $agentRunner = new AgentRunner($commandBus, self::getContainer()->get(SerializerInterface::class));
        $stepId = 'queued-dup-step';
        $store = self::getContainer()->get(ToolBatchStoreInterface::class);
        TestToolBatchRegistration::register(
            new ToolBatchCollector($store),
            $store,
            $parent,
            1,
            $stepId,
            [
                new ExecuteToolCall($parent, 1, $stepId, 1, hash('sha256', 'q1'), 'resume-q1', 'agent_resume', [
                    'agent_id' => self::agentId($parent, $artifact),
                    'task' => 'continue',
                ], 0, parentModel: 'test/model'),
                new ExecuteToolCall($parent, 1, $stepId, 1, hash('sha256', 'q2'), 'resume-q2', 'agent_resume', [
                    'agent_id' => self::agentId($parent, $artifact),
                    'task' => 'duplicate',
                ], 1, parentModel: 'test/model'),
            ],
        );

        $context = new StackToolExecutionContextAccessor();
        $service = $this->service($agentRunner, $parent, $context);
        $winnerCall = new ExecuteToolCall($parent, 1, $stepId, 1, hash('sha256', 'q1'), 'resume-q1', 'agent_resume', [
            'agent_id' => self::agentId($parent, $artifact),
            'task' => 'continue',
        ], 0, parentModel: 'test/model');
        $winner = $context->with(
            new ToolContext($parent, 1, 'resume-q1', 'agent_resume', new NullCancellationToken(), 30, 0, stepId: $stepId, parentModel: 'test/model'),
            static fn () => $service->resume($parent, new AgentResumeArgumentsDTO(agent_id: self::agentId($parent, $artifact), task: 'continue')),
        );
        $this->assertCount(1, $commandBus->messages);
        $command = $commandBus->messages[0];
        $this->assertInstanceOf(ApplyCommand::class, $command);
        $state = new RunState(runId: $child, status: RunStatus::Completed, messages: [
            new AgentMessage('assistant', [['type' => 'text', 'text' => 'prior handoff']]),
        ]);
        $queued = self::getContainer()->get(ApplyCommandHandler::class)->handle($command, $state);
        $this->assertNotNull($queued->nextState);
        // Hold AdvanceRun/observation: only enqueue the follow_up command.
        $enqueues = array_values(array_filter($queued->postCommitActions, static fn (object $action): bool => $action instanceof EnqueueCommandDTO));
        $this->assertCount(1, $enqueues);
        self::getContainer()->get(CommandStoreInterface::class)->enqueue($enqueues[0]->command);

        $duplicateCall = new ExecuteToolCall($parent, 1, $stepId, 1, hash('sha256', 'q2'), 'resume-q2', 'agent_resume', [
            'agent_id' => self::agentId($parent, $artifact),
            'task' => 'duplicate',
        ], 1, parentModel: 'test/model');
        try {
            $context->with(new ToolContext($parent, 1, $duplicateCall->toolCallId, 'agent_resume', new NullCancellationToken(), 30, $duplicateCall->orderIndex, stepId: $stepId, parentModel: 'test/model'), static fn () => $service->resume($parent, self::getContainer()->get(SerializerInterface::class)->denormalize($duplicateCall->args, AgentResumeArgumentsDTO::class)));
            $duplicate = null;
        } catch (\Throwable $error) {
            $duplicate = $error;
        }
        $this->assertInstanceOf(ToolCallException::class, $duplicate);
        $this->assertStringContainsString('Duplicate agent_resume', $duplicate->getMessage());
        $this->assertSame($winner->deferredId, self::getContainer()->get(DeferredSubagentChildRepository::class)->findByChildRunId($child)?->batchLifecycleId);
        $this->assertNull(self::getContainer()->get(DeferredSubagentBatchRepository::class)->findByParentRunAndToolCall($parent, 'resume-q2'));
        $this->assertCount(1, $commandBus->messages);
    }

    public function testSameResumeIntentRedispatchesOneStableFollowUpCommand(): void
    {
        $parent = $this->parentSession('stable-resume');
        $artifact = 'agent_stable_resume';
        $child = 'child-stable-resume';
        $this->seedTerminalChild($parent, $artifact, $child, latestInputTokens: 10, contextWindow: 200_000);
        $context = new StackToolExecutionContextAccessor();
        $commands = new TestMessageBus();
        $batches = self::getContainer()->get(DeferredSubagentBatchRepository::class);
        $canonicalStore = self::getContainer()->get(ChildAwareEventStore::class);
        $events = $this->createConfiguredStub(EventStoreInterface::class, ['latestSequenceFor' => 1]);
        $events->method('reverseFor')->willReturnCallback($canonicalStore->reverseFor(...));
        $events->method('rangeFor')->willReturnCallback($canonicalStore->rangeFor(...));
        $status = RunStatus::Completed;
        $statuses = $this->createStub(RunOperationalStatusReaderInterface::class);
        $statuses->method('findOperationalStatus')->willReturnCallback(static function () use (&$status): RunOperationalStatusDTO { return new RunOperationalStatusDTO($status, 1); });
        $service = new AgentResumeExecutionService(
            artifactRegistry: $this->registry(),
            batchRepository: $batches,
            childRepository: self::getContainer()->get(DeferredSubagentChildRepository::class),
            identityFactory: new DeferredSubagentBatchIdentityFactory(),
            commandBus: $commands,
            operationalStatusReader: $statuses,
            eventStore: $events,
            runLockManager: self::getContainer()->get(RunLockManager::class),
            relationshipReader: StubRunRelationshipReader::topLevel($parent),
            depthGuard: new AgentDepthGuard(),
            contextAccessor: $context,
            agentsConfig: new AgentsConfig(),
            logger: new NullLogger(),
            toolBatches: self::getContainer()->get(ToolBatchStoreInterface::class),
            normalizer: self::getContainer()->get(SerializerInterface::class),
            denormalizer: self::getContainer()->get(SerializerInterface::class),
            validator: self::getContainer()->get(ValidatorInterface::class),
            resumeCommands: new AgentResumeCommandReader($events, self::getContainer()->get(RunHistorySourceProviderInterface::class)),
        );
        $step = 'stable-resume-step';
        $call = new ExecuteToolCall($parent, 1, $step, 1, hash('sha256', 'stable'), 'resume-stable', 'agent_resume', ['agent_id' => self::agentId($parent, $artifact), 'task' => 'continue'], 0, parentModel: 'test/model');
        TestToolBatchRegistration::register(new ToolBatchCollector(self::getContainer()->get(ToolBatchStoreInterface::class)), self::getContainer()->get(ToolBatchStoreInterface::class), $parent, 1, $step, [$call]);
        $invoke = static fn () => $context->with(new ToolContext($parent, 1, 'resume-stable', 'agent_resume', new NullCancellationToken(), 30, 0, stepId: $step, parentModel: 'test/model'), static fn () => $service->resume($parent, new AgentResumeArgumentsDTO(agent_id: self::agentId($parent, $artifact), task: 'continue')));
        $first = $invoke();
        // Simulate process loss after dispatch, before local launch-success persistence.
        self::getContainer()->get(EntityManagerInterface::class)->getConnection()->executeStatement("UPDATE deferred_subagent_batch SET launch_status = 'reserved' WHERE lifecycle_id = ?", [$first->deferredId]);
        $second = $invoke();
        $this->assertSame($first->deferredId, $second->deferredId);
        $this->assertCount(2, $commands->messages);
        [$original, $replayed] = $commands->messages;
        $this->assertInstanceOf(ApplyCommand::class, $original);
        $this->assertEquals($original, $replayed);
        $this->assertSame('follow_up', $original->kind);
        $state = new RunState($child, RunStatus::Completed);
        $handler = self::getContainer()->get(ApplyCommandHandler::class);
        $store = self::getContainer()->get(CommandStoreInterface::class);
        foreach ([$original, $replayed] as $command) {
            $transition = $handler->handle($command, $state);
            foreach ($transition->postCommitActions as $action) {
                if ($action instanceof EnqueueCommandDTO) {
                    $store->enqueue($action->command);
                }
            }
        }
        $continued = self::getContainer()->get(CommandMailboxPolicy::class)->applyPendingTurnStartCommands($state);
        $this->assertCount(1, $continued->state->messages);
        $this->assertSame('continue', $continued->state->messages[0]->content[0]['text']);

        // The mailbox has consumed the command, but its exact canonical identity
        // still proves that this resume started even if the local write was lost.
        PreparedEventStoreSeeder::appendMany($canonicalStore, (new EventFactory())->eventsFromSpecs($child, 2, 2, $continued->eventSpecs));
        $status = RunStatus::Running;
        $connection = self::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $connection->executeStatement("UPDATE deferred_subagent_batch SET launch_status = 'reserved' WHERE lifecycle_id = ?", [$first->deferredId]);
        // An old canonical command proves the earlier start; it never rebinds that activity to a newer parent lifetime.
        $this->registry()->beginParentLifetime($parent);
        $this->assertSame($first->deferredId, $invoke()->deferredId);
        $this->assertCount(2, $commands->messages);
        $this->assertSame(DeferredSubagentBatchLaunchStatusEnum::Launched, $batches->findByLifecycleId($first->deferredId)->launchStatus);
        $this->assertFalse($this->registry()->belongsToCurrentParentLifetime($parent, $artifact));

        // Finishing the associated execution does not authorize another follow_up.
        PreparedEventStoreSeeder::append($canonicalStore, RunEvent::forAppend($child, 2, 'agent_end', ['status' => 'completed']));
        $status = RunStatus::Completed;
        $connection->executeStatement("UPDATE deferred_subagent_batch SET launch_status = 'reserved' WHERE lifecycle_id = ?", [$first->deferredId]);
        $this->assertSame($first->deferredId, $invoke()->deferredId);
        $this->assertCount(2, $commands->messages);

        $this->registry()->update($parent, $artifact, AgentArtifactStatusEnum::Completed);
        $later = new ExecuteToolCall($parent, 1, 'later-resume-step', 1, 'later-key', 'resume-later', 'agent_resume', ['agent_id' => self::agentId($parent, $artifact), 'task' => 'continue later'], 0, parentModel: 'test/model');
        TestToolBatchRegistration::register(new ToolBatchCollector(self::getContainer()->get(ToolBatchStoreInterface::class)), self::getContainer()->get(ToolBatchStoreInterface::class), $parent, 1, 'later-resume-step', [$later]);
        $laterOutcome = $context->with(new ToolContext($parent, 1, 'resume-later', 'agent_resume', new NullCancellationToken(), 30, 0, stepId: 'later-resume-step', parentModel: 'test/model'), static fn () => $service->resume($parent, new AgentResumeArgumentsDTO(agent_id: self::agentId($parent, $artifact), task: 'continue later')));
        $this->assertNotSame($first->deferredId, $laterOutcome->deferredId);
        $this->assertCount(3, $commands->messages);
        $this->assertNotSame($original->idempotencyKey(), $commands->messages[2]->idempotencyKey());
    }

    public function testWinnerSelectionReadsMixedSiblingCallsInOneBoundedPass(): void
    {
        $runner = $this->createStub(AgentRunnerInterface::class);
        $followUps = [];
        $runner->method('followUp')->willReturnCallback(static function (string $runId, AgentMessage $message) use (&$followUps): void {
            $followUps[] = $runId;
        });

        $soloParent = $this->parentSession('solo-batch');
        $this->seedTerminalChild($soloParent, 'agent_solo', 'child-solo', latestInputTokens: 10, contextWindow: 200_000);
        $soloWinner = $this->batchCall($soloParent, 'solo-step', 'solo-winner', 0, ['agent_id' => self::agentId($soloParent, 'agent_solo'), 'task' => 'continue']);
        $this->registerBatch($soloParent, 'solo-step', [$soloWinner]);

        $parent = $this->parentSession('mixed-batch');
        $this->seedTerminalChild($parent, 'agent_mixed', 'child-mixed', latestInputTokens: 10, contextWindow: 200_000);
        $this->seedTerminalChild($parent, 'agent_other', 'child-other', latestInputTokens: 10, contextWindow: 200_000);
        $step = 'mixed-step';
        $read = $this->batchCall($parent, $step, 'mixed-read', 0, ['path' => 'README.md'], toolName: 'read');
        $mixed = self::agentId($parent, 'agent_mixed');
        $winner = $this->batchCall($parent, $step, 'mixed-winner', 9, ['agent_id' => $mixed, 'task' => 'continue']);
        $alias = $this->batchCall($parent, $step, 'mixed-alias', 10, ['agent_id' => $mixed, 'task' => 'again']);
        $other = $this->batchCall($parent, $step, 'mixed-other', 11, ['agent_id' => self::agentId($parent, 'agent_other'), 'task' => 'other child']);
        $this->registerBatch($parent, $step, [
            $read,
            // Malformed arguments: missing and blank task, a missing, blank or
            // malformed agent_id, and the removed artifact/run selectors.
            $this->batchCall($parent, $step, 'mixed-missing-task', 1, ['agent_id' => $mixed]),
            $this->batchCall($parent, $step, 'mixed-blank-task', 2, ['agent_id' => $mixed, 'task' => '  ']),
            $this->batchCall($parent, $step, 'mixed-missing-id', 4, ['task' => 'continue']),
            $this->batchCall($parent, $step, 'mixed-artifact-id', 5, ['agent_id' => 'agent_mixed', 'task' => 'continue']),
            $this->batchCall($parent, $step, 'mixed-unsafe', 6, ['agent_id' => '../'.$mixed, 'task' => 'continue']),
            $this->batchCall($parent, $step, 'mixed-removed-selectors', 7, ['artifact_id' => 'agent_mixed', 'agent_run_id' => 'child-mixed', 'task' => 'continue']),
            $this->batchCall($parent, $step, 'mixed-blank-id', 8, ['agent_id' => '  ', 'task' => 'continue']),
            // Unresolvable target: a well-formed handle this parent never assigned.
            $this->batchCall($parent, $step, 'mixed-unknown', 3, ['agent_id' => (new AgentIdFactory())->forPosition($parent, 2), 'task' => 'continue']),
            $winner,
            $alias,
            $other,
        ]);
        // A completed sibling result body must stay out of winner selection.
        $this->collectResult(new ToolCallResult($parent, 1, $step, 1, 'mixed-read', 'mixed-read', 0, str_repeat('result body ', 64)));

        $context = new StackToolExecutionContextAccessor();
        $service = $this->service($runner, $parent, $context);
        $sql = self::getContainer()->get('test.sql_logger');

        // Each parent registry read acquires the registry lock once. For this
        // refusal only, hand out real locks that log their acquisitions.
        $realLocks = self::getContainer()->get(LockFactory::class);
        $lockLog = new TestLogger();
        $locks = $this->createMock(LockFactory::class);
        $locks->expects($this->exactly(2))->method('createLock')->with('hatfield-agent-artifacts-'.$parent)
            ->willReturnCallback(static function (string $resource) use ($realLocks, $lockLog): SharedLockInterface {
                $lock = $realLocks->createLock($resource);
                \assert($lock instanceof LoggerAwareInterface);
                $lock->setLogger($lockLog);

                return $lock;
            });
        $refusalRegistry = new AgentArtifactRegistry(
            self::getContainer()->get(SessionAgentArtifactPathResolver::class),
            self::getContainer()->get(SerializerInterface::class),
            self::getContainer()->get(ValidatorInterface::class),
            $locks,
        );
        $logger = new TestLogger();
        $refusalService = $this->service($runner, $parent, $context, $logger, $refusalRegistry);

        $sql->records = [];
        $refused = $this->invokeBatchCall($refusalService, $context, $alias);
        $refusalReads = $this->selects($sql);
        $this->assertInstanceOf(ToolCallException::class, $refused);
        $this->assertStringContainsString(\sprintf('Duplicate agent_resume for child "%s"', $mixed), $refused->getMessage());
        $this->assertSame([], $followUps);
        $this->assertNull(self::getContainer()->get(DeferredSubagentBatchRepository::class)->findByParentRunAndToolCall($parent, 'mixed-alias'));
        // One read resolves the call's own agent_id; winner selection adds one
        // indexed read for all siblings, not one per candidate.
        $acquired = array_filter($lockLog->records, static fn (array $record): bool => str_starts_with($record['message'], 'Successfully acquired'));
        $this->assertCount(2, $acquired);
        // One schedule read plus one bulk invocation read, never one per sibling.
        $this->assertCount(1, preg_grep('/^SELECT \* FROM tool_batch_call /', $refusalReads), implode("\n", $refusalReads));
        $this->assertSame([], preg_grep('/FROM tool_batch_call .* AND tool_call_id = \?/', $refusalReads));
        $this->assertSame([], preg_grep('/SELECT \*[^;]*FROM tool_batch_result|body_reference_json[^;]*FROM tool_batch_result/', $refusalReads));
        $skipped = array_count_values(array_column(array_column($logger->records, 'context'), 'event_type'));
        $this->assertSame(['agent_resume.batch_sibling_args_unreadable' => 7, 'agent_resume.batch_sibling_identity_unresolved' => 1], $skipped);

        $soloContext = new StackToolExecutionContextAccessor();
        $soloService = $this->service($runner, $soloParent, $soloContext);
        $sql->records = [];
        $this->assertInstanceOf(DeferredToolCompletionOutcome::class, $this->invokeBatchCall($soloService, $soloContext, $soloWinner));
        $soloReads = $this->selects($sql);

        $sql->records = [];
        $launched = $this->invokeBatchCall($service, $context, $winner);
        $this->assertInstanceOf(DeferredToolCompletionOutcome::class, $launched);
        $mixedReads = $this->selects($sql);
        $this->assertCount(\count($soloReads), $mixedReads, "One sibling:\n".implode("\n", $soloReads)."\n\nMixed siblings:\n".implode("\n", $mixedReads));
        $this->assertSame([], preg_grep('/SELECT \*[^;]*FROM tool_batch_result|body_reference_json[^;]*FROM tool_batch_result/', $mixedReads));
        $this->assertSame(['child-solo', 'child-mixed'], $followUps);
        $this->assertSame($launched->deferredId, self::getContainer()->get(DeferredSubagentChildRepository::class)->findByChildRunId('child-mixed')?->batchLifecycleId);

        // The duplicate stays refused after the winner launched, and redelivery never relaunches.
        $replayed = $this->invokeBatchCall($service, $context, $alias);
        $this->assertInstanceOf(ToolCallException::class, $replayed);
        $this->assertStringContainsString('Duplicate agent_resume', $replayed->getMessage());
        $redelivered = $this->invokeBatchCall($service, $context, $winner);
        $this->assertInstanceOf(DeferredToolCompletionOutcome::class, $redelivered);
        $this->assertSame($launched->deferredId, $redelivered->deferredId);
        $this->assertSame(['child-solo', 'child-mixed'], $followUps);

        $otherOutcome = $this->invokeBatchCall($service, $context, $other);
        $this->assertInstanceOf(DeferredToolCompletionOutcome::class, $otherOutcome);
        $this->assertSame(['child-solo', 'child-mixed', 'child-other'], $followUps);
    }

    /** @return iterable<string, array{string, string}> */
    public static function corruptSiblingRows(): iterable
    {
        yield 'mode differs from payload' => ['mode', 'Stored tool batch call type or mode is invalid.'];
        yield 'reference identity differs from row' => ['reference', 'Stored tool batch data reference identity is invalid.'];
        yield 'reference points at a missing body' => ['body', 'Active tool data is missing.'];
    }

    #[DataProvider('corruptSiblingRows')]
    public function testCorruptLaterSiblingFailsWinnerSelectionBeforeReservation(string $corruption, string $message): void
    {
        $parent = $this->parentSession('corrupt-sibling-'.$corruption);
        $this->seedTerminalChild($parent, 'agent_corrupt', 'child-corrupt', latestInputTokens: 10, contextWindow: 200_000);
        $step = 'corrupt-step';
        $winner = $this->batchCall($parent, $step, 'corrupt-winner', 0, ['agent_id' => self::agentId($parent, 'agent_corrupt'), 'task' => 'continue']);
        $this->registerBatch($parent, $step, [
            $winner,
            $this->batchCall($parent, $step, 'corrupt-later', 1, ['path' => 'README.md'], toolName: 'read'),
        ]);
        $connection = self::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $where = ['run_id' => $parent, 'tool_call_id' => 'corrupt-later'];
        $reference = json_decode((string) $connection->fetchOne('SELECT body_reference_json FROM tool_batch_call WHERE run_id = ? AND tool_call_id = ?', [$parent, 'corrupt-later']), true, 512, \JSON_THROW_ON_ERROR);
        match ($corruption) {
            'mode' => $connection->update('tool_batch_call', ['mode' => 'parallel'], $where),
            'reference' => $connection->update('tool_batch_call', ['body_reference_json' => json_encode(['order_index' => 7] + $reference, \JSON_THROW_ON_ERROR)], $where),
            'body' => $connection->update('tool_batch_call', ['body_reference_json' => json_encode(['sha256' => hash('sha256', 'missing')] + $reference, \JSON_THROW_ON_ERROR)], $where),
        };
        $runner = $this->createMock(AgentRunnerInterface::class);
        $runner->expects($this->never())->method('followUp');
        $context = new StackToolExecutionContextAccessor();

        $error = $this->invokeBatchCall($this->service($runner, $parent, $context), $context, $winner);

        $this->assertInstanceOf(\RuntimeException::class, $error);
        $this->assertNotInstanceOf(ToolCallException::class, $error);
        $this->assertSame($message, $error->getMessage());
        $this->assertNull(self::getContainer()->get(DeferredSubagentBatchRepository::class)->findByParentRunAndToolCall($parent, 'corrupt-winner'));
    }

    /** @return iterable<string, array{?string, bool, string}> */
    public static function missingBatchMembership(): iterable
    {
        yield 'no active step' => [null, false, 'agent_resume requires an active tool batch step.'];
        yield 'unregistered batch' => ['missing-step', false, 'agent_resume requires a registered tool batch.'];
        yield 'not a batch member' => ['member-step', true, 'agent_resume is not a member of the registered tool batch.'];
    }

    public function testStoredInvocationForAnotherChildLeavesNoCanonicalWinner(): void
    {
        $parent = $this->parentSession('no-winner');
        $this->seedTerminalChild($parent, 'agent_requested', 'child-requested', latestInputTokens: 10, contextWindow: 200_000);
        $this->seedTerminalChild($parent, 'agent_stored', 'child-stored', latestInputTokens: 10, contextWindow: 200_000);
        $this->registerBatch($parent, 'no-winner-step', [$this->batchCall($parent, 'no-winner-step', 'resume-call', 0, ['agent_id' => self::agentId($parent, 'agent_stored'), 'task' => 'continue'])]);
        $runner = $this->createMock(AgentRunnerInterface::class);
        $runner->expects($this->never())->method('followUp');
        $context = new StackToolExecutionContextAccessor();
        $service = $this->service($runner, $parent, $context);

        try {
            $context->with(
                new ToolContext($parent, 1, 'resume-call', 'agent_resume', new NullCancellationToken(), 30, 0, stepId: 'no-winner-step', parentModel: 'test/model'),
                static fn () => $service->resume($parent, new AgentResumeArgumentsDTO(agent_id: self::agentId($parent, 'agent_requested'), task: 'continue')),
            );
            $this->fail('A call whose stored invocation targets another child cannot win.');
        } catch (ToolCallException $error) {
            $this->assertSame('agent_resume could not resolve a canonical batch winner for this child.', $error->getMessage());
        }
        $this->assertNull(self::getContainer()->get(DeferredSubagentBatchRepository::class)->findByParentRunAndToolCall($parent, 'resume-call'));
    }

    #[DataProvider('missingBatchMembership')]
    public function testWinnerSelectionRequiresRegisteredBatchMembership(?string $step, bool $registerSibling, string $message): void
    {
        $parent = $this->parentSession('membership');
        $this->seedTerminalChild($parent, 'agent_member', 'child-member', latestInputTokens: 10, contextWindow: 200_000);
        if ($registerSibling) {
            $this->registerBatch($parent, (string) $step, [$this->batchCall($parent, (string) $step, 'registered-sibling', 0, ['agent_id' => self::agentId($parent, 'agent_member'), 'task' => 'continue'])]);
        }
        $runner = $this->createMock(AgentRunnerInterface::class);
        $runner->expects($this->never())->method('followUp');
        $context = new StackToolExecutionContextAccessor();
        $service = $this->service($runner, $parent, $context);

        try {
            $context->with(
                new ToolContext($parent, 1, 'unregistered-call', 'agent_resume', new NullCancellationToken(), 30, 1, stepId: $step, parentModel: 'test/model'),
                static fn () => $service->resume($parent, new AgentResumeArgumentsDTO(agent_id: self::agentId($parent, 'agent_member'), task: 'continue')),
            );
            $this->fail('Resume outside its registered batch must be refused.');
        } catch (ToolCallException $error) {
            $this->assertSame($message, $error->getMessage());
        }
        $this->assertNull(self::getContainer()->get(DeferredSubagentBatchRepository::class)->findByParentRunAndToolCall($parent, 'unregistered-call'));
    }

    protected static function createKernel(array $options = []): Kernel
    {
        return new SqlLoggingKernel('test', false);
    }

    /** @param array<string, mixed> $args */
    private function batchCall(string $parent, string $step, string $toolCallId, int $orderIndex, array $args, string $toolName = 'agent_resume'): ExecuteToolCall
    {
        return new ExecuteToolCall($parent, 1, $step, 1, hash('sha256', $step.'|'.$toolCallId), $toolCallId, $toolName, $args, $orderIndex, parentModel: 'test/model');
    }

    /** @param list<ExecuteToolCall> $calls */
    private function registerBatch(string $parent, string $step, array $calls): void
    {
        $store = self::getContainer()->get(ToolBatchStoreInterface::class);
        TestToolBatchRegistration::register(new ToolBatchCollector($store), $store, $parent, 1, $step, $calls);
    }

    private function collectResult(ToolCallResult $result): void
    {
        $store = self::getContainer()->get(ToolBatchStoreInterface::class);
        $action = (new ToolBatchCollector($store))->prepareCollect($result)->action;
        $this->assertNotNull($action);
        $apply = $store->prepareChanges([$action], new VerifiedTransitionDTO('collect-'.$result->toolCallId, $result->runId()));
        self::getContainer()->get(EntityManagerInterface::class)->getConnection()->transactional($apply);
    }

    private function invokeBatchCall(AgentResumeExecutionService $service, StackToolExecutionContextAccessor $context, ExecuteToolCall $call): DeferredToolCompletionOutcome|\Throwable
    {
        try {
            return $context->with(
                new ToolContext($call->runId(), 1, $call->toolCallId, 'agent_resume', new NullCancellationToken(), 30, $call->orderIndex, stepId: $call->stepId(), parentModel: 'test/model'),
                static fn (): DeferredToolCompletionOutcome => $service->resume($call->runId(), self::getContainer()->get(SerializerInterface::class)->denormalize($call->args, AgentResumeArgumentsDTO::class)),
            );
        } catch (\Throwable $error) {
            return $error;
        }
    }

    /** @return list<string> */
    private function selects(TestLogger $sql): array
    {
        return array_values(array_filter(
            array_map(static fn (array $record): string => (string) ($record['context']['sql'] ?? ''), $sql->records),
            static fn (string $query): bool => str_starts_with($query, 'SELECT'),
        ));
    }

    private function resumeCommandBus(AgentRunnerInterface $runner): MessageBusInterface
    {
        $serializer = self::getContainer()->get(SerializerInterface::class);

        return new MessageBus([
            new HandleMessageMiddleware(new HandlersLocator([
                ApplyCommand::class => [static function (ApplyCommand $command) use ($runner, $serializer): void {
                    $runner->followUp($command->runId(), $serializer->denormalize($command->payload['message'], AgentMessage::class));
                }],
            ])),
        ]);
    }

    private function parentSession(string $label): string
    {
        return self::getContainer()->get(HatfieldSessionStore::class)->createSession('agent-resume '.$label);
    }

    private function service(
        AgentRunnerInterface $agentRunner,
        string $parentRunId,
        ?StackToolExecutionContextAccessor $contextAccessor = null,
        ?TestLogger $logger = null,
        ?AgentArtifactRegistry $registry = null,
    ): AgentResumeExecutionService {
        $eventStore = $this->createConfiguredStub(EventStoreInterface::class, ['latestSequenceFor' => 1]);

        return new AgentResumeExecutionService(
            artifactRegistry: $registry ?? $this->registry(),
            batchRepository: self::getContainer()->get(DeferredSubagentBatchRepository::class),
            childRepository: self::getContainer()->get(DeferredSubagentChildRepository::class),
            identityFactory: new DeferredSubagentBatchIdentityFactory(),
            commandBus: $this->resumeCommandBus($agentRunner),
            normalizer: self::getContainer()->get(SerializerInterface::class),
            operationalStatusReader: $this->createConfiguredStub(RunOperationalStatusReaderInterface::class, [
                'findOperationalStatus' => new RunOperationalStatusDTO(RunStatus::Completed, 1),
            ]),
            eventStore: $eventStore,
            runLockManager: self::getContainer()->get(RunLockManager::class),
            relationshipReader: StubRunRelationshipReader::topLevel($parentRunId),
            depthGuard: new AgentDepthGuard(),
            contextAccessor: $contextAccessor ?? new StackToolExecutionContextAccessor(),
            agentsConfig: new AgentsConfig(),
            logger: $logger ?? new NullLogger(),
            toolBatches: self::getContainer()->get(ToolBatchStoreInterface::class),
            denormalizer: self::getContainer()->get(SerializerInterface::class),
            validator: self::getContainer()->get(ValidatorInterface::class),
            resumeCommands: new AgentResumeCommandReader($eventStore, self::getContainer()->get(RunHistorySourceProviderInterface::class)),
        );
    }

    private function resume(
        string $parentRunId,
        AgentResumeArgumentsDTO $task,
        ?string $childRunId = null,
        RunStatus $runStatus = RunStatus::Completed,
        ?AgentRunnerInterface $agentRunner = null,
        string $toolCallId = 'tc-resume-1',
        ?TestLogger $logger = null,
        ?RunOperationalStatusReaderInterface $operationalStatusReader = null,
        ?EventStoreInterface $eventStore = null,
        ?RunRelationshipReaderInterface $relationshipReader = null,
    ): DeferredToolCompletionOutcome {
        $contextAccessor = new StackToolExecutionContextAccessor();
        if (null === $operationalStatusReader) {
            $operationalStatusReader = $this->createStub(RunOperationalStatusReaderInterface::class);
            $operationalStatusReader->method('findOperationalStatus')->willReturnCallback(
                static function (string $runId) use ($runStatus): RunOperationalStatusDTO {
                    return new RunOperationalStatusDTO($runStatus, 1);
                },
            );
        }

        if (null === $eventStore) {
            $eventStore = $this->createStub(EventStoreInterface::class);
            $eventStore->method('latestSequenceFor')->willReturn(1);
        }

        $service = new AgentResumeExecutionService(
            artifactRegistry: $this->registry(),
            batchRepository: self::getContainer()->get(DeferredSubagentBatchRepository::class),
            childRepository: self::getContainer()->get(DeferredSubagentChildRepository::class),
            identityFactory: new DeferredSubagentBatchIdentityFactory(),
            commandBus: $this->resumeCommandBus($agentRunner ?? $this->createStub(AgentRunnerInterface::class)),
            normalizer: self::getContainer()->get(SerializerInterface::class),
            operationalStatusReader: $operationalStatusReader,
            eventStore: $eventStore,
            runLockManager: self::getContainer()->get(RunLockManager::class),
            relationshipReader: $relationshipReader ?? StubRunRelationshipReader::topLevel($parentRunId),
            depthGuard: new AgentDepthGuard(),
            contextAccessor: $contextAccessor,
            agentsConfig: new AgentsConfig(),
            logger: $logger ?? new NullLogger(),
            toolBatches: self::getContainer()->get(ToolBatchStoreInterface::class),
            denormalizer: self::getContainer()->get(SerializerInterface::class),
            validator: self::getContainer()->get(ValidatorInterface::class),
            resumeCommands: new AgentResumeCommandReader($eventStore, self::getContainer()->get(RunHistorySourceProviderInterface::class)),
        );

        $stepId = 'resume-step-'.$toolCallId;
        $call = new ExecuteToolCall(
            runId: $parentRunId,
            turnNo: 1,
            stepId: $stepId,
            attempt: 1,
            idempotencyKey: hash('sha256', $parentRunId.'|'.$stepId.'|'.$toolCallId),
            toolCallId: $toolCallId,
            toolName: 'agent_resume',
            args: array_filter([
                'task' => $task->task,
                'agent_id' => $task->agent_id,
                'backgrounded' => $task->backgrounded,
            ], static fn (mixed $value): bool => null !== $value),
            orderIndex: 0,
            parentModel: 'test/model',
        );
        TestToolBatchRegistration::register(
            new ToolBatchCollector(self::getContainer()->get(ToolBatchStoreInterface::class)),
            self::getContainer()->get(ToolBatchStoreInterface::class),
            $parentRunId,
            1,
            $stepId,
            [$call],
        );

        return $contextAccessor->with(
            new ToolContext(
                runId: $parentRunId,
                turnNo: 1,
                toolCallId: $toolCallId,
                toolName: 'agent_resume',
                cancellationToken: new NullCancellationToken(),
                timeoutSeconds: 30,
                orderIndex: 0,
                stepId: $stepId,
                parentModel: 'test/model',
            ),
            static function () use ($service, $parentRunId, $task): DeferredToolCompletionOutcome {
                return $service->resume($parentRunId, $task);
            },
        );
    }

    /**
     * A completed child as a real launch leaves it: artifact, batch and child rows with the durable lifecycle
     * projection, the canonical tail the projection's committed cursor names, and the operational row the
     * controller startup later disposes. $gap corrupts one piece of that evidence.
     */
    private function seedCompletedChildRun(string $parent, string $artifactId, string $childRunId, string $gap = ''): void
    {
        $this->seedTerminalChild($parent, $artifactId, $childRunId, latestInputTokens: 10, contextWindow: 200_000);
        $batch = new DeferredSubagentBatch();
        $batch->lifecycleId = 'batch-'.$childRunId;
        $batch->parentRunId = 'foreign batch parent' === $gap ? $this->parentSession('foreign-batch-parent') : $parent;
        $batch->parentToolCallId = 'tc-launch-'.$childRunId;
        $em = self::getContainer()->get('doctrine')->getManager();
        $em->persist($batch);
        $em->flush();

        $connection = $em->getConnection();
        $projection = (array) json_decode((string) $connection->fetchOne(
            'SELECT child_lifecycle_projection FROM deferred_subagent_child WHERE child_run_id = ?', [$childRunId],
        ), true, flags: \JSON_THROW_ON_ERROR);
        $tail = 'stale committed cursor' === $gap ? 6 : 5;
        $projection['last_committed_seq'] = 5;
        $terminalStatus = 'completed';
        match ($gap) {
            'nonterminal projection' => [$projection['child_status'], $terminalStatus] = [RunStatus::Running->value, null],
            'cancelling projection' => [$projection['child_status'], $terminalStatus] = [RunStatus::Cancelling->value, null],
            'terminal status mismatch' => $terminalStatus = RunStatus::Failed->value,
            default => null,
        };
        $connection->executeStatement(
            'UPDATE deferred_subagent_child SET child_lifecycle_projection = ?, terminal_status = ?'.('artifact mismatch' === $gap ? ', artifact_id = ?' : '').' WHERE child_run_id = ?',
            'artifact mismatch' === $gap
                ? ['absent projection' === $gap ? null : json_encode($projection, \JSON_THROW_ON_ERROR), $terminalStatus, 'agent_other_child', $childRunId]
                : ['absent projection' === $gap ? null : json_encode($projection, \JSON_THROW_ON_ERROR), $terminalStatus, $childRunId],
        );

        $store = self::getContainer()->get(AgentChildRunEventStoreFactory::class)->create($parent, $childRunId, $artifactId);
        if ('empty canonical tail' !== $gap) {
            $history = [RunEvent::forAppend($childRunId, 1, 'run_started')];
            for ($seq = 2; $seq < $tail; ++$seq) {
                $history[] = RunEvent::forAppend($childRunId, $seq, 'turn_advanced');
            }
            $history[] = RunEvent::forAppend($childRunId, $tail, 'agent_end', ['status' => 'completed']);
            PreparedEventStoreSeeder::appendMany($store, $history);
        }
        self::getContainer()->get(RunOperationalProjectionRepository::class)
            ->replace(new RunState($childRunId, RunStatus::Completed, parentRunId: $parent, lastSeq: 5));
    }

    private function seedTerminalChild(
        string $parent,
        string $artifactId,
        string $childRunId,
        int $latestInputTokens,
        ?int $contextWindow,
        AgentArtifactStatusEnum $artifactStatus = AgentArtifactStatusEnum::Completed,
        string $agentName = 'scout',
    ): void {
        $this->registry()->create($parent, $artifactId, $childRunId, $agentName);
        $this->registry()->update($parent, $artifactId, status: $artifactStatus, summary: 'done');

        /** @var SerializerInterface $serializer */
        $serializer = self::getContainer()->get(SerializerInterface::class);
        $projection = new DeferredChildRunLifecycleProjectionDTO(
            childStatus: RunStatus::Completed,
            childTurnNo: 2,
            lastCommittedSeq: 5,
            model: 'test/model',
            reasoning: 'medium',
            latestInputTokens: $latestInputTokens,
            contextWindow: $contextWindow,
        );
        $projectionArray = $serializer->normalize(
            $projection,
            null,
            [AbstractObjectNormalizer::SKIP_NULL_VALUES => true],
        );
        if (!\is_array($projectionArray)) {
            throw new \RuntimeException('Expected normalized lifecycle projection array.');
        }

        $em = self::getContainer()->get('doctrine')->getManager();
        $row = new DeferredSubagentChild();
        $row->batchLifecycleId = 'batch-'.$childRunId;
        $row->batchIndex = 1;
        $row->childRunId = $childRunId;
        $row->artifactId = $artifactId;
        $row->agentName = $agentName;
        $row->task = 'seed';
        $row->launchModel = 'test/model';
        $row->launchReasoning = 'medium';
        $row->launchStatus = DeferredSubagentChildLaunchStatusEnum::Launched;
        $row->childEventCursor = 5;
        $row->childLifecycleProjection = $projectionArray;
        $row->terminalCompletedAt = new \DateTimeImmutable('2026-08-21T00:01:00Z');
        $row->terminalStatus = 'completed';
        $em->persist($row);
        $em->flush();
    }

    private function registry(): AgentArtifactRegistry
    {
        return self::getContainer()->get(AgentArtifactRegistry::class);
    }

    private function lifetimesPath(string $parent): string
    {
        return self::getContainer()->get(SessionAgentArtifactPathResolver::class)->absolutePath($parent, 'artifacts/agents/lifetimes.json');
    }

    private static function agentId(string $parent, string $artifactId): string
    {
        return self::getContainer()->get(AgentArtifactRegistry::class)->agentIdOf($parent, $artifactId)
            ?? throw new \LogicException(\sprintf('No reserved child "%s".', $artifactId));
    }
}
