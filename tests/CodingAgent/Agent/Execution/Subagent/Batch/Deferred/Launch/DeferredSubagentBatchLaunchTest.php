<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Agent\Execution\Subagent\Batch\Deferred\Launch;

use Ineersa\AgentCore\Application\Tool\StackToolExecutionContextAccessor;
use Ineersa\AgentCore\Application\Tool\ToolContext;
use Ineersa\AgentCore\Contract\AgentRunnerInterface;
use Ineersa\AgentCore\Contract\Hook\NullCancellationToken;
use Ineersa\AgentCore\Contract\RunOperationalStatusReaderInterface;
use Ineersa\AgentCore\Contract\Tool\ToolCallException;
use Ineersa\AgentCore\Domain\Run\RunState;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\AgentCore\Domain\Tool\DeferredToolCompletionOutcome;
use Ineersa\AgentCore\Domain\Tool\DTO\ToolLaunchContextDTO;
use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\CodingAgent\Agent\Artifact\AgentArtifactRegistry;
use Ineersa\CodingAgent\Agent\Artifact\AgentArtifactStatusEnum;
use Ineersa\CodingAgent\Agent\ChildExtensionSelectionService;
use Ineersa\CodingAgent\Agent\Definition\AgentDefinitionCatalog;
use Ineersa\CodingAgent\Agent\Definition\AgentDefinitionDTO;
use Ineersa\CodingAgent\Agent\Execution\AgentDepthGuard;
use Ineersa\CodingAgent\Agent\Execution\AgentPromptBuilder;
use Ineersa\CodingAgent\Agent\Execution\AgentToolPolicyResolver;
use Ineersa\CodingAgent\Agent\Execution\ChildRun\Contract\ChildRunBatchLifecyclePolicyDTO;
use Ineersa\CodingAgent\Agent\Execution\ChildRun\Lifecycle\ChildRunArtifactLifecycleService;
use Ineersa\CodingAgent\Agent\Execution\RunStartedMetadataReader;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Launch\DeferredSubagentBatchChildIntentDTO;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Launch\DeferredSubagentBatchIdentityFactory;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Launch\DeferredSubagentBatchLaunchService;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Launch\DeferredSubagentBatchLaunchStatusEnum;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Launch\DeferredSubagentBatchPreparationService;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Launch\DeferredSubagentBatchRuntimeStartService;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Projection\DeferredSubagentChildLaunchStatusEnum;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Deferred\DeferredChildRunLifecycleProjectionDTO;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Deferred\DeferredSubagentInterruptionKindEnum;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Preparation\SubagentChildLaunchInputFactory;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Preparation\SubagentLaunchDefinitionPolicyService;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Result\SubagentChildRunArtifactFinalizer;
use Ineersa\CodingAgent\Agent\Execution\SubagentExecutionService;
use Ineersa\CodingAgent\Agent\Execution\SubagentLaunchPreparationService;
use Ineersa\CodingAgent\Agent\Execution\SubagentToolSetResolver;
use Ineersa\CodingAgent\Config\AgentsConfig;
use Ineersa\CodingAgent\Config\AppConfig;
use Ineersa\CodingAgent\Config\ModelResolver;
use Ineersa\CodingAgent\Entity\DeferredSubagentBatchRepository;
use Ineersa\CodingAgent\Entity\DeferredSubagentChild;
use Ineersa\CodingAgent\Entity\DeferredSubagentChildRepository;
use Ineersa\CodingAgent\Mcp\Context\McpContextBuilder;
use Ineersa\CodingAgent\Repository\RunOperationalProjectionRepository;
use Ineersa\CodingAgent\Repository\RunRelationshipReader;
use Ineersa\CodingAgent\Session\SessionAgentArtifactPathResolver;
use Ineersa\CodingAgent\Session\SessionScratchDirectory;
use Ineersa\CodingAgent\Skills\SkillsContextBuilder;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use Ineersa\CodingAgent\Tool\Cli\HatfieldToolsContextBuilder;
use Ineersa\CodingAgent\Tool\ToolRegistry;
use Ineersa\CodingAgent\Tool\ToolSurfaceToolSetResolver;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Serializer\SerializerInterface;

