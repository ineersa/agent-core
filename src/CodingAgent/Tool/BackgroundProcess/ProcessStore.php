<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tool\BackgroundProcess;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\ORM\EntityManagerInterface;
use Ineersa\AgentCore\Contract\Tool\DeferredToolCompletionStatusEnum;
use Ineersa\CodingAgent\Application\BackgroundCompletion\BackgroundCompletionDispositionEnum;
use Ineersa\CodingAgent\Application\BackgroundProcess\BashProcessActionEnum;
use Ineersa\CodingAgent\Application\BackgroundProcess\DTO\BashProcessSnapshotDTO;
use Ineersa\CodingAgent\Application\BackgroundProcess\DTO\RequestBashBackgroundDTO;
use Ineersa\CodingAgent\Entity\BackgroundProcessStatusEnum;
use Ineersa\CodingAgent\Runtime\Stream\NativeExecutionObservationPublisher;
use Ineersa\CodingAgent\Tool\BackgroundProcess\DTO\BashProcessRecordDTO;
use Ineersa\CodingAgent\Tool\BackgroundProcess\DTO\ForegroundBashProcessDTO;
use Ineersa\CodingAgent\Tool\BackgroundProcess\DTO\NativeProcessExitDTO;
use Symfony\Component\Clock\Clock;

/**
 * Durable process snapshots and owner decisions use the existing DBAL connection.
 * Runtime reads do not retain managed process entities.
 * Schema is managed by Doctrine migrations.
 */
