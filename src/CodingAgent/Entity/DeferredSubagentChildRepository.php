<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Entity;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\CodingAgent\Agent\Artifact\AgentArtifactEntryDTO;
use Ineersa\CodingAgent\Agent\Artifact\AgentArtifactStatusEnum;
use Ineersa\CodingAgent\Agent\Artifact\AgentIdFactory;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Launch\DeferredSubagentBatchChildIntentDTO;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Launch\DeferredSubagentBatchLaunchStatusEnum;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Projection\DeferredSubagentChildProjectionDTO;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Deferred\DeferredChildRunLifecycleProjectionDTO;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Serializer\Exception\ExceptionInterface as SerializerExceptionInterface;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Component\Uid\UuidV7;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * @extends ServiceEntityRepository<DeferredSubagentChild>
 */
final class DeferredSubagentChildRepository extends ServiceEntityRepository
{
    /** SQL for the invocation a `child` row works for: its latest resume that reached it, else its launch. */
    public const string LATEST_INVOCATION = "COALESCE((SELECT resume.lifecycle_id FROM deferred_subagent_batch resume
        WHERE resume.resumed_child_run_id = child.child_run_id AND resume.launch_status <> 'failed' ORDER BY resume.id DESC LIMIT 1), child.batch_lifecycle_id)";

    /** A child as its parent's tools see it: its status is the outcome of its latest invocation. */
    private const string ENTRY = 'SELECT child.artifact_id, launch.parent_run_id, child.child_run_id, child.agent_name, child.agent_id, child.created_at, child.child_event_cursor,
            batch.launch_status, batch.interruption_kind, batch.resumed_child_run_id, batch.started_at, batch.terminal_completion_enqueued_at, batch.outcome, batch.outcome_summary, batch.outcome_failure_reason
        FROM deferred_subagent_child child
        JOIN deferred_subagent_batch launch ON launch.lifecycle_id = child.batch_lifecycle_id
        JOIN deferred_subagent_batch batch ON batch.lifecycle_id = '.self::LATEST_INVOCATION;

    public function __construct(
        ManagerRegistry $registry,
        private readonly SerializerInterface $serializer,
        private readonly ValidatorInterface $validator,
        private readonly ClockInterface $clock,
        private readonly AgentIdFactory $agentIds,
    ) {
        parent::__construct($registry, DeferredSubagentChild::class);
    }

    public function findByChildRunId(string $childRunId): ?DeferredSubagentChildProjectionDTO
    {
        $row = $this->getEntityManager()->getConnection()->fetchAssociative(
            'SELECT * FROM deferred_subagent_child WHERE child_run_id = ?', [$childRunId],
        );

        return false === $row ? null : $this->snapshot($row);
    }

    /** Runs on every commit of every run, so it reads no projection. */
    public function findLatestLifecycleId(string $childRunId): ?string
    {
        $lifecycleId = $this->getEntityManager()->getConnection()->fetchOne('SELECT '.self::LATEST_INVOCATION.' FROM deferred_subagent_child child WHERE child.child_run_id = ?', [$childRunId]);

        return false === $lifecycleId ? null : (string) $lifecycleId;
    }

    public function findProviderCacheKey(string $childRunId): ?string
    {
        $key = $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT provider_cache_key FROM deferred_subagent_child WHERE child_run_id = ?',
            [$childRunId],
        );

        if (false === $key) {
            return null;
        }
        if (!\is_string($key) || '' === $key) {
            throw new \RuntimeException(\sprintf('Child run "%s" is missing a provider_cache_key.', $childRunId));
        }

        return $key;
    }

    /**
     * The child as one invocation sees it. A resume starts from a fresh projection: until the child starts it,
     * its row still describes the invocation before.
     *
     * @param array<string, mixed> $batch the row of the invocation; one of 0.4.4 has no child left after a resume
     */
    public function findOfInvocation(array $batch): ?DeferredSubagentChildProjectionDTO
    {
        $resumed = $batch['resumed_child_run_id'];
        $row = $this->getEntityManager()->getConnection()->fetchAssociative(
            \sprintf('SELECT * FROM deferred_subagent_child WHERE %s = ?', null === $resumed ? 'batch_lifecycle_id' : 'child_run_id'), [$resumed ?? $batch['lifecycle_id']],
        );
        if (false === $row) {
            return null;
        }
        if (null === $resumed) {
            return $this->snapshot($row);
        }

        $row['task'] = $batch['resume_task'];
        $child = $this->snapshot($row);
        $after = (int) $batch['resume_after_sequence'];
        if ($child->childEventCursor > $after) {
            return $child;
        }
        $previous = $child->childLifecycleProjection;

        return new DeferredSubagentChildProjectionDTO(...[...get_object_vars($child),
            'childEventCursor' => $after,
            'terminalCompletedAt' => null,
            'terminalStatus' => null,
            'childLifecycleProjection' => new DeferredChildRunLifecycleProjectionDTO(
                childStatus: RunStatus::Queued,
                childTurnNo: 0,
                lastCommittedSeq: $after,
                model: $child->launchModel,
                reasoning: $child->launchReasoning,
                latestInputTokens: null === $previous ? 0 : $previous->latestInputTokens,
                contextWindow: $previous?->contextWindow,
                cacheReadTokens: $previous?->cacheReadTokens,
                cacheInputTokens: $previous?->cacheInputTokens,
            ),
        ]);
    }

    /** Null when the run is not a child, which includes every parent session. */
    public function findEntry(string $childRunId): ?AgentArtifactEntryDTO
    {
        $row = $this->getEntityManager()->getConnection()->fetchAssociative(self::ENTRY.' WHERE child.child_run_id = ?', [$childRunId]);

        return false === $row ? null : $this->entry($row);
    }

    /** An agent_id names a child only within its parent. */
    public function findEntryByAgentId(string $parentRunId, string $agentId): ?AgentArtifactEntryDTO
    {
        $row = $this->getEntityManager()->getConnection()->fetchAssociative(self::ENTRY.' WHERE launch.parent_run_id = ? AND child.agent_id = ?', [$parentRunId, $agentId]);

        return false === $row ? null : $this->entry($row);
    }

    /** @return list<string> in launch order */
    public function findChildRunIds(string $parentRunId): array
    {
        return array_map(strval(...), $this->getEntityManager()->getConnection()->fetchFirstColumn(
            'SELECT child.child_run_id FROM deferred_subagent_batch launch
             JOIN deferred_subagent_child child ON child.batch_lifecycle_id = launch.lifecycle_id
             WHERE launch.parent_run_id = ? ORDER BY child.id',
            [$parentRunId],
        ));
    }

    /** Runs in the reservation transaction, after its first write: no other launch can take the same position. */
    public function insertReservedChild(string $batchLifecycleId, string $parentRunId, DeferredSubagentBatchChildIntentDTO $intent): void
    {
        $now = $this->clock->now()->format('Y-m-d H:i:s');
        $this->getEntityManager()->getConnection()->insert('deferred_subagent_child', [
            'batch_lifecycle_id' => $batchLifecycleId,
            'child_run_id' => $intent->childRunId,
            'artifact_id' => $intent->artifactId,
            'agent_id' => $this->agentIds->forPosition($parentRunId, \count($this->findChildRunIds($parentRunId))),
            'agent_name' => $intent->agentName,
            'task' => $intent->task,
            'launch_model' => $intent->launchModel,
            'launch_reasoning' => $intent->launchReasoning,
            'child_event_cursor' => 0,
            'provider_cache_key' => UuidV7::v7()->toRfc4122(),
            'projection_version' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * @param array<string, mixed>|null $raw
     */
    private function decodeChildLifecycleProjection(?array $raw): ?DeferredChildRunLifecycleProjectionDTO
    {
        if (null === $raw || [] === $raw) {
            return null;
        }

        try {
            /** @var DeferredChildRunLifecycleProjectionDTO $projection */
            $projection = $this->serializer->deserialize(
                json_encode($raw, \JSON_THROW_ON_ERROR),
                DeferredChildRunLifecycleProjectionDTO::class,
                'json',
            );
        } catch (SerializerExceptionInterface|\TypeError|\ValueError|\JsonException $exception) {
            throw new \InvalidArgumentException(\sprintf('Invalid deferred child lifecycle projection: %s', $exception->getMessage()), 0, $exception);
        }

        $violations = $this->validator->validate($projection);
        if ($violations->count() > 0) {
            throw new \InvalidArgumentException(\sprintf('Invalid deferred child lifecycle projection: validation failed with %d violation(s).', $violations->count()), 0, new ValidationFailedException($projection, $violations));
        }

        return $projection;
    }

    /** @param array<string, mixed> $row */
    private function entry(array $row): AgentArtifactEntryDTO
    {
        $settledAt = $row['terminal_completion_enqueued_at'];

        return new AgentArtifactEntryDTO(
            artifactId: $row['artifact_id'],
            parentRunId: $row['parent_run_id'],
            agentRunId: $row['child_run_id'],
            agentName: $row['agent_name'],
            agentId: $row['agent_id'],
            status: match (true) {
                null !== $row['outcome'] => AgentArtifactStatusEnum::from($row['outcome']),
                DeferredSubagentBatchLaunchStatusEnum::Failed->value === $row['launch_status'] => AgentArtifactStatusEnum::Failed,
                // Never sent to the child. After a crash its call is not delivered either, so nothing else ends it.
                null !== $row['resumed_child_run_id'] && null !== $row['interruption_kind'] && DeferredSubagentBatchLaunchStatusEnum::Reserved->value === $row['launch_status'] => AgentArtifactStatusEnum::Cancelled,
                null === $row['resumed_child_run_id'] && null === $settledAt && 0 === (int) $row['child_event_cursor'] => AgentArtifactStatusEnum::Pending,
                default => AgentArtifactStatusEnum::Running,
            },
            createdAt: new \DateTimeImmutable($row['created_at']),
            startedAt: null === $row['started_at'] ? null : new \DateTimeImmutable($row['started_at']),
            completedAt: null === $settledAt ? null : new \DateTimeImmutable($settledAt),
            summary: $row['outcome_summary'],
            failureReason: $row['outcome_failure_reason'],
        );
    }

    /** @param array<string, mixed> $row */
    private function snapshot(array $row): DeferredSubagentChildProjectionDTO
    {
        return new DeferredSubagentChildProjectionDTO(
            childRunId: $row['child_run_id'],
            artifactId: $row['artifact_id'],
            agentName: $row['agent_name'],
            task: $row['task'],
            launchModel: $row['launch_model'],
            launchReasoning: $row['launch_reasoning'],
            childEventCursor: (int) $row['child_event_cursor'],
            childLifecycleProjection: $this->decodeChildLifecycleProjection(null === $row['child_lifecycle_projection'] ? null : json_decode($row['child_lifecycle_projection'], true, flags: \JSON_THROW_ON_ERROR)),
            terminalCompletedAt: null === $row['terminal_completed_at'] ? null : new \DateTimeImmutable($row['terminal_completed_at']),
            terminalStatus: $row['terminal_status'],
            projectionVersion: (int) $row['projection_version'],
            agentId: $row['agent_id'],
        );
    }
}
