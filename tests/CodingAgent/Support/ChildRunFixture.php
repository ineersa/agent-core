<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Support;

use Ineersa\AgentCore\Application\Handler\ToolBatchCollector;
use Ineersa\AgentCore\Contract\Tool\ToolBatchStoreInterface;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Domain\Message\ExecuteToolCall;
use Ineersa\AgentCore\Tests\Support\PreparedEventStoreSeeder;
use Ineersa\AgentCore\Tests\Support\TestToolBatchRegistration;
use Ineersa\CodingAgent\Agent\Artifact\AgentArtifactEntryDTO;
use Ineersa\CodingAgent\Agent\Artifact\AgentArtifactRegistry;
use Ineersa\CodingAgent\Agent\Artifact\AgentArtifactStatusEnum;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Launch\DeferredSubagentBatchChildIntentDTO;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Launch\DeferredSubagentBatchIdentityFactory;
use Ineersa\CodingAgent\Entity\DeferredSubagentBatchRepository;
use Ineersa\CodingAgent\Entity\DeferredSubagentChildRepository;
use Ineersa\CodingAgent\Session\SessionRunEventStore;
use Psr\Container\ContainerInterface;

/** Seeds the rows of a child run, and the outcome of its invocation. */
final class ChildRunFixture
{
    public static function create(
        ContainerInterface $container,
        string $parentRunId,
        string $artifactId,
        string $childRunId,
        string $agentName = 'scout',
    ): AgentArtifactEntryDTO {
        $container->get(DeferredSubagentBatchRepository::class)->reserveBatch(
            $artifactId.'-batch', $parentRunId, 1, $artifactId.'-call', 0, new \DateTimeImmutable('+1 hour'),
            new DeferredSubagentBatchChildIntentDTO($childRunId, $artifactId, $agentName, 'task', 'model', 'medium'),
        );

        return $container->get(DeferredSubagentChildRepository::class)->findEntry($childRunId) ?? throw new \LogicException('Reserved child is missing.');
    }

    /** The parent's model made the call, and its step still waits for the result. */
    public static function parentCall(ContainerInterface $container, string $parentRunId, string $toolCallId, int $turnNo = 1): void
    {
        PreparedEventStoreSeeder::appendMany($container->get(SessionRunEventStore::class), [
            RunEvent::forAppend($parentRunId, $turnNo, 'turn_advanced', ['turn_no' => $turnNo, 'step_id' => 'step']),
            RunEvent::forAppend($parentRunId, $turnNo, 'llm_step_completed', ['assistant_message' => ['role' => 'assistant', 'tool_calls' => [['id' => $toolCallId]]]]),
        ]);
    }

    /** The parent's step has a registered batch, in which this call has no result yet. */
    public static function registeredCall(ContainerInterface $container, string $parentRunId, string $toolCallId, int $turnNo = 1): void
    {
        $batches = $container->get(ToolBatchStoreInterface::class);
        $stepId = 'step-'.$toolCallId;
        TestToolBatchRegistration::register(new ToolBatchCollector($batches), $batches, $parentRunId, $turnNo, $stepId, [
            new ExecuteToolCall($parentRunId, $turnNo, $stepId, 1, $toolCallId, $toolCallId, 'subagent', [], 0),
        ]);
    }

    /** The result of the child's latest invocation was sent, after its handoff was written. */
    public static function settle(ContainerInterface $container, string $childRunId, AgentArtifactStatusEnum $outcome, string $summary = '', ?string $handoff = null, string $failureReason = ''): void
    {
        $batches = $container->get(DeferredSubagentBatchRepository::class);
        $batch = $batches->findLatestOfChild($childRunId);
        $container->get(AgentArtifactRegistry::class)->storeHandoff($batch->parentRunId, $batch->child()->artifactId, new DeferredSubagentBatchIdentityFactory()->handoffId($batch->lifecycleId, $outcome), $handoff ?? $summary);
        $batches->markTerminalCompletionEnqueued($batch->lifecycleId, new \DateTimeImmutable(), $batch->projectionVersion, $outcome, $summary, $failureReason);
    }
}