/**
 * Deferred single-child launch, durable retries, and failure recovery.
 */
#[CoversClass(DeferredSubagentBatchLaunchService::class)]
#[CoversClass(SubagentExecutionService::class)]
#[Group('db')]
final class DeferredSubagentBatchLaunchTest extends IsolatedKernelTestCase
{
    public function testRetryConvergesOnSameIdentitiesWithoutSecondStartAndRejectsMismatchedIntent(): void
    {
        $parentRunId = 'parent-batch-4a-2';
        $toolCallId = 'call-batch-4a-2';
        $identityFactory = new DeferredSubagentBatchIdentityFactory();
        $lifecycleId = $identityFactory->batchLifecycleId($parentRunId, $toolCallId);

        $agentRunner = $this->createMock(AgentRunnerInterface::class);
        $agentRunner->expects($this->once())->method('start');

        $service = $this->buildBatchLaunchService($agentRunner, [
            $this->definition('batch-retry'),
        ]);
        $this->prepareLaunch($service, $parentRunId, $toolCallId, 'batch-retry', 'Same task');
        $this->assertNull(self::getContainer()->get(DeferredSubagentBatchRepository::class)->findByParentRunAndToolCall($parentRunId, $toolCallId));

        $first = $this->withToolContext($parentRunId, $toolCallId, static fn () => $service->launch(
            $parentRunId,
            'batch-retry',
            'Same task',
        ));
        $second = $this->withToolContext($parentRunId, $toolCallId, static fn () => $service->launch(
            $parentRunId,
            'batch-retry',
            'Same task',
        ));

        $this->assertSame($lifecycleId, $first->deferredId);
        $this->assertSame($lifecycleId, $second->deferredId);

        /** @var DeferredSubagentBatchRepository $batchRepo */
        $batchRepo = self::getContainer()->get(DeferredSubagentBatchRepository::class);
        $batchAfterRetry = $batchRepo->findByParentRunAndToolCall($parentRunId, $toolCallId);
        $this->assertNotNull($batchAfterRetry);
        $this->assertSame(DeferredSubagentBatchLaunchStatusEnum::Launched, $batchAfterRetry->launchStatus);

        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('Deferred invocation reservation does not match its launch intent.');

        $this->withToolContext($parentRunId, $toolCallId, static fn () => $service->launch(
            $parentRunId,
            'batch-retry',
            'Different task',
        ));
    }

    public function testRedeliveryKeepsTheReservedModelAndLevelWhenResolutionWouldNowDiffer(): void
    {
        $parentRunId = 'parent-batch-redelivery-identity';
        $toolCallId = 'call-batch-redelivery-identity';
        $agentRunner = $this->createMock(AgentRunnerInterface::class);
        $agentRunner->expects($this->once())->method('start')->willReturnCallback(static fn ($input) => $input->runId);
        $service = $this->buildBatchLaunchService($agentRunner, [$this->definition('batch-redelivery')]);
        $this->prepareLaunch($service, $parentRunId, $toolCallId, 'batch-redelivery', 'Same task');

        $first = $this->withToolContext($parentRunId, $toolCallId, static fn () => $service->launch(
            $parentRunId, 'batch-redelivery', 'Same task', 'llama_cpp_test/test', 'high',
        ));
        // A redelivered call whose fresh resolution yields another level (as after a
        // catalog change) converges on the reservation instead of failing for good.
        $second = $this->withToolContext($parentRunId, $toolCallId, static fn () => $service->launch(
            $parentRunId, 'batch-redelivery', 'Same task', 'llama_cpp_test/test', 'low',
        ));

        $this->assertSame($first->deferredId, $second->deferredId);
        $batch = self::getContainer()->get(DeferredSubagentBatchRepository::class)->findByParentRunAndToolCall($parentRunId, $toolCallId);
        $this->assertSame('high', $batch?->children[0]->launchReasoning);
    }