final class ProcessStore
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ?NativeExecutionObservationPublisher $observations = null,
    ) {
    }

    /**
     * Insert a new process record and return its auto-incremented ID.
     *
     * Scalar inserts do not register managed entities across yielding executions.
     * Metadata timestamps use the same format as the existing DBAL updates.
     *
     * @param array<string, mixed> $fields
     */
    public function insertRecord(array $fields): int
    {
        $now = Clock::get()->now()->format('Y-m-d H:i:s');
        $startedAt = $fields['started_at'] ?? null;
        $connection = $this->entityManager->getConnection();
        $connection->insert('background_process', [
            'pid' => $fields['pid'] ?? null,
            'code_mode_id' => $fields['code_mode_id'] ?? null,
            'code_mode_launch' => $fields['code_mode_launch'] ?? null,
            'pgid' => $fields['pgid'] ?? null,
            'session_id' => $fields['session_id'] ?? '',
            'command' => $fields['command'] ?? '',
            'tool_call_id' => $fields['tool_call_id'] ?? null,
            'deadline_nanoseconds' => $fields['deadline_nanoseconds'] ?? null,
            'background_requested' => (int) ($fields['background_requested'] ?? false),
            'log_path' => $fields['log_path'] ?? '',
            'status_path' => $fields['status_path'] ?? '',
            'started_at' => $startedAt instanceof \DateTimeImmutable ? $startedAt->format('Y-m-d H:i:s.u') : $startedAt,
            'finished_at' => null,
            'exit_code' => null,
            'status' => BackgroundProcessStatusEnum::Running->value,
            'stopped_by_user' => 0,
            'backgrounded_at' => null,
            'completion_notified_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return (int) $connection->lastInsertId();
    }

    /** Called under the invocation sidecar lock with native startup evidence. */
    public function observeCodeModeBackgroundJob(string $runId, string $id, bool $exited): void
    {
        $connection = $this->entityManager->getConnection();
        // started_at claims the start observation only once admission has committed.
        // finished_at is the existing launch fence, not a native exit observation.
        if (0 !== $connection->executeStatement(<<<'SQL'
            UPDATE background_process SET started_at = CURRENT_TIMESTAMP
            WHERE session_id = :run AND code_mode_id = :id AND started_at IS NULL AND finished_at IS NULL
              AND status = :running
              AND EXISTS (SELECT 1 FROM tool_deferred_completion
                WHERE run_id = :run AND deferred_id = :id AND tool_name = 'code_mode' AND backgrounded_at IS NOT NULL)
            SQL, ['run' => $runId, 'id' => $id, 'running' => BackgroundProcessStatusEnum::Running->value])) {
            $this->observations?->publish($runId, 'code-mode:'.$id, true);
        }
        if ($exited) {
            // Foreground scripts never claim started_at, but still need terminal
            // classification. Only a claimed background start owes an end event.
            $ended = $connection->fetchAssociative(<<<'SQL'
                UPDATE background_process SET status = :finished, updated_at = :now
                WHERE session_id = :run AND code_mode_id = :id AND status = :running
                RETURNING started_at
                SQL, ['run' => $runId, 'id' => $id, 'running' => BackgroundProcessStatusEnum::Running->value, 'finished' => BackgroundProcessStatusEnum::Finished->value, 'now' => Clock::get()->now()->format('Y-m-d H:i:s')]);
            if (false !== $ended && null !== $ended['started_at']) {
                $this->observations?->publish($runId, 'code-mode:'.$id, false);
            }
        }
    }

    public function applyFinishedByRecord(int $recordId, string $runId, ?int $exitCode, BackgroundProcessStatusEnum $status, bool $stoppedByUser, \DateTimeImmutable $finishedAt): void
    {
        $connection = $this->entityManager->getConnection();
        $ended = $connection->transactional(static function () use ($connection, $recordId, $runId, $exitCode, $status, $stoppedByUser, $finishedAt): bool {
            $accepted = false !== $connection->fetchOne('SELECT id FROM background_process WHERE id = ? AND session_id = ? AND backgrounded_at IS NOT NULL AND finished_at IS NULL', [$recordId, $runId]);
            $connection->executeStatement(
                'UPDATE background_process SET finished_at = COALESCE(finished_at, ?), exit_code = COALESCE(exit_code, ?), status = ?, stopped_by_user = CASE WHEN ? = 1 THEN 1 ELSE stopped_by_user END, updated_at = ? WHERE id = ? AND session_id = ?',
                [
                    $finishedAt->format('Y-m-d H:i:s'),
                    $exitCode,
                    $status->value,
                    $stoppedByUser ? 1 : 0,
                    Clock::get()->now()->format('Y-m-d H:i:s'),
                    $recordId,
                    $runId,
                ],
            );

            return $accepted;
        });
        if ($ended) {
            $this->observations?->publish($runId, 'bash:'.$recordId, false);
        }
    }

    public function recordIdForStatusPath(string $statusPath, string $runId): ?int
    {
        $canonical = ProcessLifecycle::canonicalSidecarPath($statusPath) ?? $statusPath;
        $name = basename($statusPath);
        $rows = $this->entityManager->getConnection()->fetchAllAssociative(
            'SELECT id, status_path FROM background_process WHERE session_id = ? AND substr(status_path, ?) = ?',
            [$runId, -\strlen($name), $name],
        );
        $id = null;
        foreach ($rows as $row) {
            $path = (string) $row['status_path'];
            if ((ProcessLifecycle::canonicalSidecarPath($path) ?? $path) !== $canonical) {
                continue;
            }
            if (null !== $id) {
                throw new \RuntimeException('Bash native identity has multiple persisted records; refusing ambiguous ownership.');
            }
            $id = (int) $row['id'];
        }

        return $id;
    }

    /** @return list<ForegroundBashProcessDTO> */
    public function fetchForegroundTools(string $sessionId): array
    {
        // Direct shell also persists tool_call_id. Only model Bash has an active
        // tool_batch_call row, so join that table for Ctrl+B eligibility.
        $rows = $this->entityManager->getConnection()->fetchAllAssociative(
            'SELECT p.id, p.pid, p.tool_call_id
             FROM background_process p
             INNER JOIN tool_batch_call c
                ON c.run_id = p.session_id
               AND c.tool_call_id = p.tool_call_id
             WHERE p.session_id = ?
               AND p.finished_at IS NULL
               AND p.tool_call_id IS NOT NULL
               AND p.backgrounded_at IS NULL
               AND p.background_requested = 0
             ORDER BY p.id DESC',
            [$sessionId],
        );

        return array_map(static fn (array $row): ForegroundBashProcessDTO => new ForegroundBashProcessDTO(
            (int) $row['id'], null === $row['pid'] ? null : (int) $row['pid'], (string) $row['tool_call_id'],
        ), $rows);
    }

    /** Owner-local, monotone metadata decision. No process waits or ORM hydration. */
    public function requestBackground(RequestBashBackgroundDTO $request, ProcessLifecycle $lifecycle): bool
    {
        if ('' === $request->runId || '' === $request->toolCallId || $request->recordId <= 0) {
            return false;
        }

        return $this->entityManager->getConnection()->transactional(function () use ($request, $lifecycle): bool {
            $connection = $this->entityManager->getConnection();
            $row = $connection->fetchAssociative('SELECT * FROM background_process WHERE id = ? AND session_id = ? AND tool_call_id = ?', [$request->recordId, $request->runId, $request->toolCallId]);
            if (false === $row) {
                return false;
            }
            // Redelivery recognizes committed intent even if the foreground
            // worker has since accepted the request or observed completion.
            if ((bool) $row['background_requested']) {
                return true;
            }
            if (null !== $row['finished_at'] || null !== $row['backgrounded_at']) {
                return false;
            }
            $pid = $this->resolveObservedPid($row, $lifecycle);
            $observation = $lifecycle->observeExit((string) $row['status_path'], $pid);
            $exit = $observation->exit;
            $exitCode = $exit?->exitCode;
            // Missing PID evidence means not-yet-known, never finished/dead.
            // A stop marker here also settles: the request was already stopped.
            if ($observation->exited || null !== $exitCode) {
                $status = BackgroundProcessStatusEnum::Stopped->value === $row['status']
                    ? BackgroundProcessStatusEnum::Stopped
                    : (null !== $exit && 0 === $exit->logWriterExitCode ? BackgroundProcessStatusEnum::Finished : BackgroundProcessStatusEnum::FinishedUnclean);
                $now = Clock::get()->now()->format('Y-m-d H:i:s');
                $connection->executeStatement('UPDATE background_process SET finished_at = ?, exit_code = ?, status = ?, updated_at = ? WHERE id = ?', [$now, $exitCode, $status->value, $now, $request->recordId]);

                return false;
            }
            if (null !== $pid && null === $row['pid']) {
                // Persist the learned wrapper PID without inventing start time/PGID.
                $connection->executeStatement(
                    'UPDATE background_process SET pid = ?, updated_at = ? WHERE id = ? AND pid IS NULL',
                    [$pid, Clock::get()->now()->format('Y-m-d H:i:s'), $request->recordId],
                );
            }
            $connection->executeStatement('UPDATE background_process SET background_requested = 1, updated_at = ? WHERE id = ?', [Clock::get()->now()->format('Y-m-d H:i:s'), $request->recordId]);

            return true;
        });
    }

    public function sessionForRecord(int $id): ?string
    {
        $session = $this->entityManager->getConnection()->fetchOne('SELECT session_id FROM background_process WHERE id = ?', [$id]);

        return false === $session ? null : (string) $session;
    }

    /** Local acceptance runs only in the serialized in-process owner. */
    public function acceptLocal(int $recordId, ?string $runId): bool
    {
        $accepted = $this->entityManager->getConnection()->transactional(function () use ($recordId, $runId): ?string {
            $connection = $this->entityManager->getConnection();
            $row = $connection->fetchAssociative('SELECT session_id, backgrounded_at, finished_at FROM background_process WHERE id = ?', [$recordId]);
            if (false === $row || (null !== $runId && $row['session_id'] !== $runId)) {
                return null;
            }
            // Local callers can expose a process after observing its completion.
            // Preserve that contract without retaining an ORM identity-map alias.
            $now = Clock::get()->now()->format('Y-m-d H:i:s');
            $connection->executeStatement('UPDATE background_process SET backgrounded_at = COALESCE(backgrounded_at, ?), updated_at = ? WHERE id = ?', [$now, $now, $recordId]);

            return null === $row['backgrounded_at'] && null === $row['finished_at'] ? (string) $row['session_id'] : '';
        });
        if (null !== $accepted && '' !== $accepted) {
            $this->observations?->publish($accepted, 'bash:'.$recordId, true);
        }

        return null !== $accepted;
    }

    /** @param list<string> $runIds
     * @return list<BashProcessRecordDTO>
     */
    public function unfinishedSnapshots(array $runIds): array
    {
        if ([] === $runIds) {
            return [];
        }

        return array_map($this->hydrateSnapshot(...), $this->entityManager->getConnection()->fetchAllAssociative('SELECT * FROM background_process WHERE session_id IN (?) AND code_mode_id IS NULL AND finished_at IS NULL ORDER BY id', [$runIds], [ArrayParameterType::STRING]));
    }

    public function snapshot(int $recordId): ?BashProcessRecordDTO
    {
        $row = $this->entityManager->getConnection()->fetchAssociative('SELECT * FROM background_process WHERE id = ?', [$recordId]);

        return false === $row ? null : $this->hydrateSnapshot($row);
    }

    /** @return list<BashProcessRecordDTO> */
    public function backgroundSnapshots(string $runId): array
    {
        return array_map($this->hydrateSnapshot(...), $this->entityManager->getConnection()->fetchAllAssociative('SELECT * FROM background_process WHERE session_id = ? AND backgrounded_at IS NOT NULL ORDER BY id DESC', [$runId]));
    }

    /** @return list<BashProcessRecordDTO> */
    public function sessionSnapshots(string $runId): array
    {
        return array_map($this->hydrateSnapshot(...), $this->entityManager->getConnection()->fetchAllAssociative('SELECT * FROM background_process WHERE session_id = ? AND code_mode_id IS NULL ORDER BY id', [$runId]));
    }

    /** @return list<BashProcessRecordDTO> */
    public function expiredSnapshots(\DateTimeImmutable $cutoff, ?\DateTimeImmutable $afterFinishedAt, int $afterId, int $limit): array
    {
        $query = $this->expiredQuery($cutoff);
        if (null !== $afterFinishedAt) {
            $query->andWhere('(p.finished_at > :after OR (p.finished_at = :after AND p.id > :id))')
                ->setParameter('after', $afterFinishedAt->format('Y-m-d H:i:s'))->setParameter('id', $afterId);
        }

        return array_map($this->hydrateSnapshot(...), $query->orderBy('p.finished_at')->addOrderBy('p.id')->setMaxResults($limit)->fetchAllAssociative());
    }

    /**
     * Recheck passive eligibility while holding the native sidecar locks.
     *
     * @param list<int> $ids
     *
     * @return list<BashProcessRecordDTO>
     */
    public function expiredSnapshotsForIds(array $ids, \DateTimeImmutable $cutoff): array
    {
        return array_map($this->hydrateSnapshot(...), $this->expiredQueryForIds($ids, $cutoff)->fetchAllAssociative());
    }

    /** @param list<int> $ids */
    public function deleteExpiredRecords(array $ids, \DateTimeImmutable $cutoff): int
    {
        $eligible = $this->expiredQueryForIds($ids, $cutoff)->select('p.id');

        return (int) $this->entityManager->getConnection()->executeStatement(
            'DELETE FROM background_process WHERE id IN ('.$eligible->getSQL().')',
            $eligible->getParameters(),
            $eligible->getParameterTypes(),
        );
    }

    /** @return list<array<string, mixed>> */
    public function recoveryCandidates(int $afterId, int $limit): array
    {
        return $this->recoveryQuery()->andWhere('p.id > :id')->setParameter('id', $afterId)
            ->orderBy('p.id')->setMaxResults($limit)->fetchAllAssociative();
    }

    /** @param list<int> $ids
     * @return list<array<string, mixed>>
     */
    public function recoveryCandidatesForIds(array $ids): array
    {
        return $this->recoveryQuery()->andWhere('p.id IN (:ids)')->setParameter('ids', $ids, ArrayParameterType::INTEGER)->fetchAllAssociative();
    }

    /**
     * Caller holds each exact sidecar lock and has positive, drained-writer exit evidence.
     *
     * @param non-empty-array<int, array{exit: NativeProcessExitDTO, finishedAt: \DateTimeImmutable}> $exits
     */
    public function recoverBashExits(array $exits): void
    {
        $values = implode(', ', array_fill(0, \count($exits), '(?, ?, ?, ?)'));
        $parameters = [];
        foreach ($exits as $id => $evidence) {
            $parameters[] = $id;
            $parameters[] = $evidence['exit']->exitCode;
            $parameters[] = $evidence['finishedAt']->format('Y-m-d H:i:s');
            $parameters[] = (0 === $evidence['exit']->logWriterExitCode ? BackgroundProcessStatusEnum::Finished : BackgroundProcessStatusEnum::FinishedUnclean)->value;
        }
        $parameters[] = BackgroundProcessStatusEnum::Stopped->value;
        $parameters[] = Clock::get()->now()->format('Y-m-d H:i:s');
        $parameters[] = BackgroundProcessStatusEnum::Running->value;
        $parameters[] = BackgroundProcessStatusEnum::Stopped->value;
        $this->entityManager->getConnection()->executeStatement(<<<SQL
            WITH exits(id, exit_code, finished_at, terminal) AS (VALUES $values)
            UPDATE background_process AS p
            SET finished_at = exits.finished_at, exit_code = COALESCE(p.exit_code, exits.exit_code),
                status = CASE WHEN p.status = ? THEN p.status ELSE exits.terminal END, updated_at = ?
            FROM exits
            WHERE p.id = exits.id AND p.code_mode_id IS NULL AND p.finished_at IS NULL AND p.status IN (?, ?)
            SQL, $parameters);
    }

    /**
     * Snapshot references under the acquired candidate locks. Preserve the
     * conservative suffix comparison: aliases, other directories and longer
     * basenames may retain evidence, but cannot authorize a deletion.
     *
     * @param list<string> $statusPaths canonical lock keys
     *
     * @return array<string, list<int>> Up to two distinct owners per path (enough to detect ambiguity)
     */
    public function sidecarReferences(array $statusPaths): array
    {
        $siblings = [];
        foreach ($statusPaths as $statusPath) {
            $stem = substr(basename($statusPath), 0, -7);
            foreach (['.status', '.log', '.pid'] as $suffix) {
                $name = $stem.$suffix;
                $siblings[\strlen($name)][$name][] = $statusPath;
            }
        }
        $references = [];
        foreach ($this->entityManager->getConnection()->iterateAssociative('SELECT id, status_path, log_path FROM background_process') as $row) {
            $id = (int) $row['id'];
            foreach ([(string) $row['status_path'], (string) $row['log_path']] as $path) {
                foreach ($siblings as $length => $matches) {
                    foreach ($matches[substr($path, -$length)] ?? [] as $statusPath) {
                        $owners = $references[$statusPath] ?? [];
                        if (\count($owners) < 2 && !\in_array($id, $owners, true)) {
                            $references[$statusPath][] = $id;
                        }
                    }
                }
            }
        }

        return $references;
    }

    public function latestSnapshot(int $pid): ?BashProcessRecordDTO
    {
        $row = $this->entityManager->getConnection()->fetchAssociative('SELECT * FROM background_process WHERE pid = ? ORDER BY id DESC LIMIT 1', [$pid]);

        return false === $row ? null : $this->hydrateSnapshot($row);
    }

    /** @param list<string> $runIds
     * @return list<BashProcessRecordDTO>
     */
    public function completionSnapshots(array $runIds): array
    {
        if ([] === $runIds) {
            return [];
        }
        $rows = $this->entityManager->getConnection()->fetchAllAssociative('SELECT * FROM background_process WHERE session_id IN (?) AND backgrounded_at IS NOT NULL AND finished_at IS NOT NULL AND completion_notified_at IS NULL ORDER BY id', [$runIds], [ArrayParameterType::STRING]);

        return array_map($this->hydrateSnapshot(...), $rows);
    }

    /** Owner-only acknowledgement after durable completion admission. */
    public function markCompletionNotified(int $recordId, string $runId): void
    {
        $now = Clock::get()->now()->format('Y-m-d H:i:s');
        $this->entityManager->getConnection()->executeStatement('UPDATE background_process SET completion_notified_at = COALESCE(completion_notified_at, ?), updated_at = ? WHERE id = ? AND session_id = ?', [$now, $now, $recordId, $runId]);
    }

    public function isAcceptedRecord(int $recordId, string $runId): bool
    {
        return false !== $this->entityManager->getConnection()->fetchOne('SELECT id FROM background_process WHERE id = ? AND session_id = ? AND backgrounded_at IS NOT NULL', [$recordId, $runId]);
    }

    public function acceptedRecordId(string $runId, int $pid): ?int
    {
        $id = $this->entityManager->getConnection()->fetchOne('SELECT id FROM background_process WHERE session_id = ? AND pid = ? AND backgrounded_at IS NOT NULL ORDER BY id DESC LIMIT 1', [$runId, $pid]);

        return false === $id ? null : (int) $id;
    }

    public function decide(int $recordId, string $runId, BashProcessActionEnum $action, ProcessLifecycle $lifecycle): ?BashProcessSnapshotDTO
    {
        $observedExit = false;
        $decision = $this->entityManager->getConnection()->transactional(function () use ($recordId, $runId, $action, $lifecycle, &$observedExit): ?BashProcessSnapshotDTO {
            $connection = $this->entityManager->getConnection();
            $row = $connection->fetchAssociative('SELECT * FROM background_process WHERE id = ? AND session_id = ?', [$recordId, $runId]);
            if (false === $row) {
                return null;
            }
            $status = BackgroundProcessStatusEnum::from((string) $row['status']);
            $finished = null !== $row['finished_at'];
            if (BashProcessActionEnum::DeleteFinished === $action) {
                // Cleanup can only retire an immutable finished row. Recheck
                // scope and classification on metadata retry, never trust the
                // maintenance candidate as authority to delete another job.
                if (!$finished) {
                    return null;
                }
                $connection->delete('background_process', ['id' => $recordId, 'session_id' => $runId]);

                return new BashProcessSnapshotDTO($recordId, $runId, null === $row['pid'] ? null : (int) $row['pid'], null === $row['pgid'] ? null : (int) $row['pgid'], (string) $row['status_path'], true, $status, false);
            }
            $now = Clock::get()->now()->format('Y-m-d H:i:s');
            $signalRequired = false;
            $pid = $this->resolveObservedPid($row, $lifecycle);
            if (!$finished) {
                $observation = $lifecycle->observeExit((string) $row['status_path'], $pid);
                $exit = $observation->exit;
                $exitCode = $exit?->exitCode;
                $nativeExit = $observation->exited;
                $accepted = null !== $row['backgrounded_at'];
                $settledForegroundStop = !$accepted && ((BashProcessActionEnum::SettleStop === $action && (bool) $row['stopped_by_user'])
                    || (BashProcessActionEnum::SettleTimeout === $action && BackgroundProcessStatusEnum::Stopped === $status));
                if ($nativeExit || $settledForegroundStop) {
                    $observedExit = $accepted && $nativeExit;
                    $finished = true;
                    if (BackgroundProcessStatusEnum::Stopped !== $status) {
                        $status = null !== $exit && 0 === $exit->logWriterExitCode ? BackgroundProcessStatusEnum::Finished : BackgroundProcessStatusEnum::FinishedUnclean;
                    }
                    $connection->executeStatement('UPDATE background_process SET finished_at = ?, exit_code = ?, status = ?, updated_at = ? WHERE id = ?', [$now, $exitCode, $status->value, $now, $recordId]);
                } elseif (-1 !== $exitCode && BashProcessActionEnum::Timeout === $action && null !== $row['backgrounded_at'] && null !== $row['deadline_nanoseconds'] && hrtime(true) >= (int) $row['deadline_nanoseconds'] && !(bool) $row['stopped_by_user']) {
                    $status = BackgroundProcessStatusEnum::Stopped;
                    $signalRequired = true;
                    $connection->executeStatement('UPDATE background_process SET status = ?, updated_at = ? WHERE id = ?', [$status->value, $now, $recordId]);
                } elseif (-1 !== $exitCode && BashProcessActionEnum::Stop === $action) {
                    // Metadata records the request, not proof that TERM occurred.
                    // ProcessLifecycle validates current native ownership before signalling.
                    $status = BackgroundProcessStatusEnum::Stopped;
                    $signalRequired = true;
                    if (!(bool) $row['stopped_by_user']) {
                        $connection->executeStatement('UPDATE background_process SET stopped_by_user = 1, status = ?, updated_at = ? WHERE id = ?', [$status->value, $now, $recordId]);
                    }
                }
                if (null !== $pid && null === $row['pid']) {
                    $connection->executeStatement(
                        'UPDATE background_process SET pid = ?, updated_at = ? WHERE id = ? AND pid IS NULL',
                        [$pid, $now, $recordId],
                    );
                }
            }

            return new BashProcessSnapshotDTO($recordId, $runId, $pid, null === $row['pgid'] ? null : (int) $row['pgid'], (string) $row['status_path'], $finished, $status, $signalRequired && null !== $pid);
        });
        if ($observedExit) {
            $this->observations?->publish($runId, 'bash:'.$recordId, false);
        }

        return $decision;
    }

    /** Read the retirement gates under the invocation sidecar lock. */
    public function canRetireCodeModeRecord(int $recordId): bool
    {
        return (bool) $this->entityManager->getConnection()->fetchOne(<<<'SQL'
            SELECT CASE WHEN d.id IS NOT NULL THEN
                CASE WHEN json_valid(p.code_mode_launch) THEN json_type(p.code_mode_launch, '$.standaloneTurn') IS NOT 'integer' ELSE 0 END
                AND d.status = :completed AND (d.backgrounded_at IS NULL OR EXISTS (
                    SELECT 1 FROM background_completion_receipt r
                    WHERE r.identity = d.deferred_id AND r.disposition = :consumed
                ))
            ELSE p.finished_at IS NOT NULL AND CASE WHEN json_valid(p.code_mode_launch) THEN
                json_type(p.code_mode_launch, '$.standaloneTurn') = 'integer'
            END END
            FROM background_process p
            LEFT JOIN tool_deferred_completion d ON d.deferred_id = p.code_mode_id
                AND d.run_id = p.session_id AND d.tool_name = 'code_mode'
            WHERE p.id = :id AND p.code_mode_id IS NOT NULL
            SQL, [
            'id' => $recordId,
            'completed' => DeferredToolCompletionStatusEnum::Completed->value,
            'consumed' => BackgroundCompletionDispositionEnum::Consumed->value,
        ]);
    }

    /** Passive recovery never claims or settles a background notification. */
    public function classifyForegroundCodeModeExit(int $recordId): void
    {
        $this->entityManager->getConnection()->executeStatement(<<<'SQL'
            UPDATE background_process AS p SET status = :finished, updated_at = :now
            WHERE p.id = :id AND p.code_mode_id IS NOT NULL AND p.status = :running AND p.started_at IS NULL
              AND NOT EXISTS (SELECT 1 FROM tool_deferred_completion d
                WHERE d.run_id = p.session_id AND d.deferred_id = p.code_mode_id
                  AND d.tool_name = 'code_mode' AND d.backgrounded_at IS NOT NULL)
            SQL, [
                'id' => $recordId,
                'finished' => BackgroundProcessStatusEnum::Finished->value,
                'running' => BackgroundProcessStatusEnum::Running->value,
                'now' => Clock::get()->now()->format('Y-m-d H:i:s'),
            ]);
    }

    /** @param list<int> $ids */
    private function expiredQueryForIds(array $ids, \DateTimeImmutable $cutoff): QueryBuilder
    {
        return $this->expiredQuery($cutoff)->andWhere('p.id IN (:ids)')->setParameter('ids', $ids, ArrayParameterType::INTEGER);
    }

    private function recoveryQuery(): QueryBuilder
    {
        return $this->entityManager->getConnection()->createQueryBuilder()
            ->select('p.id', 'p.session_id', 'p.status_path', 'p.log_path', 'p.code_mode_id', 'p.status')
            ->from('background_process', 'p')
            ->where("p.code_mode_id IS NOT NULL OR (p.finished_at IS NULL AND p.status IN ('running', 'stopped'))");
    }

    private function expiredQuery(\DateTimeImmutable $cutoff): QueryBuilder
    {
        // Code-mode finished_at is a launch fence, not proof of native exit.
        // Never observe PIDs or repair status from this cross-controller query.
        return $this->entityManager->getConnection()->createQueryBuilder()->select('p.*')->from('background_process', 'p')
            ->where('p.code_mode_id IS NULL AND p.finished_at < :cutoff AND p.status IN (:terminal)')
            ->andWhere("(p.backgrounded_at IS NULL OR EXISTS (SELECT 1 FROM background_completion_receipt r WHERE r.identity = 'background-process-' || p.id AND r.disposition = :consumed))")
            ->setParameter('cutoff', $cutoff->format('Y-m-d H:i:s'))
            ->setParameter('terminal', [BackgroundProcessStatusEnum::Finished->value, BackgroundProcessStatusEnum::FinishedUnclean->value, BackgroundProcessStatusEnum::Stopped->value], ArrayParameterType::STRING)
            ->setParameter('consumed', BackgroundCompletionDispositionEnum::Consumed->value);
    }

    /** @param array<string, mixed> $row */
    private function hydrateSnapshot(array $row): BashProcessRecordDTO
    {
        return new BashProcessRecordDTO(
            (int) $row['id'], null === $row['pid'] ? null : (int) $row['pid'], null === $row['pgid'] ? null : (int) $row['pgid'],
            (string) $row['session_id'], (string) $row['command'], (string) $row['log_path'], (string) $row['status_path'],
            null === $row['started_at'] ? null : new \DateTimeImmutable((string) $row['started_at']), null === $row['finished_at'] ? null : new \DateTimeImmutable((string) $row['finished_at']),
            null === $row['exit_code'] ? null : (int) $row['exit_code'], (bool) $row['stopped_by_user'],
            null === $row['backgrounded_at'] ? null : new \DateTimeImmutable((string) $row['backgrounded_at']),
            null === $row['tool_call_id'] ? null : (string) $row['tool_call_id'], (bool) $row['background_requested'],
            null === $row['completion_notified_at'] ? null : new \DateTimeImmutable((string) $row['completion_notified_at']),
            BackgroundProcessStatusEnum::from((string) $row['status']),
            null === $row['deadline_nanoseconds'] ? null : (int) $row['deadline_nanoseconds'],
        );
    }

    /**
     * Prefer the durable PID column; otherwise recover a positive validated PID
     * from the exact native .pid sidecar. Missing evidence means unknown.
     *
     * @param array<string, mixed> $row
     */
    private function resolveObservedPid(array $row, ProcessLifecycle $lifecycle): ?int
    {
        $pid = null === $row['pid'] ? null : (int) $row['pid'];
        if (null !== $pid && $pid > 0) {
            return $pid;
        }

        return $lifecycle->readPidFile((string) ($row['status_path'] ?? ''));
    }
}
