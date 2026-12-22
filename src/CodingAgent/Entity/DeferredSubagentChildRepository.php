<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Entity;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\Query;
use Doctrine\Persistence\ManagerRegistry;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Launch\DeferredSubagentBatchChildIntentDTO;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Projection\DeferredSubagentChildLaunchStatusEnum;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Projection\DeferredSubagentChildProjectionDTO;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Deferred\DeferredChildRunLifecycleProjectionDTO;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Serializer\Exception\ExceptionInterface as SerializerExceptionInterface;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Component\Uid\UuidV7;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * @extends ServiceEntityRepository<DeferredSubagentChild>
 */
final class DeferredSubagentChildRepository extends ServiceEntityRepository
{
    public function __construct(
        ManagerRegistry $registry,
        private readonly SerializerInterface $serializer,
        private readonly ValidatorInterface $validator,
        private readonly ClockInterface $clock,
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

    /** Every child run is reserved here before its artifact exists; agent_resume rebinds the same row. */
    public function findParentRunId(string $childRunId): ?string
    {
        $parent = $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT batch.parent_run_id FROM deferred_subagent_child child
             JOIN deferred_subagent_batch batch ON batch.lifecycle_id = child.batch_lifecycle_id
             WHERE child.child_run_id = ?',
            [$childRunId],
        );

        return false === $parent ? null : (string) $parent;
    }

    /** @return array<string, mixed>|null the stored columns, to restore them after a failed resume */
    public function findRow(string $childRunId): ?array
    {
        $row = $this->getEntityManager()->getConnection()->fetchAssociative(
            'SELECT * FROM deferred_subagent_child WHERE child_run_id = ?', [$childRunId],
        );

        return false === $row ? null : $row;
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
     * @return list<DeferredSubagentChildProjectionDTO>
     */
    public function findOrderedByBatchLifecycleId(string $batchLifecycleId): array
    {
        return array_map($this->snapshot(...), $this->getEntityManager()->getConnection()->fetchAllAssociative(
            'SELECT * FROM deferred_subagent_child WHERE batch_lifecycle_id = ? ORDER BY batch_index', [$batchLifecycleId],
        ));
    }

    /**
     * Reserve the child of one invocation. agent_resume takes over the row its child already has.
     *
     * A taken-over row starts at the verified terminal cut so only post-resume events are observed,
     * loses its terminal markers, and gets a Running lifecycle projection.
     */
    public function insertReservedChild(string $batchLifecycleId, DeferredSubagentBatchChildIntentDTO $intent): void
    {
        $conn = $this->getEntityManager()->getConnection();
        $now = $this->clock->now()->format('Y-m-d H:i:s');
        $existing = $this->findByChildRunId($intent->childRunId);
        // A settled timeout ignores late observations. Resume admission already
        // verified the terminal sequence against the actual canonical tail.
        $cursor = $intent->resumeAfterSequence ?? $existing->childEventCursor ?? 0;
        $reservation = [
            'batch_lifecycle_id' => $batchLifecycleId,
            'batch_index' => $intent->batchIndex,
            'artifact_id' => $intent->artifactId,
            'agent_name' => $intent->agentName,
            'task' => $intent->task,
            'launch_model' => $intent->launchModel,
            'launch_reasoning' => $intent->launchReasoning,
            'launch_status' => DeferredSubagentChildLaunchStatusEnum::Reserved->value,
            'child_event_cursor' => $cursor,
            'updated_at' => $now,
        ];

        if (null === $existing) {
            $conn->insert('deferred_subagent_child', $reservation + [
                'child_run_id' => $intent->childRunId,
                'provider_cache_key' => UuidV7::v7()->toRfc4122(),
                'projection_version' => 1,
                'created_at' => $now,
            ]);

            return;
        }

        $previous = $existing->childLifecycleProjection;
        $projection = new DeferredChildRunLifecycleProjectionDTO(
            childStatus: RunStatus::Running,
            childTurnNo: 0,
            lastCommittedSeq: $cursor,
            model: $intent->launchModel,
            reasoning: $intent->launchReasoning,
            latestInputTokens: null === $previous ? 0 : $previous->latestInputTokens,
            contextWindow: $previous?->contextWindow,
            cacheReadTokens: $previous?->cacheReadTokens,
            cacheInputTokens: $previous?->cacheInputTokens,
        );
        $conn->update('deferred_subagent_child', $reservation + [
            'child_lifecycle_projection' => $this->serializer->serialize($projection, 'json', [AbstractObjectNormalizer::SKIP_NULL_VALUES => true]),
            'terminal_completed_at' => null,
            'terminal_status' => null,
        ], ['child_run_id' => $intent->childRunId]);
    }

    public function findEntityByBatchLifecycleAndIndex(string $batchLifecycleId, int $batchIndex): ?DeferredSubagentChild
    {
        $row = $this->findFreshOneBy([
            'batchLifecycleId' => $batchLifecycleId,
            'batchIndex' => $batchIndex,
        ]);

        return $row instanceof DeferredSubagentChild ? $row : null;
    }

    /**
     * @param array<string, mixed>|null $raw
     */
    public function decodeChildLifecycleProjection(?array $raw): ?DeferredChildRunLifecycleProjectionDTO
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

    /**
     * Load one child with committed mutable fields (status/cursor/projection).
     *
     * @param array<string, mixed> $criteria
     */
    private function findFreshOneBy(array $criteria): ?DeferredSubagentChild
    {
        $qb = $this->createQueryBuilder('c');
        $i = 0;
        foreach ($criteria as $field => $value) {
            $param = 'p'.$i;
            $qb->andWhere(\sprintf('c.%s = :%s', $field, $param))
                ->setParameter($param, $value);
            ++$i;
        }

        $row = $qb->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        return $row instanceof DeferredSubagentChild ? $row : null;
    }

    /** @param array<string, mixed> $row */
    private function snapshot(array $row): DeferredSubagentChildProjectionDTO
    {
        return new DeferredSubagentChildProjectionDTO(
            batchLifecycleId: $row['batch_lifecycle_id'],
            batchIndex: (int) $row['batch_index'],
            childRunId: $row['child_run_id'],
            artifactId: $row['artifact_id'],
            agentName: $row['agent_name'],
            task: $row['task'],
            launchModel: $row['launch_model'],
            launchReasoning: $row['launch_reasoning'],
            launchStatus: DeferredSubagentChildLaunchStatusEnum::from($row['launch_status']),
            childEventCursor: (int) $row['child_event_cursor'],
            childLifecycleProjection: $this->decodeChildLifecycleProjection(null === $row['child_lifecycle_projection'] ? null : json_decode($row['child_lifecycle_projection'], true, flags: \JSON_THROW_ON_ERROR)),
            startedAt: null === $row['started_at'] ? null : new \DateTimeImmutable($row['started_at']),
            terminalCompletedAt: null === $row['terminal_completed_at'] ? null : new \DateTimeImmutable($row['terminal_completed_at']),
            terminalStatus: $row['terminal_status'],
            projectionVersion: (int) $row['projection_version'],
        );
    }
}