    public function testRuntimeStartFailureCancelsItsRunningChildAndBlocksDuplicateRetry(): void
    {
        $parentRunId = 'parent-batch-runtime-failure';
        $toolCallId = 'call-batch-runtime-failure';
        $child = (new DeferredSubagentBatchIdentityFactory())->childIdentity($parentRunId, $toolCallId, 1);
        $registry = self::getContainer()->get(AgentArtifactRegistry::class);
        $agentRunner = $this->createMock(AgentRunnerInterface::class);
        $agentRunner->expects($this->once())->method('start')->willReturnCallback(static function () use ($registry, $parentRunId, $child): never {
            $registry->update($parentRunId, $child['artifactId'], AgentArtifactStatusEnum::Running);
            throw new \RuntimeException('start failed after running transition');
        });
        $agentRunner->expects($this->once())->method('cancel')->with($child['childRunId'], $this->anything());
        $service = $this->buildBatchLaunchService($agentRunner, [$this->definition('batch-one')]);
        $this->prepareLaunch($service, $parentRunId, $toolCallId, 'batch-one', 'One');
        try {
            $this->withToolContext($parentRunId, $toolCallId, static fn () => $service->launch($parentRunId, 'batch-one', 'One'));
            $this->fail('Expected ToolCallException');
        } catch (ToolCallException $e) {
            $this->assertStringContainsString('Subagent batch launch failed', $e->getMessage());
        }
        $batch = self::getContainer()->get(DeferredSubagentBatchRepository::class)->findByParentRunAndToolCall($parentRunId, $toolCallId);
        $this->assertNotNull($batch);
        $this->assertSame(
            DeferredSubagentBatchLaunchStatusEnum::Failed,
            $batch->launchStatus,
        );
        $batch = self::getContainer()->get(DeferredSubagentBatchRepository::class)->findByParentRunAndToolCall($parentRunId, $toolCallId);
        $this->assertSame(DeferredSubagentBatchLaunchStatusEnum::Failed, $batch?->launchStatus);
        $this->assertCount(1, $batch?->children ?? []);
        $this->assertSame(DeferredSubagentChildLaunchStatusEnum::Failed, $batch?->children[0]->launchStatus);
        $entry = $registry->get($parentRunId, $child['artifactId']);
        $this->assertSame(AgentArtifactStatusEnum::Failed, $entry?->status);
        $this->assertSame('start failed after running transition', $entry->failureReason);
        $this->assertSame('Child run failed to start.', $entry->summary);
        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('previously failed');
        $this->withToolContext($parentRunId, $toolCallId, static fn () => $service->launch($parentRunId, 'batch-one', 'One'));
    }

    public function testSingleInvocationLaunchesExactlyOneChild(): void
    {
        $parentRunId = 'parent-batch-single-4d1';
        $toolCallId = 'call-batch-single-4d1';
        $identityFactory = new DeferredSubagentBatchIdentityFactory();

        $foregroundOnly = new AgentDefinitionDTO(
            name: 'fg-only',
            description: 'Foreground only',
            tools: ['read'],
            instructions: 'Test.',
        );
        $agentRunner = $this->createMock(AgentRunnerInterface::class);
        $agentRunner->expects($this->once())->method('start')->willReturnCallback(static fn ($input) => $input->runId);

        $batchLaunch = $this->buildBatchLaunchService($agentRunner, [$foregroundOnly]);
        $execution = new SubagentExecutionService($batchLaunch);
        $this->prepareLaunch($batchLaunch, $parentRunId, $toolCallId, 'fg-only', 'Single task');

        $outcome = $this->withToolContext($parentRunId, $toolCallId, static fn () => $execution->execute(
            $parentRunId,
            'fg-only',
            'Single task',
        ));

        $this->assertInstanceOf(DeferredToolCompletionOutcome::class, $outcome);
        $batchRepo = self::getContainer()->get(DeferredSubagentBatchRepository::class);
        $batch = $batchRepo->findByParentRunAndToolCall($parentRunId, $toolCallId);
        $this->assertNotNull($batch);
        $this->assertCount(1, $batch->children);
    }

