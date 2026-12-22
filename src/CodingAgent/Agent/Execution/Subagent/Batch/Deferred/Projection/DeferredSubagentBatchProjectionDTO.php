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
    public function __construct(
        public string $lifecycleId,
        public string $parentRunId,
        public int $parentTurnNo,
        public string $parentToolCallId,
        public int $parentOrderIndex,
        public DeferredSubagentBatchLaunchStatusEnum $launchStatus,
        public int $deliveredProgressRevision,
        public ?\DateTimeImmutable $terminalCompletionEnqueuedAt,
        public ?\DateTimeImmutable $startedAt,
        public ?\DateTimeImmutable $deadlineAt,
        public \DateTimeImmutable $createdAt,
        public int $projectionVersion,
        public ?DeferredSubagentChildProjectionDTO $child,
        public ?DeferredSubagentInterruptionKindEnum $interruptionKind = null,
        public ?\DateTimeImmutable $interruptionProgressEnqueuedAt = null,
        public ?string $parentModel = null,
        public ?\DateTimeImmutable $backgroundedAt = null,
        public ?DeferredSubagentCompletionSourceDTO $completionSource = null,
    ) {
    }

    /** The child this invocation started. A settled invocation has none left after a resume took its child over. */
    public function child(): DeferredSubagentChildProjectionDTO
    {
        return $this->child ?? throw new ToolCallException('Deferred invocation requires its reserved child.', retryable: false);
    }
}
