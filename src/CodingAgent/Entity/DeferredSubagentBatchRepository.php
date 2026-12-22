<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Entity;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\OptimisticLockException;
use Doctrine\ORM\Query;
use Doctrine\ORM\Query\Expr\Join;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Ineersa\AgentCore\Contract\Tool\ChildLaunchToolName;
use Ineersa\AgentCore\Contract\Tool\ToolCallException;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Completion\DTO\DeferredSubagentCompletionSourceDTO;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Launch\DeferredSubagentBatchChildIntentDTO;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Launch\DeferredSubagentBatchIdentityFactory;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Launch\DeferredSubagentBatchLaunchStatusEnum;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Projection\DeferredSubagentBatchProjectionDTO;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Projection\DeferredSubagentChildLaunchStatusEnum;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Deferred\DeferredChildRunLifecycleProjectionDTO;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Deferred\DeferredSubagentInterruptionKindEnum;
use Ineersa\CodingAgent\Agent\Tool\AgentResumeToolHandler;
use Ineersa\CodingAgent\Runtime\Contract\DTO\ChildBackgroundCandidateDTO;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Serializer\SerializerInterface;

/**
 * @extends ServiceEntityRepository<DeferredSubagentBatch>
 */
final class DeferredSubagentBatchRepository extends ServiceEntityRepository
{
    public function __construct(
        ManagerRegistry $registry,
        private readonly DeferredSubagentChildRepository $childRepository,
        private readonly SerializerInterface $serializer,
        private readonly DeferredSubagentBatchIdentityFactory $identityFactory,
        private readonly ClockInterface $clock,
    ) {
        parent::__construct($registry, DeferredSubagentBatch::class);
    }

    public function findByParentRunAndToolCall(string $parentRunId, string $parentToolCallId): ?DeferredSubagentBatchProjectionDTO
    {
        $row = $this->getEntityManager()->getConnection()->fetchAssociative(
            'SELECT * FROM deferred_subagent_batch WHERE parent_run_id = ? AND parent_tool_call_id = ?', [$parentRunId, $parentToolCallId],
        );

        return false === $row ? null : $this->snapshot($row);
    }

    public function findEntityByLifecycleId(string $lifecycleId): ?DeferredSubagentBatch
    {
        $row = $this->findFreshOneBy(['lifecycleId' => $lifecycleId]);

        return $row instanceof DeferredSubagentBatch ? $row : null;
    }

    /** @return list<ChildBackgroundCandidateDTO> */
    public function findBackgroundCandidates(string $parentRunId): array
    {
        return array_map($this->backgroundCandidate(...), $this->backgroundCandidateQuery($parentRunId)->getQuery()->getArrayResult());
    }

    public function findBackgroundCandidate(string $parentRunId, string $lifecycleId, string $toolCallId): ?ChildBackgroundCandidateDTO
    {
        $row = $this->backgroundCandidateQuery($parentRunId)
            ->andWhere('batch.lifecycleId = :lifecycleId')
            ->andWhere('batch.parentToolCallId = :toolCallId')
            ->setParameter('lifecycleId', $lifecycleId)
            ->setParameter('toolCallId', $toolCallId)
            ->getQuery()->getOneOrNullResult(Query::HYDRATE_ARRAY);

        return null === $row ? null : $this->backgroundCandidate($row);
    }