    public function testToolModelAndReasoningAreRecordedOnTheChildAndItsStartedRun(): void
    {
        $parentRunId = 'parent-batch-override';
        $toolCallId = 'call-batch-override';
        $definition = new AgentDefinitionDTO(
            name: 'pinned',
            description: 'Pinned to another model',
            tools: ['read'],
            model: 'other/model',
            thinking: 'low',
            instructions: 'Test.',
        );
        $started = null;
        $agentRunner = $this->createMock(AgentRunnerInterface::class);
        $agentRunner->expects($this->once())->method('start')->willReturnCallback(static function ($input) use (&$started) {
            $started = $input;

            return $input->runId;
        });

        $batchLaunch = $this->buildBatchLaunchService($agentRunner, [$definition]);
        $execution = new SubagentExecutionService($batchLaunch);
        $this->prepareLaunch($batchLaunch, $parentRunId, $toolCallId, 'pinned', 'Override task');

        $this->withToolContext($parentRunId, $toolCallId, static fn () => $execution->execute(
            $parentRunId,
            'pinned',
            'Override task',
            model: 'llama_cpp_test/test',
            reasoning: 'high',
        ));

        $batch = self::getContainer()->get(DeferredSubagentBatchRepository::class)->findByParentRunAndToolCall($parentRunId, $toolCallId);
        $this->assertSame('llama_cpp_test/test', $batch?->children[0]->launchModel);
        $this->assertSame('high', $batch?->children[0]->launchReasoning);
        $this->assertSame('llama_cpp_test/test', $started?->metadata?->model);
        $this->assertSame('high', $started?->metadata?->reasoning);
    }

    public function testRuntimeStartFailureKeepsAnOutcomeTheChildAlreadyRecorded(): void
    {
        $parentRunId = 'parent-batch-terminal-guard';
        $toolCallId = 'call-batch-terminal-guard';
        $child = (new DeferredSubagentBatchIdentityFactory())->childIdentity($parentRunId, $toolCallId, 1);
        $registry = self::getContainer()->get(AgentArtifactRegistry::class);
        $agentRunner = $this->createMock(AgentRunnerInterface::class);
        $agentRunner->expects($this->once())->method('start')->willReturnCallback(static function () use ($registry, $parentRunId, $child): never {
            $registry->update($parentRunId, $child['artifactId'], AgentArtifactStatusEnum::Completed, summary: 'Finished');
            throw new \RuntimeException('start reported a failure late');
        });
        $agentRunner->expects($this->never())->method('cancel');
        $service = $this->buildBatchLaunchService($agentRunner, [$this->definition('batch-one')]);
        $this->prepareLaunch($service, $parentRunId, $toolCallId, 'batch-one', 'One');
        try {
            $this->withToolContext($parentRunId, $toolCallId, static fn () => $service->launch($parentRunId, 'batch-one', 'One'));
            $this->fail('Expected ToolCallException');
        } catch (ToolCallException $e) {
            $this->assertStringContainsString('start reported a failure late', $e->getMessage());
        }

        $entry = $registry->get($parentRunId, $child['artifactId']);
        $this->assertSame(AgentArtifactStatusEnum::Completed, $entry?->status);
        $this->assertSame('Finished', $entry->summary);
        $this->assertNull($entry->failureReason);
    }

    public function testAFailingAbortIsLoggedAndTheLaunchFailureIsStillReported(): void
    {
        $parentRunId = 'parent-batch-abort-failure';
        $toolCallId = 'call-batch-abort-failure';
        $child = (new DeferredSubagentBatchIdentityFactory())->childIdentity($parentRunId, $toolCallId, 1);
        $registry = self::getContainer()->get(AgentArtifactRegistry::class);
        $agentRunner = $this->createStub(AgentRunnerInterface::class);
        $agentRunner->method('start')->willReturnCallback(static function () use ($registry, $parentRunId, $child): never {
            $registry->update($parentRunId, $child['artifactId'], AgentArtifactStatusEnum::Running);
            throw new \RuntimeException('original start failure');
        });
        $agentRunner->method('cancel')->willThrowException(new \RuntimeException('cancel failed'));
        $logger = new TestLogger();
        $service = $this->buildBatchLaunchService($agentRunner, [$this->definition('batch-one')], $logger);
        $this->prepareLaunch($service, $parentRunId, $toolCallId, 'batch-one', 'One');
        try {
            $this->withToolContext($parentRunId, $toolCallId, static fn () => $service->launch($parentRunId, 'batch-one', 'One'));
            $this->fail('Expected ToolCallException');
        } catch (ToolCallException $e) {
            $this->assertStringContainsString('original start failure', $e->getMessage());
        }

        $events = array_column(array_column($logger->records, 'context'), 'abort_phase', 'event_type');
        $this->assertSame('runtime_start', $events['child_run.launch_aborted'] ?? null);
        $this->assertSame('runtime_start', $events['deferred_subagent_batch.launch_abort_failed'] ?? null);
        $batch = self::getContainer()->get(DeferredSubagentBatchRepository::class)->findByParentRunAndToolCall($parentRunId, $toolCallId);
        $this->assertSame(DeferredSubagentBatchLaunchStatusEnum::Failed, $batch?->launchStatus);
    }

