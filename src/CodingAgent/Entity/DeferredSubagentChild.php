<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Entity;

use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\UuidV7;

#[ORM\Entity]
#[ORM\Table(name: 'deferred_subagent_child')]
#[ORM\UniqueConstraint(name: 'uniq_deferred_subagent_child_run', columns: ['child_run_id'])]
#[ORM\Index(name: 'idx_child_batch', columns: ['batch_lifecycle_id'])]
#[ORM\Index(name: 'idx_child_active', columns: ['terminal_status', 'terminal_completed_at', 'batch_lifecycle_id'])]
#[ORM\HasLifecycleCallbacks]
class DeferredSubagentChild
{
    use TimestampableLifecycleTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'AUTO')]
    #[ORM\Column(type: 'integer')]
    public int $id = 0;

    /** The invocation that launched this child. A resume refers to the child and never changes this. */
    #[ORM\Column(name: 'batch_lifecycle_id', type: 'string', length: 36)]
    public string $batchLifecycleId = '';

    #[ORM\Column(name: 'child_run_id', type: 'string', length: 36, unique: true)]
    public string $childRunId = '';

    // Stable provider identity survives turns, worker recreation, and resumes.
    #[ORM\Column(name: 'provider_cache_key', type: 'string', length: 36, nullable: true)]
    public ?string $providerCacheKey = null;

    #[ORM\Column(name: 'artifact_id', type: 'string', length: 64)]
    public string $artifactId = '';

    /** Model-facing handle, unique within the parent. Null for children of 0.4.3 and older, which have no handle any more. */
    #[ORM\Column(name: 'agent_id', type: 'string', length: 32, nullable: true)]
    public ?string $agentId = null;

    #[ORM\Column(name: 'agent_name', type: 'string', length: 255)]
    public string $agentName = '';

    #[ORM\Column(type: 'text')]
    public string $task = '';

    // Concrete effective launch identity; set only via reservation insert / ORM hydrate.
    // Uninitialized until assigned — never default to empty string.
    #[ORM\Column(name: 'launch_model', type: 'string', length: 255)]
    public string $launchModel;

    #[ORM\Column(name: 'launch_reasoning', type: 'string', length: 64)]
    public string $launchReasoning;

    #[ORM\Column(name: 'child_event_cursor', type: 'integer')]
    public int $childEventCursor = 0;

    /** @var array<string, mixed>|null */
    #[ORM\Column(name: 'child_lifecycle_projection', type: 'json', nullable: true)]
    public ?array $childLifecycleProjection = null;

    #[ORM\Version]
    #[ORM\Column(name: 'projection_version', type: 'integer')]
    public int $projectionVersion = 1;

    #[ORM\Column(name: 'started_at', type: 'datetime_immutable', nullable: true)]
    public ?\DateTimeImmutable $startedAt = null;

    #[ORM\Column(name: 'terminal_completed_at', type: 'datetime_immutable', nullable: true)]
    public ?\DateTimeImmutable $terminalCompletedAt = null;

    #[ORM\Column(name: 'terminal_status', type: 'string', length: 32, nullable: true)]
    public ?string $terminalStatus = null;

    #[ORM\Column(name: 'created_at', type: 'datetime_immutable')]
    public \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: 'datetime_immutable')]
    public \DateTimeImmutable $updatedAt;

    public function __construct()
    {
        $now = new \DateTimeImmutable();
        $this->createdAt = $now;
        $this->updatedAt = $now;
        $this->providerCacheKey = UuidV7::v7()->toRfc4122();
    }
}
