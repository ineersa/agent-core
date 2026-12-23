<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Entity;

use Doctrine\ORM\Mapping as ORM;
use Ineersa\CodingAgent\Agent\Artifact\AgentArtifactStatusEnum;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Launch\DeferredSubagentBatchLaunchStatusEnum;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Deferred\DeferredSubagentInterruptionKindEnum;

#[ORM\Entity]
#[ORM\Table(name: 'deferred_subagent_batch')]
#[ORM\UniqueConstraint(name: 'uniq_deferred_subagent_batch_lifecycle', columns: ['lifecycle_id'])]
#[ORM\UniqueConstraint(name: 'uniq_deferred_subagent_batch_parent_tool', columns: ['parent_run_id', 'parent_tool_call_id'])]
#[ORM\Index(name: 'idx_batch_resumed_child', columns: ['resumed_child_run_id'])]
#[ORM\Index(name: 'idx_batch_unfinished', columns: ['parent_run_id', 'terminal_completion_enqueued_at'])]
#[ORM\HasLifecycleCallbacks]
class DeferredSubagentBatch
{
    use TimestampableLifecycleTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'AUTO')]
    #[ORM\Column(type: 'integer')]
    public int $id = 0;

    #[ORM\Column(name: 'lifecycle_id', type: 'string', length: 36)]
    public string $lifecycleId = '';

    #[ORM\Column(name: 'parent_run_id', type: 'string', length: 255)]
    public string $parentRunId = '';

    #[ORM\Column(name: 'parent_turn_no', type: 'integer')]
    public int $parentTurnNo = 0;

    #[ORM\Column(name: 'parent_tool_call_id', type: 'string', length: 255)]
    public string $parentToolCallId = '';

    #[ORM\Column(name: 'parent_order_index', type: 'integer')]
    public int $parentOrderIndex = 0;

    /**
     * Canonical parent execution model snapshot at tool-call time.
     * Required for child inheritance on retry/recovery; missing rows fail closed.
     */
    #[ORM\Column(name: 'parent_model', type: 'string', length: 255, nullable: true)]
    public ?string $parentModel = null;

    #[ORM\Column(name: 'launch_status', type: 'string', length: 32, enumType: DeferredSubagentBatchLaunchStatusEnum::class)]
    public DeferredSubagentBatchLaunchStatusEnum $launchStatus = DeferredSubagentBatchLaunchStatusEnum::Reserved;

    #[ORM\Column(name: 'terminal_completion_enqueued_at', type: 'datetime_immutable', nullable: true)]
    public ?\DateTimeImmutable $terminalCompletionEnqueuedAt = null;

    /** What the parent was told, set with terminal_completion_enqueued_at. Null for invocations settled by 0.4.4. */
    #[ORM\Column(name: 'outcome', type: 'string', length: 32, enumType: AgentArtifactStatusEnum::class, nullable: true)]
    public ?AgentArtifactStatusEnum $outcome = null;

    /** Shortened. The handoff file has the full text. Not nullable, for the same reason as resume_task. */
    #[ORM\Column(name: 'outcome_summary', type: 'text', options: ['default' => ''])]
    public string $outcomeSummary = '';

    #[ORM\Column(name: 'outcome_failure_reason', type: 'text', options: ['default' => ''])]
    public string $outcomeFailureReason = '';

    #[ORM\Column(name: 'backgrounded_at', type: 'datetime_immutable', nullable: true)]
    public ?\DateTimeImmutable $backgroundedAt = null;

    /** The child an agent_resume continues. Null when this invocation launched its child, which then points here. */
    #[ORM\Column(name: 'resumed_child_run_id', type: 'string', length: 36, nullable: true)]
    public ?string $resumedChildRunId = null;

    /** Not nullable: the generated migration would otherwise rename the dropped completion_source to it. */
    #[ORM\Column(name: 'resume_task', type: 'text', options: ['default' => ''])]
    public string $resumeTask = '';

    /** Last event of the child before this resume. What the child did up to here belongs to earlier invocations. */
    #[ORM\Column(name: 'resume_after_sequence', type: 'integer', nullable: true)]
    public ?int $resumeAfterSequence = null;

    #[ORM\Version]
    #[ORM\Column(name: 'projection_version', type: 'integer', options: ['default' => 1])]
    public int $projectionVersion = 1;

    #[ORM\Column(name: 'started_at', type: 'datetime_immutable', nullable: true)]
    public ?\DateTimeImmutable $startedAt = null;

    #[ORM\Column(name: 'deadline_at', type: 'datetime_immutable', nullable: true)]
    public ?\DateTimeImmutable $deadlineAt = null;

    #[ORM\Column(name: 'interruption_kind', type: 'string', length: 32, enumType: DeferredSubagentInterruptionKindEnum::class, nullable: true)]
    public ?DeferredSubagentInterruptionKindEnum $interruptionKind = null;

    #[ORM\Column(name: 'created_at', type: 'datetime_immutable')]
    public \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: 'datetime_immutable')]
    public \DateTimeImmutable $updatedAt;

    public function __construct()
    {
        $now = new \DateTimeImmutable();
        $this->createdAt = $now;
        $this->updatedAt = $now;
    }
}