    #[DataProvider('launchFailuresWithABrokenLogger')]
    public function testAFailingAbortLoggerDoesNotHideTheLaunchFailure(string $phase, string $extension, string $expectedMessage): void
    {
        $parentRunId = 'parent-abort-logger-'.$phase;
        $toolCallId = 'call-abort-logger-'.$phase;
        $agentRunner = $this->createStub(AgentRunnerInterface::class);
        $agentRunner->method('start')->willThrowException(new \RuntimeException('original start failure'));
        $logger = new class extends AbstractLogger {
            /** @var list<array<string, mixed>> */
            public array $contexts = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->contexts[] = $context;
                if (1 === \count($this->contexts)) {
                    throw new \RuntimeException('logger failed');
                }
            }
        };
        $definition = new AgentDefinitionDTO(
            name: 'batch-one',
            description: 'batch-one',
            tools: ['read'],
            extensions: '' === $extension ? [] : [$extension],
            inheritProjectContext: false,
            instructions: 'x',
        );
        $service = $this->buildBatchLaunchService($agentRunner, [$definition], $logger);
        $this->prepareLaunch($service, $parentRunId, $toolCallId, 'batch-one', 'One');

        try {
            $this->withToolContext($parentRunId, $toolCallId, static fn () => $service->launch($parentRunId, 'batch-one', 'One'));
            $this->fail('Expected ToolCallException');
        } catch (ToolCallException $e) {
            $this->assertStringContainsString($expectedMessage, $e->getMessage());
            $this->assertStringContainsString($expectedMessage, (string) $e->getPrevious()?->getMessage());
        }

        $this->assertSame(['child_run.launch_aborted', 'deferred_subagent_batch.launch_abort_failed'], array_column($logger->contexts, 'event_type'));
        $this->assertSame([$phase, $phase], array_column($logger->contexts, 'abort_phase'));
        $batch = self::getContainer()->get(DeferredSubagentBatchRepository::class)->findByParentRunAndToolCall($parentRunId, $toolCallId);
        $this->assertSame(DeferredSubagentBatchLaunchStatusEnum::Failed, $batch?->launchStatus);
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function launchFailuresWithABrokenLogger(): iterable
    {
        yield 'runtime start' => ['runtime_start', '', 'original start failure'];
        yield 'preparation' => ['preparation', 'MissingExtension', 'MissingExtension'];
    }