    public function markBackgrounded(string $lifecycleId, \DateTimeImmutable $acceptedAt): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE deferred_subagent_batch SET backgrounded_at = ?, updated_at = ?, projection_version = projection_version + 1 WHERE lifecycle_id = ? AND backgrounded_at IS NULL',
            [$acceptedAt->format('Y-m-d H:i:s'), $acceptedAt->format('Y-m-d H:i:s'), $lifecycleId],
        );
    }

    /**
     * @param list<string> $observedChildRunIds
     *
     * @return list<array<string, mixed>>
     */
    public function findOwnedChildStatuses(string $rootRunId, array $observedChildRunIds = [], bool $includeHistory = false): array
    {
        $selection = '';
        $parameters = [];
        $types = ['terminal_statuses' => ArrayParameterType::STRING];
        $from = 'deferred_subagent_batch batch JOIN deferred_subagent_child child ON child.batch_lifecycle_id = batch.lifecycle_id';
        if (!$includeHistory) {
            // CROSS JOIN fixes the candidate-first loop order. Otherwise SQLite
            // may walk every owner batch before applying the active identity set.
            $from = 'deferred_subagent_child child CROSS JOIN deferred_subagent_batch batch ON batch.lifecycle_id = child.batch_lifecycle_id';
            // Start from the indexed unfinished range, not historical owner batches.
            // Questions and final terminal updates use exact observed identities.
            $selection = <<<'SQL'
                AND child.id IN (
                    SELECT active.id FROM deferred_subagent_child active INDEXED BY idx_child_active
                    CROSS JOIN deferred_subagent_batch owner ON owner.lifecycle_id = active.batch_lifecycle_id
                    WHERE active.terminal_status IS NULL AND active.terminal_completed_at IS NULL
                        AND active.launch_status IN ('reserved', 'launched')
                        AND owner.parent_run_id = :root
                        AND NOT (owner.launch_status = 'failed' AND active.launch_status = 'reserved')
                SQL;
            if ([] !== $observedChildRunIds) {
                $selection .= ' UNION SELECT observed.id FROM deferred_subagent_child observed JOIN deferred_subagent_batch observed_owner ON observed_owner.lifecycle_id = observed.batch_lifecycle_id WHERE observed.child_run_id IN (:observed) AND observed_owner.parent_run_id = :root';
                $parameters['observed'] = $observedChildRunIds;
                $types['observed'] = ArrayParameterType::STRING;
            }
            $selection .= ')';
        }

        // Child launches are top-level only. Read their operational status in
        // one query, independently of the already-settled parent tool call.
        // Failed preparation may leave no runtime or only a previous attempt's
        // projection. A successful launch retains its actual lifecycle status.
        // Resume carries the run ID and observation cursor into a new batch.
        // A newer terminal sequence alone is not enough: require an observed
        // cancellation or prove this is the original launch by its child identity.
        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(<<<SQL
            SELECT batch.backgrounded_at, child.started_at, child.terminal_completed_at,
                child.child_run_id, child.artifact_id, child.agent_name, child.task,
                batch.parent_tool_call_id, child.batch_index,
                CASE WHEN child.launch_status = :launched_child_launch AND child.terminal_status IS NULL
                    AND state.status IN (:terminal_statuses) AND state.last_event_sequence > child.child_event_cursor
                    THEN state.status END AS original_launch_terminal_candidate,
                COALESCE(json_extract(child.child_lifecycle_projection, '$.model'), child.launch_model) AS model,
                COALESCE(json_extract(child.child_lifecycle_projection, '$.reasoning'), child.launch_reasoning) AS reasoning,
                COALESCE(json_extract(child.child_lifecycle_projection, '$.latest_input_tokens'), 0) AS latest_input_tokens,
                COALESCE(json_extract(child.child_lifecycle_projection, '$.context_window'), 0) AS context_window,
                CASE WHEN child.launch_status = :failed_child_launch
                    OR (batch.launch_status = :failed_batch_launch AND child.launch_status = :reserved_child_launch)
                    THEN :failed_status
                    ELSE COALESCE(child.terminal_status,
                        CASE WHEN state.status NOT IN (:terminal_statuses)
                            OR (json_extract(child.child_lifecycle_projection, '$.child_status') = :cancelling_status
                                AND state.last_event_sequence > child.child_event_cursor)
                            THEN state.status END,
                        json_extract(child.child_lifecycle_projection, '$.child_status'), 'queued') END AS status
            FROM $from
            LEFT JOIN run_operational_state state ON state.run_id = child.child_run_id
            WHERE batch.parent_run_id = :root
                $selection
            ORDER BY batch.id, child.batch_index
            SQL, [
            'root' => $rootRunId,
            'failed_child_launch' => DeferredSubagentChildLaunchStatusEnum::Failed->value,
            'failed_batch_launch' => DeferredSubagentBatchLaunchStatusEnum::Failed->value,
            'reserved_child_launch' => DeferredSubagentChildLaunchStatusEnum::Reserved->value,
            'launched_child_launch' => DeferredSubagentChildLaunchStatusEnum::Launched->value,
            'failed_status' => RunStatus::Failed->value,
            'cancelling_status' => RunStatus::Cancelling->value,
            'terminal_statuses' => array_values(array_map(static fn (RunStatus $status): string => $status->value, array_filter(RunStatus::cases(), static fn (RunStatus $status): bool => $status->isTerminal()))),
        ] + $parameters, $types);

        foreach ($rows as &$row) {
            $candidate = $row['original_launch_terminal_candidate'];
            if (null !== $candidate && $candidate !== $row['status']
                && $row['child_run_id'] === $this->identityFactory->childIdentity($rootRunId, (string) $row['parent_tool_call_id'], (int) $row['batch_index'])['childRunId']) {
                $row['status'] = $candidate;
            }
            unset($row['original_launch_terminal_candidate'], $row['parent_tool_call_id'], $row['batch_index']);
        }

        return $rows;
    }

    public function hasLaunchedPendingParentToolCall(string $parentRunId, int $parentTurnNo, string $parentToolCallId): bool
    {
        $batch = $this->findByParentRunAndToolCall($parentRunId, $parentToolCallId);

        return null !== $batch
            && $batch->parentTurnNo === $parentTurnNo
            && DeferredSubagentBatchLaunchStatusEnum::Launched === $batch->launchStatus
            && null === $batch->backgroundedAt
            && null === $batch->terminalCompletionEnqueuedAt;
    }

    /**
     * Atomically applies one child lifecycle projection and bumps aggregate progress revision when the child cursor advances.
     */
    public function applyBatchChildLifecycleProjection(
        string $batchLifecycleId,
        int $batchIndex,
        DeferredChildRunLifecycleProjectionDTO $projection,
        int $childEventCursor,
        int $expectedChildProjectionVersion,
        int $expectedBatchProjectionVersion,
        bool $bumpAggregateRevision,
    ): void {
        $em = $this->getEntityManager();
        $conn = $em->getConnection();
        $now = $this->clock->now()->format('Y-m-d H:i:s');
        $terminalAt = $projection->childStatus->isTerminal() ? $now : null;
        $terminalStatus = $projection->childStatus->isTerminal() ? $projection->childStatus->value : null;

        $conn->beginTransaction();
        try {
            $childAffected = $conn->executeStatement(
                'UPDATE deferred_subagent_child SET child_lifecycle_projection = :projection, child_event_cursor = :cursor,
                    launch_status = CASE launch_status WHEN :reserved THEN :launched ELSE launch_status END,
                    started_at = COALESCE(started_at, :now),
                    terminal_completed_at = COALESCE(terminal_completed_at, :terminal_at),
                    terminal_status = COALESCE(terminal_status, :terminal_status),
                    updated_at = :now, projection_version = projection_version + 1
                 WHERE batch_lifecycle_id = :batch AND batch_index = :idx AND projection_version = :child_version',
                [
                    'projection' => $this->serializer->serialize(
                        $projection,
                        'json',
                        [AbstractObjectNormalizer::SKIP_NULL_VALUES => true],
                    ),
                    'cursor' => $childEventCursor,
                    'reserved' => DeferredSubagentChildLaunchStatusEnum::Reserved->value,
                    'launched' => DeferredSubagentChildLaunchStatusEnum::Launched->value,
                    'terminal_at' => $terminalAt,
                    'terminal_status' => $terminalStatus,
                    'now' => $now,
                    'batch' => $batchLifecycleId,
                    'idx' => $batchIndex,
                    'child_version' => $expectedChildProjectionVersion,
                ],
            );

            if (0 === $childAffected) {
                $childRow = $this->childRepository->findEntityByBatchLifecycleAndIndex($batchLifecycleId, $batchIndex);
                if ($childRow instanceof DeferredSubagentChild) {
                    throw OptimisticLockException::lockFailed($childRow);
                }

                throw new \RuntimeException('Deferred subagent child projection version conflict.');
            }

            // A committed child event proves the launch when the tool worker could not record it.
            $conn->executeStatement(
                'UPDATE deferred_subagent_batch SET launch_status = :launched, started_at = COALESCE(started_at, :now)
                 WHERE lifecycle_id = :batch AND launch_status = :reserved',
                [
                    'launched' => DeferredSubagentBatchLaunchStatusEnum::Launched->value,
                    'now' => $now,
                    'batch' => $batchLifecycleId,
                    'reserved' => DeferredSubagentBatchLaunchStatusEnum::Reserved->value,
                ],
            );

            if ($bumpAggregateRevision) {
                $batchAffected = $conn->executeStatement(
                    'UPDATE deferred_subagent_batch SET aggregate_progress_revision = aggregate_progress_revision + 1,
                        updated_at = :now, projection_version = projection_version + 1
                     WHERE lifecycle_id = :batch AND projection_version = :batch_version',
                    [
                        'now' => $now,
                        'batch' => $batchLifecycleId,
                        'batch_version' => $expectedBatchProjectionVersion,
                    ],
                );
                if (0 === $batchAffected) {
                    $batchRow = $this->findOneBy(['lifecycleId' => $batchLifecycleId]);
                    if ($batchRow instanceof DeferredSubagentBatch) {
                        throw OptimisticLockException::lockFailed($batchRow);
                    }

                    throw new \RuntimeException('Deferred subagent batch projection version conflict.');
                }
            }

            $conn->commit();
        } catch (\Throwable $e) {
            if ($conn->isTransactionActive()) {
                $conn->rollBack();
            }

            throw $e;
        }

        $em->clear();
    }

    public function markDeliveredProgressRevision(
        string $batchLifecycleId,
        int $deliveredProgressRevision,
        int $expectedProjectionVersion,
    ): void {
        $row = $this->findFreshOneBy(['lifecycleId' => $batchLifecycleId]);
        if (!$row instanceof DeferredSubagentBatch) {
            throw new \RuntimeException(\sprintf('Deferred subagent batch missing for lifecycle "%s".', $batchLifecycleId));
        }

        if ($row->projectionVersion !== $expectedProjectionVersion) {
            throw OptimisticLockException::lockFailed($row);
        }

        $row->deliveredProgressRevision = max($row->deliveredProgressRevision, $deliveredProgressRevision);
        $this->getEntityManager()->flush();
    }

    public function freezeCompletionSource(
        string $lifecycleId,
        DeferredSubagentCompletionSourceDTO $source,
        int $expectedProjectionVersion,
    ): DeferredSubagentBatchProjectionDTO {
        $row = $this->findEntityByLifecycleId($lifecycleId)
            ?? throw new \RuntimeException('Cannot freeze completion for a missing deferred subagent batch.');
        if (null !== $row->completionSource) {
            return $this->toDto($row);
        }
        if ($row->projectionVersion !== $expectedProjectionVersion) {
            throw OptimisticLockException::lockFailed($row);
        }

        $row->completionSource = $this->serializer->serialize($source, 'json');
        $this->getEntityManager()->flush();

        return $this->toDto($row);
    }

    public function markTerminalCompletionEnqueued(
        string $batchLifecycleId,
        \DateTimeImmutable $enqueuedAt,
        int $expectedProjectionVersion,
    ): void {
        $row = $this->findFreshOneBy(['lifecycleId' => $batchLifecycleId]);
        if (!$row instanceof DeferredSubagentBatch) {
            throw new \RuntimeException(\sprintf('Deferred subagent batch missing for lifecycle "%s".', $batchLifecycleId));
        }

        if ($row->projectionVersion !== $expectedProjectionVersion) {
            throw OptimisticLockException::lockFailed($row);
        }

        $row->terminalCompletionEnqueuedAt = $row->terminalCompletionEnqueuedAt ?? $enqueuedAt;
        $this->getEntityManager()->flush();
    }

    public function findByLifecycleId(string $lifecycleId): ?DeferredSubagentBatchProjectionDTO
    {
        $row = $this->getEntityManager()->getConnection()->fetchAssociative(
            'SELECT * FROM deferred_subagent_batch WHERE lifecycle_id = ?', [$lifecycleId],
        );

        return false === $row ? null : $this->snapshot($row);
    }

    public function reserveBatch(
        string $lifecycleId,
        string $parentRunId,
        int $parentTurnNo,
        string $parentToolCallId,
        int $parentOrderIndex,
        \DateTimeImmutable $deadlineAt,
        DeferredSubagentBatchChildIntentDTO $childIntent,
        ?string $parentModel = null,
    ): DeferredSubagentBatchProjectionDTO {
        $existing = $this->findByParentRunAndToolCall($parentRunId, $parentToolCallId);
        if (null !== $existing) {
            $this->assertBatchMatchesIntent($existing, $lifecycleId, $childIntent);

            return $existing;
        }
        $now = $this->clock->now()->format('Y-m-d H:i:s');
        $conn = $this->getEntityManager()->getConnection();

        try {
            $conn->beginTransaction();
            $conn->insert('deferred_subagent_batch', [
                'lifecycle_id' => $lifecycleId,
                'parent_run_id' => $parentRunId,
                'parent_turn_no' => $parentTurnNo,
                'parent_tool_call_id' => $parentToolCallId,
                'parent_order_index' => $parentOrderIndex,
                'parent_model' => $parentModel,
                'launch_status' => DeferredSubagentBatchLaunchStatusEnum::Reserved->value,
                'aggregate_progress_revision' => 0,
                'delivered_progress_revision' => 0,
                'projection_version' => 1,
                'started_at' => null,
                'deadline_at' => $deadlineAt->format('Y-m-d H:i:s'),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $this->childRepository->insertReservedChild($lifecycleId, $childIntent);

            $conn->commit();
        } catch (UniqueConstraintViolationException) {
            if ($conn->isTransactionActive()) {
                $conn->rollBack();
            }
            $row = $this->findByParentRunAndToolCall($parentRunId, $parentToolCallId);
            if (null === $row) {
                throw new \RuntimeException('Deferred child reservation conflict has no matching batch.');
            }
            $this->assertBatchMatchesIntent($row, $lifecycleId, $childIntent);

            return $row;
        } catch (\Throwable $e) {
            if ($conn->isTransactionActive()) {
                $conn->rollBack();
            }

            throw $e;
        }

        return $this->findByParentRunAndToolCall($parentRunId, $parentToolCallId)
            ?? throw new \RuntimeException('Reserved child invocation could not be loaded.');
    }

    /**
     * Preparation failed before any runtime start: every child row becomes Failed and batch becomes Failed (forward-only).
     */
    public function applyLaunchFailurePreparation(string $parentRunId, string $parentToolCallId, string $lifecycleId): void
    {
        $now = $this->clock->now()->format('Y-m-d H:i:s');
        $conn = $this->getEntityManager()->getConnection();

        $conn->beginTransaction();
        try {
            $conn->executeStatement(
                'UPDATE deferred_subagent_batch SET launch_status = :failed, updated_at = :now, projection_version = projection_version + 1
                 WHERE parent_run_id = :parent AND parent_tool_call_id = :tool AND launch_status = :reserved',
                [
                    'failed' => DeferredSubagentBatchLaunchStatusEnum::Failed->value,
                    'now' => $now,
                    'parent' => $parentRunId,
                    'tool' => $parentToolCallId,
                    'reserved' => DeferredSubagentBatchLaunchStatusEnum::Reserved->value,
                ],
            );
            $conn->executeStatement(
                'UPDATE deferred_subagent_child SET launch_status = :failed, updated_at = :now, projection_version = projection_version + 1
                 WHERE batch_lifecycle_id = :lifecycle AND launch_status = :reserved',
                [
                    'failed' => DeferredSubagentChildLaunchStatusEnum::Failed->value,
                    'now' => $now,
                    'lifecycle' => $lifecycleId,
                    'reserved' => DeferredSubagentChildLaunchStatusEnum::Reserved->value,
                ],
            );
            $conn->commit();
        } catch (\Throwable $e) {
            if ($conn->isTransactionActive()) {
                $conn->rollBack();
            }

            throw $e;
        }

        $this->getEntityManager()->clear();
    }

    /**
     * The resume did not reach its child: this invocation failed, and the child row is what it was before.
     *
     * @param array<string, mixed>|null $childRow the row before the reservation; null when it created the row
     */
    public function undoResumeReservation(string $lifecycleId, ?array $childRow): void
    {
        $em = $this->getEntityManager();
        $em->getConnection()->transactional(function (Connection $conn) use ($lifecycleId, $childRow): void {
            if (null === $childRow) {
                $conn->delete('deferred_subagent_child', ['batch_lifecycle_id' => $lifecycleId]);
            } else {
                $conn->update('deferred_subagent_child', $childRow, ['id' => $childRow['id'], 'batch_lifecycle_id' => $lifecycleId]);
            }
            $conn->executeStatement(
                'UPDATE deferred_subagent_batch SET launch_status = ?, updated_at = ?, projection_version = projection_version + 1 WHERE lifecycle_id = ?',
                [DeferredSubagentBatchLaunchStatusEnum::Failed->value, $this->clock->now()->format('Y-m-d H:i:s'), $lifecycleId],
            );
        });
        $em->clear();
    }

    public function applyLaunchSuccessState(
        string $parentRunId,
        string $parentToolCallId,
        string $lifecycleId,
        \DateTimeImmutable $startedAt,
    ): void {
        $now = $this->clock->now()->format('Y-m-d H:i:s');
        $started = $startedAt->format('Y-m-d H:i:s');
        $conn = $this->getEntityManager()->getConnection();
        $incompleteBatchTransition = false;
        $conn->beginTransaction();
        try {
            $conn->executeStatement(
                'UPDATE deferred_subagent_child SET launch_status = :launched, started_at = COALESCE(started_at, :started), updated_at = :now, projection_version = projection_version + 1
                     WHERE batch_lifecycle_id = :lifecycle AND batch_index = :idx AND launch_status = :reserved',
                [
                    'launched' => DeferredSubagentChildLaunchStatusEnum::Launched->value,
                    'started' => $started,
                    'now' => $now,
                    'lifecycle' => $lifecycleId,
                    'idx' => 1,
                    'reserved' => DeferredSubagentChildLaunchStatusEnum::Reserved->value,
                ],
            );

            // Child evidence commits first; the invocation becomes Launched only after its child.
            // If the child was not forward-marked, commit
            // pending updates, leave the invocation Reserved, and signal after commit.
            $batchAffected = $conn->executeStatement(
                'UPDATE deferred_subagent_batch SET launch_status = :launched, started_at = COALESCE(started_at, :started), updated_at = :now, projection_version = projection_version + 1
                 WHERE parent_run_id = :parent AND parent_tool_call_id = :tool AND launch_status = :reserved
                   AND 1 = (
                     SELECT COUNT(*) FROM deferred_subagent_child
                     WHERE batch_lifecycle_id = :lifecycle AND launch_status = :child_launched
                   )',
                [
                    'launched' => DeferredSubagentBatchLaunchStatusEnum::Launched->value,
                    'started' => $started,
                    'now' => $now,
                    'parent' => $parentRunId,
                    'tool' => $parentToolCallId,
                    'reserved' => DeferredSubagentBatchLaunchStatusEnum::Reserved->value,
                    'lifecycle' => $lifecycleId,
                    'child_launched' => DeferredSubagentChildLaunchStatusEnum::Launched->value,
                ],
            );

            if (0 === $batchAffected) {
                $currentStatus = $conn->fetchOne(
                    'SELECT launch_status FROM deferred_subagent_batch WHERE parent_run_id = :parent AND parent_tool_call_id = :tool',
                    [
                        'parent' => $parentRunId,
                        'tool' => $parentToolCallId,
                    ],
                );
                if (DeferredSubagentBatchLaunchStatusEnum::Launched->value !== $currentStatus) {
                    $incompleteBatchTransition = true;
                }
            }

            $conn->commit();
        } catch (\Throwable $e) {
            if ($conn->isTransactionActive()) {
                $conn->rollBack();
            }

            throw $e;
        }

        $this->getEntityManager()->clear();

        if ($incompleteBatchTransition) {
            throw new \RuntimeException('Deferred subagent batch launch success persistence left batch Reserved because not all child launch rows are Launched.');
        }
    }

    /**
     * Headers only: startup recovery and parent cancellation do not need children.
     *
     * @return list<DeferredSubagentBatch>
     */
    public function findUnfinishedHeadersByParentRunId(string $parentRunId): array
    {
        $qb = $this->createQueryBuilder('b')
            ->andWhere('b.parentRunId = :parentRunId')
            ->andWhere('b.terminalCompletionEnqueuedAt IS NULL')
            ->andWhere('b.launchStatus IN (:statuses)')
            ->setParameter('parentRunId', $parentRunId)
            ->setParameter('statuses', [
                DeferredSubagentBatchLaunchStatusEnum::Reserved->value,
                DeferredSubagentBatchLaunchStatusEnum::Launched->value,
            ]);

        return $qb->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();
    }

    /** @return list<DeferredSubagentBatch> */
    public function findSettledHeadersWithUnfinishedChildren(string $parentRunId): array
    {
        // Explicit repair only, never the periodic background-row refresh.
        return $this->createQueryBuilder('b')
            ->innerJoin(DeferredSubagentChild::class, 'child', Join::WITH, 'child.batchLifecycleId = b.lifecycleId')
            ->andWhere('b.parentRunId = :parentRunId')
            ->andWhere('b.terminalCompletionEnqueuedAt IS NOT NULL')
            ->andWhere('child.terminalStatus IS NULL AND child.terminalCompletedAt IS NULL')
            ->andWhere('child.launchStatus = :launched')
            ->setParameter('parentRunId', $parentRunId)
            ->setParameter('launched', DeferredSubagentChildLaunchStatusEnum::Launched->value)
            ->distinct()
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();
    }

    /**
     * Persist first-wins interruption intent with optimistic lock guard.
     */
    public function persistInterruptionIntent(
        string $batchLifecycleId,
        DeferredSubagentInterruptionKindEnum $kind,
        \DateTimeImmutable $requestedAt,
        int $expectedProjectionVersion,
    ): void {
        $row = $this->findFreshOneBy(['lifecycleId' => $batchLifecycleId]);
        if (!$row instanceof DeferredSubagentBatch) {
            throw new \RuntimeException(\sprintf('Deferred subagent batch missing for lifecycle "%s".', $batchLifecycleId));
        }

        if ($row->projectionVersion !== $expectedProjectionVersion) {
            throw OptimisticLockException::lockFailed($row);
        }

        if (null !== $row->terminalCompletionEnqueuedAt) {
            return;
        }

        if (null !== $row->interruptionKind) {
            return;
        }

        $row->interruptionKind = $kind;
        $row->interruptionRequestedAt = $requestedAt;
        $this->getEntityManager()->flush();
    }

    /**
     * Durable first-wins marker that interruption terminal progress was emitted.
     */
    public function markInterruptionProgressEnqueued(
        string $batchLifecycleId,
        \DateTimeImmutable $enqueuedAt,
        int $expectedProjectionVersion,
    ): void {
        $row = $this->findFreshOneBy(['lifecycleId' => $batchLifecycleId]);
        if (!$row instanceof DeferredSubagentBatch) {
            throw new \RuntimeException(\sprintf('Deferred subagent batch missing for lifecycle "%s".', $batchLifecycleId));
        }

        if ($row->projectionVersion !== $expectedProjectionVersion) {
            throw OptimisticLockException::lockFailed($row);
        }

        if (null !== $row->interruptionProgressEnqueuedAt) {
            return;
        }

        $row->interruptionProgressEnqueuedAt = $enqueuedAt;
        $this->getEntityManager()->flush();
    }

    private function backgroundCandidateQuery(string $parentRunId): QueryBuilder
    {
        $activeChild = $this->getEntityManager()->createQueryBuilder()
            ->select('1')->from(DeferredSubagentChild::class, 'child')
            ->where('child.batchLifecycleId = batch.lifecycleId')
            ->andWhere('child.terminalCompletedAt IS NULL');

        // Scalar eligibility only: picker snapshots must not hydrate child graphs
        // or decode their lifecycle projections. Acceptance loads the graph later.
        return $this->createQueryBuilder('batch')
            ->select('batch.lifecycleId, batch.parentToolCallId, completion.toolName')
            ->innerJoin(DeferredToolCompletion::class, 'completion', Join::WITH,
                'completion.deferredId = batch.lifecycleId AND completion.runId = batch.parentRunId AND completion.toolCallId = batch.parentToolCallId AND completion.turnNo = batch.parentTurnNo')
            ->where('batch.parentRunId = :parentRunId')
            ->andWhere('batch.launchStatus = :launched')
            ->andWhere('batch.backgroundedAt IS NULL')
            ->andWhere('batch.interruptionKind IS NULL')
            ->andWhere('batch.terminalCompletionEnqueuedAt IS NULL')
            ->andWhere('completion.status = :pending')
            ->andWhere('completion.toolName IN (:tools)')
            ->andWhere('EXISTS ('.$activeChild->getDQL().')')
            ->setParameter('parentRunId', $parentRunId)
            ->setParameter('launched', DeferredSubagentBatchLaunchStatusEnum::Launched)
            ->setParameter('pending', 'pending')
            ->setParameter('tools', [ChildLaunchToolName::SUBAGENT, AgentResumeToolHandler::NAME])
            ->orderBy('batch.id', 'ASC');
    }

    /** @param array{lifecycleId: string, parentToolCallId: string, toolName: string} $row */
    private function backgroundCandidate(array $row): ChildBackgroundCandidateDTO
    {
        return new ChildBackgroundCandidateDTO($row['lifecycleId'], $row['parentToolCallId'], \sprintf('%s %s', $row['toolName'], $row['parentToolCallId']));
    }

    private function assertBatchMatchesIntent(
        DeferredSubagentBatchProjectionDTO $row,
        string $lifecycleId,
        DeferredSubagentBatchChildIntentDTO $childIntent,
    ): void {
        if ($row->lifecycleId !== $lifecycleId) {
            throw new ToolCallException('Deferred subagent batch for this tool call uses a different lifecycle id than the deterministic launch.', retryable: false);
        }

        $child = $row->child();
        if ($child->batchIndex !== $childIntent->batchIndex
            || $child->childRunId !== $childIntent->childRunId
            || $child->artifactId !== $childIntent->artifactId
            || $child->agentName !== $childIntent->agentName
            || $child->task !== $childIntent->task
            || $child->launchModel !== $childIntent->launchModel
            || $child->launchReasoning !== $childIntent->launchReasoning) {
            throw new ToolCallException('Deferred invocation reservation does not match its launch intent.', retryable: false);
        }
    }

    /**
     * Load one batch with committed mutable fields (status/markers/version).
     *
     * @param array<string, mixed> $criteria
     */
    private function findFreshOneBy(array $criteria): ?DeferredSubagentBatch
    {
        $qb = $this->createQueryBuilder('b');
        $i = 0;
        foreach ($criteria as $field => $value) {
            $param = 'p'.$i;
            $qb->andWhere(\sprintf('b.%s = :%s', $field, $param))
                ->setParameter($param, $value);
            ++$i;
        }

        $row = $qb->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        return $row instanceof DeferredSubagentBatch ? $row : null;
    }

    /** @param array<string, mixed> $row */
    private function snapshot(array $row): DeferredSubagentBatchProjectionDTO
    {
        return new DeferredSubagentBatchProjectionDTO(
            lifecycleId: $row['lifecycle_id'],
            parentRunId: $row['parent_run_id'],
            parentTurnNo: (int) $row['parent_turn_no'],
            parentToolCallId: $row['parent_tool_call_id'],
            parentOrderIndex: (int) $row['parent_order_index'],
            launchStatus: DeferredSubagentBatchLaunchStatusEnum::from($row['launch_status']),
            aggregateProgressRevision: (int) $row['aggregate_progress_revision'],
            deliveredProgressRevision: (int) $row['delivered_progress_revision'],
            terminalCompletionEnqueuedAt: null === $row['terminal_completion_enqueued_at'] ? null : new \DateTimeImmutable($row['terminal_completion_enqueued_at']),
            startedAt: null === $row['started_at'] ? null : new \DateTimeImmutable($row['started_at']),
            deadlineAt: null === $row['deadline_at'] ? null : new \DateTimeImmutable($row['deadline_at']),
            createdAt: new \DateTimeImmutable($row['created_at']),
            projectionVersion: (int) $row['projection_version'],
            children: $this->childRepository->findOrderedByBatchLifecycleId($row['lifecycle_id']),
            interruptionKind: null === $row['interruption_kind'] ? null : DeferredSubagentInterruptionKindEnum::from($row['interruption_kind']),
            interruptionRequestedAt: null === $row['interruption_requested_at'] ? null : new \DateTimeImmutable($row['interruption_requested_at']),
            interruptionProgressEnqueuedAt: null === $row['interruption_progress_enqueued_at'] ? null : new \DateTimeImmutable($row['interruption_progress_enqueued_at']),
            parentModel: $row['parent_model'],
            backgroundedAt: null === $row['backgrounded_at'] ? null : new \DateTimeImmutable($row['backgrounded_at']),
            completionSource: null === $row['completion_source'] ? null : $this->serializer->deserialize($row['completion_source'], DeferredSubagentCompletionSourceDTO::class, 'json'),
        );
    }

    private function toDto(DeferredSubagentBatch $row): DeferredSubagentBatchProjectionDTO
    {
        return $this->findByLifecycleId($row->lifecycleId)
            ?? throw new \RuntimeException('Deferred subagent batch disappeared before snapshot hydration.');
    }
}
