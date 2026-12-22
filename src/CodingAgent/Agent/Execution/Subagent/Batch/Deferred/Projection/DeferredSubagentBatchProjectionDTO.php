<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Projection;

use Ineersa\AgentCore\Contract\Tool\ToolCallException;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Completion\DTO\DeferredSubagentCompletionSourceDTO;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Launch\DeferredSubagentBatchLaunchStatusEnum;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Deferred\DeferredSubagentInterruptionKindEnum;

/**
 * Durable batch projection with ordered child rows (Piece 4A).
 */
final readonly class DeferredSubagentBatchProjectionDTO
{
    /**
     * @param list<DeferredSubagentChildProjectionDTO> $children
     */
    public function __construct(
        public string $lifecycleId,
        public string $parentRunId,
        public int $parentTurnNo,
        public string $parentToolCallId,
        public int $parentOrderIndex,
        public DeferredSubagentBatchLaunchStatusEnum $launchStatus,
        public int $aggregateProgressRevision,
        public int $deliveredProgressRevision,
        public ?\DateTimeImmutable $terminalCompletionEnqueuedAt,
        public ?\DateTimeImmutable $startedAt,
        public ?\DateTimeImmutable $deadlineAt,
        public \DateTimeImmutable $createdAt,
        public int $projectionVersion,
        public array $children,
        public ?DeferredSubagentInterruptionKindEnum $interruptionKind = null,
        public ?\DateTimeImmutable $interruptionRequestedAt = null,
        public ?\DateTimeImmutable $interruptionProgressEnqueuedAt = null,
        public ?string $parentModel = null,
        public ?\DateTimeImmutable $backgroundedAt = null,
        public ?DeferredSubagentCompletionSourceDTO $completionSource = null,
    ) {
    }

    /**
     * The one child an invocation launches. Checked on use, not on load: stored
     * batches can have no row left after a resume took their child over, and
     * batches written by older releases can have several.
     */
    public function child(): DeferredSubagentChildProjectionDTO
    {
        return 1 === \count($this->children)
            ? $this->children[0]
            : throw new ToolCallException('Deferred invocation requires exactly one reserved child.', retryable: false);
    }
}