    public function testPreparationFailureLeavesFailedInvocationAndNoStarts(): void
    {
        $parentRunId = 'parent-batch-prep';
        $toolCallId = 'call-batch-prep';
        $agentRunner = $this->createMock(AgentRunnerInterface::class);
        $agentRunner->expects($this->never())->method('start');
        $agentRunner->expects($this->never())->method('cancel');

        $brokenSecond = new AgentDefinitionDTO(
            name: 'second-agent',
            description: 'second-agent',
            tools: ['read'],
            extensions: ['MissingExtension'],
            inheritProjectContext: false,
            instructions: 'x',
        );

        $registry = self::getContainer()->get(AgentArtifactRegistry::class);
        $pathResolver = self::getContainer()->get(SessionAgentArtifactPathResolver::class);
        $batchLaunch = $this->buildBatchLaunchService(
            $agentRunner,
            [$brokenSecond],
        );
        $execution = new SubagentExecutionService($batchLaunch);
        $this->prepareLaunch($batchLaunch, $parentRunId, $toolCallId, 'second-agent', 'boom');

        try {
            $this->withToolContext($parentRunId, $toolCallId, static fn () => $execution->execute(
                $parentRunId,
                'second-agent',
                'boom',
            ));
            $this->fail('Expected ToolCallException');
        } catch (ToolCallException $e) {
            $this->assertStringContainsString('Subagent batch launch failed:', $e->getMessage());
            $this->assertStringContainsString('MissingExtension', $e->getMessage());
        }

        /** @var DeferredSubagentBatchRepository $batchRepo */
        $batchRepo = self::getContainer()->get(DeferredSubagentBatchRepository::class);
        $batch = $batchRepo->findByParentRunAndToolCall($parentRunId, $toolCallId);
        $this->assertNotNull($batch);
        $this->assertSame(
            DeferredSubagentBatchLaunchStatusEnum::Failed,
            $batch->launchStatus,
        );
        $batch = $batchRepo->findByParentRunAndToolCall($parentRunId, $toolCallId);
        $this->assertSame(DeferredSubagentBatchLaunchStatusEnum::Failed, $batch?->launchStatus);
        $this->assertNotNull($batch);
        $this->assertCount(1, $batch->children);
        foreach ($batch->children as $child) {
            $this->assertSame(DeferredSubagentChildLaunchStatusEnum::Failed, $child->launchStatus);
        }

        $entries = $registry->list($parentRunId);
        $this->assertCount(1, $entries);
        foreach ($entries as $entry) {
            $this->assertSame(AgentArtifactStatusEnum::Failed, $entry->status);
        }
    }

    public function testLaunchSkipsPrepareAndStartWhenInterruptionIntentAlreadyPersisted(): void
    {
        $parentRunId = 'parent-batch-interrupt-before-launch';
        $toolCallId = 'call-batch-interrupt-before-launch';
        $identityFactory = new DeferredSubagentBatchIdentityFactory();
        $lifecycleId = $identityFactory->batchLifecycleId($parentRunId, $toolCallId);
        $child = $identityFactory->childIdentity($parentRunId, $toolCallId, 1);

        $repo = self::getContainer()->get(DeferredSubagentBatchRepository::class);
        $repo->reserveBatch(
            lifecycleId: $lifecycleId,
            parentRunId: $parentRunId,
            parentTurnNo: 2,
            parentToolCallId: $toolCallId,
            parentOrderIndex: 0,
            deadlineAt: new \DateTimeImmutable('+600 seconds'),
            childIntent: new DeferredSubagentBatchChildIntentDTO(1, $child['childRunId'], $child['artifactId'], 'batch-a', 'Late start', 'test-model', 'medium'),
        );
        $row = $repo->findEntityByLifecycleId($lifecycleId);
        $this->assertNotNull($row);
        $repo->persistInterruptionIntent(
            $lifecycleId,
            DeferredSubagentInterruptionKindEnum::ParentCancelled,
            new \DateTimeImmutable(),
            $row->projectionVersion,
        );

        $agentRunner = $this->createMock(AgentRunnerInterface::class);
        $agentRunner->expects($this->never())->method('start');
        $agentRunner->expects($this->never())->method('cancel');

        $service = $this->buildBatchLaunchService($agentRunner, [$this->definition('batch-a')]);
        $outcome = $this->withToolContext($parentRunId, $toolCallId, static fn () => $service->launch(
            $parentRunId,
            'batch-a',
            'Late start',
        ));

        $this->assertInstanceOf(DeferredToolCompletionOutcome::class, $outcome);
        $this->assertSame($lifecycleId, $outcome->deferredId);

        $batch = $repo->findByLifecycleId($lifecycleId);
        $this->assertNotNull($batch);
        $this->assertSame(DeferredSubagentChildLaunchStatusEnum::Reserved, $batch->children[0]->launchStatus);
        $this->assertSame(
            DeferredSubagentInterruptionKindEnum::ParentCancelled,
            $batch->interruptionKind,
        );
        $this->assertSame(DeferredSubagentBatchLaunchStatusEnum::Reserved, $batch->launchStatus);
    }

