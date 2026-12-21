<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Progress;

use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\CodingAgent\Agent\Artifact\AgentArtifactPathsDTO;
use Ineersa\CodingAgent\Agent\Artifact\AgentArtifactRegistry;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Projection\DeferredSubagentBatchProjectionDTO;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Projection\DeferredSubagentChildProjectionDTO;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Deferred\DeferredSubagentInterruptionKindEnum;
use Ineersa\CodingAgent\Runtime\DTO\SubagentProgressSnapshotDTO;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MonotonicClock;

/** Pure payload assembly for deferred invocation progress. Delivery owns revision, append, markers. */
final readonly class DeferredSubagentBatchProgressSnapshotFactory
{
    public function __construct(
        private AgentArtifactRegistry $artifacts,
        private LoggerInterface $logger,
        private ClockInterface $clock = new MonotonicClock(),
    ) {
    }

    /**
     * Build the invocation progress payload.
     */
    public function buildNormalPayload(DeferredSubagentBatchProjectionDTO $batch): SubagentProgressSnapshotDTO
    {
        $child = $this->requireExactlyOneChild($batch);
        $cp = $child->childLifecycleProjection;

        return $this->snapshot($batch, $child, null !== $cp ? $this->mapChildProgressStatus($cp->childStatus) : 'running');
    }

    /**
     * Build forced progress payload for interruption (single-child only).
     *
     * Single timeout → flat 'failed' payload.
     * Single parent-cancel → flat 'cancelled' payload.
     */
    public function buildSingleForcedPayload(DeferredSubagentBatchProjectionDTO $batch, DeferredSubagentInterruptionKindEnum $kind): SubagentProgressSnapshotDTO
    {
        return $this->snapshot(
            $batch,
            $this->requireExactlyOneChild($batch),
            DeferredSubagentInterruptionKindEnum::Timeout === $kind ? 'failed' : 'cancelled',
        );
    }

    private function requireExactlyOneChild(DeferredSubagentBatchProjectionDTO $batch): DeferredSubagentChildProjectionDTO
    {
        if (1 !== \count($batch->children)) {
            throw new \RuntimeException('Single batch progress requires exactly one child row.');
        }

        return $batch->children[0];
    }

    /**
     * Map the child's lifecycle projection, or its launch identity before one exists, into the snapshot.
     * The cache hit ratio is clamped to 0-100.
     */
    private function snapshot(DeferredSubagentBatchProjectionDTO $batch, DeferredSubagentChildProjectionDTO $child, string $status): SubagentProgressSnapshotDTO
    {
        $cp = $child->childLifecycleProjection;

        return new SubagentProgressSnapshotDTO(
            status: $status,
            agentName: $child->agentName,
            artifactId: $child->artifactId,
            agentRunId: $child->childRunId,
            taskSummary: $child->task,
            model: $cp->model ?? $child->launchModel,
            reasoning: $cp->reasoning ?? $child->launchReasoning,
            elapsedMs: $this->childElapsedMs($child, $batch),
            turnNo: $cp->childTurnNo ?? 0,
            toolCount: $cp->toolCount ?? 0,
            llmStepCount: $cp->llmStepCount ?? 0,
            inputTokens: $cp->inputTokens ?? 0,
            latestInputTokens: $cp->latestInputTokens ?? 0,
            outputTokens: $cp->outputTokens ?? 0,
            reasoningTokens: $cp->reasoningTokens ?? 0,
            totalTokens: $cp->totalTokens ?? 0,
            recentTools: $cp->recentTools ?? [],
            // The projection already holds zero cost, an unknown window and empty text as null.
            cost: $cp?->cost,
            contextWindow: $cp?->contextWindow,
            artifactPath: AgentArtifactPathsDTO::forArtifactId($child->artifactId)->artifactDir,
            assistantExcerpt: $cp?->assistantExcerpt,
            activeTool: $cp?->activeToolLine,
            cacheReadHitPercentage: null !== $cp?->cacheReadTokens && null !== $cp->cacheInputTokens && $cp->cacheInputTokens > 0
                ? min(100.0, max(0.0, 100.0 * $cp->cacheReadTokens / $cp->cacheInputTokens))
                : null,
            agentId: $this->displayAgentId($batch, $child),
        );
    }

    private function displayAgentId(DeferredSubagentBatchProjectionDTO $batch, DeferredSubagentChildProjectionDTO $child): ?string
    {
        try {
            return $this->artifacts->agentIdOf($batch->parentRunId, $child->artifactId);
        } catch (\RuntimeException $exception) {
            // Intentional local degradation: the card label is display-only and
            // must not stop progress delivery. Agent tools and the completion
            // still report the registry error itself.
            $this->logger->warning('deferred_subagent_batch.progress_agent_id_unavailable', [
                'batch_lifecycle_id' => $batch->lifecycleId,
                'parent_run_id' => $batch->parentRunId,
                'child_run_id' => $child->childRunId,
                'component' => 'agent.execution',
                'event_type' => 'deferred_subagent_batch.progress_agent_id_unavailable',
                'exception_class' => $exception::class,
                'error' => $exception->getMessage(),
            ]);

            return null;
        }
    }

    private function mapChildProgressStatus(RunStatus $status): string
    {
        return match ($status) {
            RunStatus::WaitingHuman => 'waiting_human',
            RunStatus::Completed => 'completed',
            RunStatus::Failed => 'failed',
            RunStatus::Cancelled, RunStatus::Cancelling => 'cancelled',
            default => 'running',
        };
    }

    private function childElapsedMs(
        DeferredSubagentChildProjectionDTO $child,
        DeferredSubagentBatchProjectionDTO $batch,
    ): int {
        $startedAt = $child->startedAt ?? $batch->startedAt;
        if (null === $startedAt) {
            return 0;
        }

        $endedAt = $child->terminalCompletedAt;
        if (null === $endedAt) {
            return $this->elapsedMsBetween($startedAt, $this->clock->now());
        }

        return $this->elapsedMsBetween($startedAt, $endedAt);
    }

    private function elapsedMsBetween(\DateTimeImmutable $startedAt, \DateTimeImmutable $endedAt): int
    {
        $delta = (float) $endedAt->format('U.u') - (float) $startedAt->format('U.u');

        return max(0, (int) round($delta * 1000));
    }
}
