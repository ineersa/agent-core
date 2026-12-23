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
use Ineersa\CodingAgent\Agent\Artifact\AgentArtifactStatusEnum;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Launch\DeferredSubagentBatchChildIntentDTO;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Launch\DeferredSubagentBatchLaunchStatusEnum;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Projection\DeferredSubagentBatchProjectionDTO;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Deferred\DeferredChildRunLifecycleProjectionDTO;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Deferred\DeferredSubagentInterruptionKindEnum;
use Ineersa\CodingAgent\Agent\Tool\AgentResumeToolHandler;
use Ineersa\CodingAgent\Runtime\Contract\DTO\ChildBackgroundCandidateDTO;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Serializer\SerializerInterface;

use function Symfony\Component\String\u;

/**
 * @extends ServiceEntityRepository<DeferredSubagentBatch>
 */
final class DeferredSubagentBatchRepository extends ServiceEntityRepository
{
    public function __construct(
        ManagerRegistry $registry,
        private readonly DeferredSubagentChildRepository $childRepository,
        private readonly SerializerInterface $serializer,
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
        $types = [];
        $from = 'deferred_subagent_batch launch JOIN deferred_subagent_child child ON child.batch_lifecycle_id = launch.lifecycle_id';
        if (!$includeHistory) {
            // CROSS JOIN fixes the candidate-first loop order. Otherwise SQLite
            // may walk every owner batch before applying the active identity set.
            $from = 'deferred_subagent_child child CROSS JOIN deferred_subagent_batch launch ON launch.lifecycle_id = child.batch_lifecycle_id';
            // Start from the indexed unfinished range, not historical owner batches.
            // A resume leaves the ended child's row as it is until the child starts, so it is found by its own range.
            // Questions and final terminal updates use exact observed identities.
            $selection = <<<'SQL'
                AND child.id IN (
                    SELECT active.id FROM deferred_subagent_child active INDEXED BY idx_child_active
                    CROSS JOIN deferred_subagent_batch owner ON owner.lifecycle_id = active.batch_lifecycle_id
                    WHERE active.terminal_status IS NULL AND active.terminal_completed_at IS NULL
                        AND owner.parent_run_id = :root AND owner.launch_status <> 'failed'
                    UNION
                    SELECT waiting.id FROM deferred_subagent_batch resume INDEXED BY idx_batch_unfinished
                    CROSS JOIN deferred_subagent_child waiting ON waiting.child_run_id = resume.resumed_child_run_id
                    WHERE resume.parent_run_id = :root AND resume.terminal_completion_enqueued_at IS NULL
                        AND resume.launch_status <> 'failed' AND resume.interruption_kind IS NULL
                        AND waiting.child_event_cursor <= resume.resume_after_sequence
                SQL;
            if ([] !== $observedChildRunIds) {
                $selection .= ' UNION SELECT observed.id FROM deferred_subagent_child observed JOIN deferred_subagent_batch observed_owner ON observed_owner.lifecycle_id = observed.batch_lifecycle_id WHERE observed.child_run_id IN (:observed) AND observed_owner.parent_run_id = :root';
                $parameters['observed'] = $observedChildRunIds;
                $types['observed'] = ArrayParameterType::STRING;
            }
            $selection .= ')';
        }

        // The child's row says its status, as read from the child's event log. A resume counts
        // from its own start: whatever ended before it is history. One interrupted before that start has only its interruption.
        $latest = DeferredSubagentChildRepository::LATEST_INVOCATION;

        return $this->getEntityManager()->getConnection()->fetchAllAssociative(<<<SQL
            SELECT batch.backgrounded_at, batch.started_at,
                CASE WHEN child.child_event_cursor <= batch.resume_after_sequence THEN IIF(batch.interruption_kind IS NULL, NULL, batch.updated_at) ELSE child.terminal_completed_at END AS terminal_completed_at,
                child.child_run_id, child.artifact_id, child.agent_id, child.agent_name, CASE WHEN batch.resumed_child_run_id IS NULL THEN child.task ELSE batch.resume_task END AS task,
                COALESCE(json_extract(child.child_lifecycle_projection, '$.model'), child.launch_model) AS model,
                COALESCE(json_extract(child.child_lifecycle_projection, '$.reasoning'), child.launch_reasoning) AS reasoning,
                COALESCE(json_extract(child.child_lifecycle_projection, '$.latest_input_tokens'), 0) AS latest_input_tokens,
                COALESCE(json_extract(child.child_lifecycle_projection, '$.context_window'), 0) AS context_window,
                CASE WHEN batch.launch_status = :failed_launch THEN :failed_status
                    WHEN child.child_event_cursor <= batch.resume_after_sequence THEN
                        CASE batch.interruption_kind WHEN :timeout THEN :failed_status WHEN :parent_cancelled THEN :cancelled_status ELSE :running_status END
                    ELSE COALESCE(json_extract(child.child_lifecycle_projection, '$.child_status'), 'queued') END AS status
            FROM $from
            JOIN deferred_subagent_batch batch ON batch.lifecycle_id = $latest
            WHERE launch.parent_run_id = :root
                $selection
            ORDER BY batch.id
            SQL, [
            'root' => $rootRunId,
            'failed_launch' => DeferredSubagentBatchLaunchStatusEnum::Failed->value,
            'failed_status' => RunStatus::Failed->value,
            'running_status' => RunStatus::Running->value,
            'cancelled_status' => RunStatus::Cancelled->value,
            'timeout' => DeferredSubagentInterruptionKindEnum::Timeout->value,
            'parent_cancelled' => DeferredSubagentInterruptionKindEnum::ParentCancelled->value,
        ] + $parameters, $types);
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
     * Atomically applies the lifecycle projection of the invocation's child up to its last committed event. Only the
     * child's latest invocation may: a resume that is reserved meanwhile starts from the row as it is then.
     */
    public function applyBatchChildLifecycleProjection(
        string $batchLifecycleId,
        DeferredChildRunLifecycleProjectionDTO $projection,
        int $expectedChildProjectionVersion,
        int $expectedBatchProjectionVersion,
    ): void {
        $em = $this->getEntityManager();
        $now = $this->clock->now()->format('Y-m-d H:i:s');
        $terminal = $projection->childStatus->isTerminal();
        $em->getConnection()->transactional(function (Connection $conn) use ($batchLifecycleId, $projection, $expectedChildProjectionVersion, $expectedBatchProjectionVersion, $now, $terminal): void {
            $childAffected = $conn->executeStatement(
                'UPDATE deferred_subagent_child AS child SET child_lifecycle_projection = :projection, child_event_cursor = :cursor,
                    terminal_completed_at = :terminal_at, terminal_status = :terminal_status,
                    updated_at = :now, projection_version = projection_version + 1
                 WHERE projection_version = :child_version
                    AND (batch_lifecycle_id = :batch OR child_run_id = (SELECT resumed_child_run_id FROM deferred_subagent_batch WHERE lifecycle_id = :batch))
                    AND :batch = '.DeferredSubagentChildRepository::LATEST_INVOCATION,
                [
                    'projection' => $this->serializer->serialize($projection, 'json', [AbstractObjectNormalizer::SKIP_NULL_VALUES => true]),
                    'cursor' => $projection->lastCommittedSeq,
                    'terminal_at' => $terminal ? $now : null,
                    'terminal_status' => $terminal ? $projection->childStatus->value : null,
                    'now' => $now,
                    'batch' => $batchLifecycleId,
                    'child_version' => $expectedChildProjectionVersion,
                ],
            );
            // A committed child event proves the launch when the tool worker could not record it.
            $batchAffected = $conn->executeStatement(
                'UPDATE deferred_subagent_batch SET launch_status = CASE launch_status WHEN :reserved THEN :launched ELSE launch_status END,
                    started_at = COALESCE(started_at, :now), updated_at = :now, projection_version = projection_version + 1
                 WHERE lifecycle_id = :batch AND projection_version = :batch_version',
                [
                    'reserved' => DeferredSubagentBatchLaunchStatusEnum::Reserved->value,
                    'launched' => DeferredSubagentBatchLaunchStatusEnum::Launched->value,
                    'now' => $now,
                    'batch' => $batchLifecycleId,
                    'batch_version' => $expectedBatchProjectionVersion,
                ],
            );
            if (0 === $childAffected || 0 === $batchAffected) {
                throw OptimisticLockException::lockFailed(DeferredSubagentChild::class);
            }
        });

        $em->clear();
    }

    public function markTerminalCompletionEnqueued(
        string $batchLifecycleId,
        \DateTimeImmutable $enqueuedAt,
        int $expectedProjectionVersion,
        AgentArtifactStatusEnum $outcome,
        ?string $summary = null,
        ?string $failureReason = null,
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
        $row->terminalCompletionEnqueuedAt = $enqueuedAt;
        $row->outcome = $outcome;
        $row->outcomeSummary = u($summary)->collapseWhitespace()->truncate(500, '…')->toString();
        $row->outcomeFailureReason = u($failureReason)->collapseWhitespace()->truncate(500, '…')->toString();
        $this->getEntityManager()->flush();
    }

    public function findByLifecycleId(string $lifecycleId): ?DeferredSubagentBatchProjectionDTO
    {
        $row = $this->getEntityManager()->getConnection()->fetchAssociative(
            'SELECT * FROM deferred_subagent_batch WHERE lifecycle_id = ?', [$lifecycleId],
        );

        return false === $row ? null : $this->snapshot($row);
    }

    /** The invocation the child works for: its latest resume that reached it, else its launch. */
    public function findLatestOfChild(string $childRunId): ?DeferredSubagentBatchProjectionDTO
    {
        $lifecycleId = $this->childRepository->findLatestLifecycleId($childRunId);

        return null === $lifecycleId ? null : $this->findByLifecycleId($lifecycleId);
    }

    /**
     * Invocations of one child whose result was sent, oldest first. Each has one handoff.
     *
     * @return list<array{lifecycle_id: string, outcome: string, outcome_summary: string, terminal_completion_enqueued_at: string}>
     */
    public function findSettledOfChild(string $childRunId): array
    {
        return $this->getEntityManager()->getConnection()->fetchAllAssociative(
            'SELECT lifecycle_id, outcome, outcome_summary, terminal_completion_enqueued_at FROM deferred_subagent_batch
             WHERE outcome IS NOT NULL
                AND (resumed_child_run_id = :child OR lifecycle_id = (SELECT batch_lifecycle_id FROM deferred_subagent_child WHERE child_run_id = :child))
             ORDER BY id',
            ['child' => $childRunId],
        );
    }

    /** An intent with a resume position continues an existing child, whose row stays as it is. */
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
            $this->assertParentWaitsForCall($conn, $parentRunId, $parentTurnNo, $parentToolCallId);
            // The call before this one can have written the row since its caller read the child's log. From here on it
            // no longer writes it.
            $resumeAfter = null === $childIntent->resumeAfterSequence ? null : max($childIntent->resumeAfterSequence,
                (int) $conn->fetchOne('SELECT child_event_cursor FROM deferred_subagent_child WHERE child_run_id = ?', [$childIntent->childRunId]));
            $conn->insert('deferred_subagent_batch', [
                'lifecycle_id' => $lifecycleId,
                'parent_run_id' => $parentRunId,
                'parent_turn_no' => $parentTurnNo,
                'parent_tool_call_id' => $parentToolCallId,
                'parent_order_index' => $parentOrderIndex,
                'parent_model' => $parentModel,
                'launch_status' => DeferredSubagentBatchLaunchStatusEnum::Reserved->value,
                'projection_version' => 1,
                'started_at' => null,
                'resumed_child_run_id' => null === $childIntent->resumeAfterSequence ? null : $childIntent->childRunId,
                'resume_task' => null === $childIntent->resumeAfterSequence ? '' : $childIntent->task,
                'resume_after_sequence' => $resumeAfter,
                'deadline_at' => $deadlineAt->format('Y-m-d H:i:s'),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            if (null === $childIntent->resumeAfterSequence) {
                $this->childRepository->insertReservedChild($lifecycleId, $parentRunId, $childIntent);
            }
            // Read before the commit: a failure here must not leave a reservation the caller does not know about.
            $reserved = $this->findByParentRunAndToolCall($parentRunId, $parentToolCallId)
                ?? throw new \RuntimeException('Reserved child invocation could not be loaded.');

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

        return $reserved;
    }

    /** The launch or resume failed. Forward-only: a launch already recorded stays. */
    public function applyLaunchFailure(string $lifecycleId): void
    {
        $em = $this->getEntityManager();
        $em->getConnection()->executeStatement(
            'UPDATE deferred_subagent_batch SET launch_status = ?, updated_at = ?, projection_version = projection_version + 1 WHERE lifecycle_id = ? AND launch_status = ?',
            [DeferredSubagentBatchLaunchStatusEnum::Failed->value, $this->clock->now()->format('Y-m-d H:i:s'), $lifecycleId, DeferredSubagentBatchLaunchStatusEnum::Reserved->value],
        );
        $em->clear();
    }

    public function applyLaunchSuccessState(string $lifecycleId, \DateTimeImmutable $startedAt): void
    {
        $em = $this->getEntityManager();
        $conn = $em->getConnection();
        $affected = $conn->executeStatement(
            'UPDATE deferred_subagent_batch SET launch_status = :launched, started_at = COALESCE(started_at, :started), updated_at = :now, projection_version = projection_version + 1
             WHERE lifecycle_id = :lifecycle AND launch_status = :reserved',
            [
                'launched' => DeferredSubagentBatchLaunchStatusEnum::Launched->value,
                'started' => $startedAt->format('Y-m-d H:i:s'),
                'now' => $this->clock->now()->format('Y-m-d H:i:s'),
                'lifecycle' => $lifecycleId,
                'reserved' => DeferredSubagentBatchLaunchStatusEnum::Reserved->value,
            ],
        );
        if (0 === $affected) {
            $status = $conn->fetchOne('SELECT launch_status FROM deferred_subagent_batch WHERE lifecycle_id = ?', [$lifecycleId]);
            if (DeferredSubagentBatchLaunchStatusEnum::Launched->value !== $status) {
                throw new \RuntimeException(\sprintf('Cannot record the launch of a deferred subagent invocation in status "%s".', false === $status ? 'missing' : $status));
            }
        }
        $em->clear();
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
        // Start-up and explicit repair only, never the periodic background-row refresh.
        $lifecycleIds = $this->getEntityManager()->getConnection()->fetchFirstColumn(
            'SELECT batch.lifecycle_id FROM deferred_subagent_child child
             JOIN deferred_subagent_batch batch ON batch.lifecycle_id = '.DeferredSubagentChildRepository::LATEST_INVOCATION.'
             WHERE batch.parent_run_id = ? AND batch.launch_status = ? AND batch.terminal_completion_enqueued_at IS NOT NULL
                AND child.terminal_status IS NULL AND child.terminal_completed_at IS NULL',
            [$parentRunId, DeferredSubagentBatchLaunchStatusEnum::Launched->value],
        );

        return $this->createQueryBuilder('b')
            ->andWhere('b.lifecycleId IN (:lifecycleIds)')
            ->setParameter('lifecycleIds', $lifecycleIds)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();
    }

    /**
     * Every foreground invocation without a sent result, whether or not the parent's commit knew it and also when its
     * child has already ended. Runs in the transaction that makes the parent's cancel durable; {@see reserveBatch()}
     * adds none after it.
     */
    public function claimParentCancellation(string $parentRunId): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE deferred_subagent_batch SET interruption_kind = ?, updated_at = ?, projection_version = projection_version + 1
             WHERE parent_run_id = ? AND interruption_kind IS NULL AND terminal_completion_enqueued_at IS NULL
                AND backgrounded_at IS NULL AND launch_status <> ?',
            [DeferredSubagentInterruptionKindEnum::ParentCancelled->value, $this->clock->now()->format('Y-m-d H:i:s'), $parentRunId, DeferredSubagentBatchLaunchStatusEnum::Failed->value],
        );
    }

    /** First claim wins. A settled invocation cannot be interrupted any more. */
    public function claimInterruption(string $batchLifecycleId, DeferredSubagentInterruptionKindEnum $kind): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE deferred_subagent_batch SET interruption_kind = ?, updated_at = ?, projection_version = projection_version + 1
             WHERE lifecycle_id = ? AND interruption_kind IS NULL AND terminal_completion_enqueued_at IS NULL',
            [$kind->value, $this->clock->now()->format('Y-m-d H:i:s'), $batchLifecycleId],
        );
    }

    private function backgroundCandidateQuery(string $parentRunId): QueryBuilder
    {
        $activeChild = $this->getEntityManager()->createQueryBuilder()
            ->select('1')->from(DeferredSubagentChild::class, 'child')
            ->where('child.batchLifecycleId = batch.lifecycleId OR child.childRunId = batch.resumedChildRunId')
            ->andWhere('child.terminalCompletedAt IS NULL OR child.childEventCursor <= batch.resumeAfterSequence');

        // Scalar eligibility only: picker snapshots must not hydrate child graphs
        // or decode their lifecycle projections. Acceptance loads the graph later.
        return $this->createQueryBuilder('batch')
            ->select('batch.lifecycleId, batch.parentToolCallId, completion.toolName')
            ->innerJoin(DeferredToolCompletion::class, 'completion', Join::WITH,
                'completion.deferredId = batch.lifecycleId AND completion.runId = batch.parentRunId AND completion.toolCallId = batch.parentToolCallId AND completion.turnNo = batch.parentTurnNo')
            ->where('batch.parentRunId = :parentRunId')
            // A registered call counts as launched, also when that could not be recorded.
            ->andWhere('batch.launchStatus <> :failed')
            ->andWhere('batch.backgroundedAt IS NULL')
            ->andWhere('batch.interruptionKind IS NULL')
            ->andWhere('batch.terminalCompletionEnqueuedAt IS NULL')
            ->andWhere('completion.status = :pending')
            ->andWhere('completion.toolName IN (:tools)')
            ->andWhere('EXISTS ('.$activeChild->getDQL().')')
            ->setParameter('parentRunId', $parentRunId)
            ->setParameter('failed', DeferredSubagentBatchLaunchStatusEnum::Failed)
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
        if ($child->childRunId !== $childIntent->childRunId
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
            terminalCompletionEnqueuedAt: null === $row['terminal_completion_enqueued_at'] ? null : new \DateTimeImmutable($row['terminal_completion_enqueued_at']),
            startedAt: null === $row['started_at'] ? null : new \DateTimeImmutable($row['started_at']),
            deadlineAt: null === $row['deadline_at'] ? null : new \DateTimeImmutable($row['deadline_at']),
            createdAt: new \DateTimeImmutable($row['created_at']),
            projectionVersion: (int) $row['projection_version'],
            child: $this->childRepository->findOfInvocation($row),
            interruptionKind: null === $row['interruption_kind'] ? null : DeferredSubagentInterruptionKindEnum::from($row['interruption_kind']),
            parentModel: $row['parent_model'],
            backgroundedAt: null === $row['backgrounded_at'] ? null : new \DateTimeImmutable($row['backgrounded_at']),
        );
    }

    /**
     * The tool checked for a cancel before it prepared this call. The parent can have been cancelled since, or even
     * have gone on to another turn. Write transactions are serialized, so the answer holds until this one commits.
     */
    private function assertParentWaitsForCall(Connection $conn, string $parentRunId, int $parentTurnNo, string $parentToolCallId): void
    {
        $gone = $conn->fetchOne(
            'SELECT 1 FROM run_operational_state parent WHERE parent.run_id = :run AND (parent.status IN (:cancelled) OR NOT EXISTS (
                SELECT 1 FROM tool_batch_call c JOIN tool_batch b ON b.run_id = c.run_id AND b.turn_no = c.turn_no AND b.step_id = c.step_id
                WHERE c.run_id = :run AND c.turn_no = :turn AND c.tool_call_id = :call AND b.finalized = 0))',
            ['run' => $parentRunId, 'turn' => $parentTurnNo, 'call' => $parentToolCallId, 'cancelled' => [RunStatus::Cancelling->value, RunStatus::Cancelled->value]],
            ['cancelled' => ArrayParameterType::STRING],
        );
        if (false !== $gone) {
            throw new ToolCallException('The parent run no longer waits for this call.', retryable: false);
        }
    }
}