    public function testInsertReservedChildRebindsExistingTerminalChildOntoNewInvocation(): void
    {
        $childRunId = 'child-resume-rebind-01';
        $oldBatchLifecycleId = 'batch-old-resume-rebind-01';
        $newBatchLifecycleId = 'batch-new-resume-rebind-01';
        $oldArtifactId = 'agent_old_rebind_01';
        $newArtifactId = 'agent_new_rebind_01';

        /** @var SerializerInterface $serializer */
        $serializer = self::getContainer()->get(SerializerInterface::class);
        $completedProjection = new DeferredChildRunLifecycleProjectionDTO(
            childStatus: RunStatus::Completed,
            childTurnNo: 2,
            lastCommittedSeq: 5,
            model: 'old/model',
            reasoning: 'medium',
            latestInputTokens: 12345,
            contextWindow: 200000,
        );
        $projectionArray = $serializer->normalize(
            $completedProjection,
            null,
            [AbstractObjectNormalizer::SKIP_NULL_VALUES => true],
        );
        if (!\is_array($projectionArray)) {
            throw new \RuntimeException('Expected normalized lifecycle projection array.');
        }

        $em = self::getContainer()->get('doctrine')->getManager();
        $seed = new DeferredSubagentChild();
        $seed->batchLifecycleId = $oldBatchLifecycleId;
        $seed->batchIndex = 1;
        $seed->childRunId = $childRunId;
        $seed->artifactId = $oldArtifactId;
        $seed->agentName = 'scout';
        $seed->task = 'old task';
        $seed->launchModel = 'old/model';
        $seed->launchReasoning = 'medium';
        $seed->launchStatus = DeferredSubagentChildLaunchStatusEnum::Launched;
        $seed->childEventCursor = 5;
        $seed->childLifecycleProjection = $projectionArray;
        $seed->terminalCompletedAt = new \DateTimeImmutable('2026-08-21T00:01:00Z');
        $seed->terminalStatus = 'completed';
        $em->persist($seed);
        $em->flush();

        /** @var DeferredSubagentChildRepository $childRepo */
        $childRepo = self::getContainer()->get(DeferredSubagentChildRepository::class);
        $intent = new DeferredSubagentBatchChildIntentDTO(1, $childRunId, $newArtifactId, 'scout', 'continue after handoff', 'new/model', 'high');
        $childRepo->insertReservedChild($newBatchLifecycleId, $intent);
        $em->clear();

        $rebound = $childRepo->findByChildRunId($childRunId);
        $this->assertNotNull($rebound);
        $this->assertSame($newBatchLifecycleId, $rebound->batchLifecycleId);
        $this->assertSame(1, $rebound->batchIndex);
        $this->assertSame($newArtifactId, $rebound->artifactId);
        $this->assertSame('continue after handoff', $rebound->task);
        $this->assertSame('new/model', $rebound->launchModel);
        $this->assertSame('high', $rebound->launchReasoning);
        $this->assertSame(DeferredSubagentChildLaunchStatusEnum::Reserved, $rebound->launchStatus);
        $this->assertSame(5, $rebound->childEventCursor);
        $this->assertNull($rebound->terminalCompletedAt);
        $this->assertNull($rebound->terminalStatus);

        $projection = $rebound->childLifecycleProjection;
        $this->assertNotNull($projection);
        $this->assertSame(RunStatus::Running, $projection->childStatus);
        $this->assertSame(5, $projection->lastCommittedSeq);
        $this->assertSame(12345, $projection->latestInputTokens);
        $this->assertSame(200000, $projection->contextWindow);
        $this->assertSame('new/model', $projection->model);
        $this->assertSame('high', $projection->reasoning);

        // Second reserve against the same new batch/index converges without another unique conflict.
        $childRepo->insertReservedChild($newBatchLifecycleId, $intent);
        $em->clear();
        $again = $childRepo->findByChildRunId($childRunId);
        $this->assertNotNull($again);
        $this->assertSame($newBatchLifecycleId, $again->batchLifecycleId);
        $this->assertSame(DeferredSubagentChildLaunchStatusEnum::Reserved, $again->launchStatus);
        $this->assertSame(5, $again->childEventCursor);
    }

    /**
     * @param list<AgentDefinitionDTO> $definitions
     */
    private function buildBatchLaunchService(
        AgentRunnerInterface $agentRunner,
        array $definitions,
        ?LoggerInterface $logger = null,
        ?AgentsConfig $agentsConfig = null,
    ): DeferredSubagentBatchLaunchService {
        $logger ??= new TestLogger();
        $artifactLifecycle = self::getContainer()->get(ChildRunArtifactLifecycleService::class);
        $definitionPolicy = new SubagentLaunchDefinitionPolicyService(
            new AgentDefinitionCatalog($definitions),
            self::getContainer()->get(AgentDepthGuard::class),
            self::getContainer()->get(AgentToolPolicyResolver::class),
            self::getContainer()->get(RunRelationshipReader::class),
        );
        $appConfig = self::getContainer()->get(AppConfig::class);
        $launchInputFactory = new SubagentChildLaunchInputFactory(
            self::getContainer()->get(AgentPromptBuilder::class),
            self::getContainer()->get(SkillsContextBuilder::class),
            $appConfig,
            self::getContainer()->get(ChildExtensionSelectionService::class),
            self::getContainer()->get(ToolRegistry::class),
            self::getContainer()->get(RunStartedMetadataReader::class),
            self::getContainer()->get(ModelResolver::class),
            self::getContainer()->get(McpContextBuilder::class),
            self::getContainer()->get(HatfieldToolsContextBuilder::class),
            self::getContainer()->get(SubagentToolSetResolver::class),
            self::getContainer()->get(ToolSurfaceToolSetResolver::class),
            self::getContainer()->get(SessionScratchDirectory::class),
        );
        $launchPreparation = new SubagentLaunchPreparationService(
            $definitionPolicy,
            $artifactLifecycle,
            $launchInputFactory,
        );
        $lifecyclePolicyFactory = self::getContainer()->get(ChildRunBatchLifecyclePolicyDTO::class);
        $identityFactory = new DeferredSubagentBatchIdentityFactory();
        $runtimeStart = new DeferredSubagentBatchRuntimeStartService(
            self::getContainer()->get(RunOperationalStatusReaderInterface::class),
            $agentRunner,
            $artifactLifecycle,
            self::getContainer()->get(SubagentChildRunArtifactFinalizer::class),
            $lifecyclePolicyFactory,
            $logger,
        );
        $batchPreparation = new DeferredSubagentBatchPreparationService(
            self::getContainer()->get(RunOperationalStatusReaderInterface::class),
            $launchPreparation,
            $identityFactory,
            $artifactLifecycle,
            $launchInputFactory,
        );

        return new DeferredSubagentBatchLaunchService(
            $batchPreparation,
            self::getContainer()->get(DeferredSubagentBatchRepository::class),
            $runtimeStart,
            self::getContainer()->get(StackToolExecutionContextAccessor::class),
            $agentsConfig ?? self::getContainer()->get(AgentsConfig::class),
            $logger,
        );
    }

    private function definition(string $name): AgentDefinitionDTO
    {
        return new AgentDefinitionDTO(
            name: $name,
            description: 'Parallel worker',
            tools: ['read'],
            instructions: 'Test.',
        );
    }

    private function prepareLaunch(DeferredSubagentBatchLaunchService $service, string $parentRunId, string $toolCallId, string $agentName, string $task, string $toolName = 'subagent'): void
    {
        self::getContainer()->get(RunOperationalProjectionRepository::class)->replace(
            new RunState($parentRunId, RunStatus::Running),
        );
    }

    private function withToolContext(string $parentRunId, string $toolCallId, callable $callback): mixed
    {
        self::getContainer()->get(RunOperationalProjectionRepository::class)->replace(
            new RunState($parentRunId, RunStatus::Running),
        );
        $accessor = self::getContainer()->get(StackToolExecutionContextAccessor::class);
        $context = new ToolContext(
            runId: $parentRunId,
            turnNo: 2,
            toolCallId: $toolCallId,
            toolName: 'subagent',
            cancellationToken: new NullCancellationToken(),
            timeoutSeconds: 120,
            orderIndex: 0,
            parentModel: 'test-model',
            launchContext: new ToolLaunchContextDTO(
                producingRunId: $parentRunId,
                producingTurnNo: 2,
                producingModel: 'test-model',
                agentsContext: 'AGENTS',
            ),
        );

        return $accessor->with($context, $callback);
    }
}
