<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tool;

use Ineersa\CodingAgent\Config\BackgroundProcessConfig;
use Ineersa\CodingAgent\Tool\BackgroundProcess\DTO\NativeProcessExitDTO;
use Ineersa\CodingAgent\Tool\BackgroundProcess\ProcessLifecycle;
use Ineersa\CodingAgent\Tool\BackgroundProcess\ProcessStore;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

/** Recover only positive native exit evidence; free locks and age never prove death. */
#[AsPeriodicTask(frequency: 300, schedule: 'default')]
final class BackgroundProcessRecoveryTask
{
    public const int BATCH_SIZE = 500;

    private int $afterId = 0;
    private ?\FilesystemIterator $files = null;

    public function __construct(
        private readonly ProcessStore $store,
        private readonly ProcessLifecycle $lifecycle,
        private readonly BackgroundProcessConfig $config,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function __invoke(): void
    {
        $now = Clock::get()->now();
        $cutoff = $now->modify('-'.BackgroundProcessCleanupTask::RETENTION_SECONDS.' seconds');
        $candidates = $this->store->recoveryCandidates($this->afterId, self::BATCH_SIZE);
        $paths = [];
        $initial = [];
        foreach ($candidates as $candidate) {
            $id = $this->afterId = (int) $candidate['id'];
            $status = ProcessLifecycle::canonicalSidecarPath((string) $candidate['status_path']);
            if (null !== $status) {
                $paths[$id] = $status;
                $initial[$id] = $candidate;
            }
        }
        if (\count($candidates) < self::BATCH_SIZE) {
            $this->afterId = 0;
        }
        [$orphans, $codeModeFiles] = $this->orphanCandidates($cutoff);
        $keys = array_unique([...array_values($paths), ...$orphans]);
        foreach (array_chunk($keys, ProcessLifecycle::LOCK_BATCH_SIZE) as $chunk) {
            $this->recoverChunk($chunk, $paths, $initial, $orphans, $cutoff);
        }
        $this->retireCodeMode($codeModeFiles);
    }

    /**
     * Retire what the removed code-mode runtime left: its rows, its
     * `code-mode-*` sidecars and any host still running that this storage
     * directory provably owns. Once retired, nothing is left to find.
     *
     * @param list<string> $files canonical status paths of code-mode sidecar sets
     */
    private function retireCodeMode(array $files): void
    {
        $records = $this->store->codeModeRecords(self::BATCH_SIZE);
        $byStatus = [];
        foreach ($records as $statusPath => $ids) {
            $canonical = ProcessLifecycle::canonicalSidecarPath($statusPath);
            if (null === $canonical) {
                // No storage directory, so no sidecars or host to prove: only the row is left.
                $this->store->deleteCodeModeRecords($ids);
                continue;
            }
            $byStatus[$canonical] = [...$byStatus[$canonical] ?? [], ...$ids];
        }
        foreach ($files as $status) {
            $byStatus[$status] ??= [];
        }
        foreach (array_chunk(array_keys($byStatus), ProcessLifecycle::LOCK_BATCH_SIZE) as $chunk) {
            $locks = $this->lifecycle->trySidecarLocks($chunk);
            try {
                foreach ($locks as $status => $lock) {
                    $this->retireCodeModeSet($status, $byStatus[$status]);
                }
            } finally {
                foreach ($locks as $lock) {
                    $lock->release();
                }
            }
        }
    }

    /** @param list<int> $ids Caller holds the exact sidecar lock. */
    private function retireCodeModeSet(string $status, array $ids): void
    {
        try {
            // The wrapper's PID file and command line prove ownership; ownedPgid()
            // refuses a reused PID, so nothing unproven is signalled.
            $pid = $this->lifecycle->readPidFile($status);
            if (null !== $pid && null !== $this->lifecycle->ownedPgid($pid, $status)
                && 'KILL' === $this->lifecycle->stopProcess($pid, $pid, $status)->signalSent && $this->lifecycle->isAlive($pid)) {
                // Still exiting after KILL: retry on a later pass.
                return;
            }
            if ([] !== $ids) {
                $this->store->deleteCodeModeRecords($ids);
            }
            $this->lifecycle->deleteLockedRecordSidecars(substr($status, 0, -7).'.log', $status);
        } catch (\Throwable $exception) {
            $this->logFailure($exception, null);
        }
    }

    /**
     * @param list<string>                     $chunk
     * @param array<int, string>               $paths
     * @param array<int, array<string, mixed>> $initial
     * @param list<string>                     $orphans
     */
    private function recoverChunk(array $chunk, array $paths, array $initial, array $orphans, \DateTimeImmutable $cutoff): void
    {
        $locks = $this->lifecycle->trySidecarLocks($chunk);
        try {
            if ([] === $locks) {
                return;
            }
            $ids = array_keys(array_filter($paths, static fn (string $path): bool => isset($locks[$path])));
            $current = [] === $ids ? [] : $this->store->recoveryCandidatesForIds($ids);
            $references = $this->store->sidecarReferences(array_keys($locks));
            $exits = [];
            foreach ($current as $record) {
                $id = (int) $record['id'];
                $status = $paths[$id];
                if ($record !== $initial[$id] || ($references[$status] ?? []) !== [$id]
                    || ProcessLifecycle::canonicalSidecarPath((string) $record['status_path']) !== $status) {
                    continue;
                }
                $run = (string) $record['session_id'];
                $prefix = '' === $run ? '' : hash('sha256', $run).'-';
                $log = ProcessLifecycle::canonicalSidecarPath((string) $record['log_path']);
                if (null === $log) {
                    continue;
                }
                if (1 !== preg_match('/^'.$prefix.'[a-f0-9]{64}\.status$/D', basename($status))) {
                    continue;
                }
                $evidence = $this->readEvidence($log, $status, $cutoff, $run);
                if (null !== $evidence) {
                    $exits[$id] = $evidence;
                }
            }
            if ([] !== $exits) {
                $this->store->recoverBashExits($exits);
            }
            foreach ($orphans as $status) {
                if (!isset($locks[$status]) || isset($references[$status])) {
                    continue;
                }
                $log = substr($status, 0, -7).'.log';
                if (null !== $this->readEvidence($log, $status, $cutoff, null)) {
                    try {
                        $this->lifecycle->deleteLockedRecordSidecars($log, $status);
                    } catch (\Throwable $exception) {
                        $this->logFailure($exception, null);
                    }
                }
            }
        } finally {
            foreach ($locks as $lock) {
                $lock->release();
            }
        }
    }

    /** @return array{list<string>, list<string>} bash orphan status paths, then code-mode sidecar status paths */
    private function orphanCandidates(\DateTimeImmutable $cutoff): array
    {
        $directory = $this->config->storageDir;
        clearstatcache(true, $directory);
        if (!is_dir($directory) || !is_readable($directory) || !is_executable($directory) || is_link($directory)
            || $directory !== realpath($directory)) {
            $this->files = null;

            return [[], []];
        }
        // Carry the unsorted directory stream, not an inventory, across passes.
        // Mutation/restart may skip or repeat positions; a wrong position only
        // delays work. Every candidate is freshly validated under its exact lock.
        $this->files ??= new \FilesystemIterator($directory, \FilesystemIterator::SKIP_DOTS);
        $orphans = [];
        $codeMode = [];
        for ($scanned = 0; $scanned < self::BATCH_SIZE && $this->files->valid(); ++$scanned) {
            $name = $this->files->getFilename();
            $this->files->next();
            // A live code-mode host has no status file yet, so any sibling names its set.
            if (1 === preg_match('/^(code-mode-[a-f0-9]{64}-[a-f0-9]{64})\.(?:pid|log|status)$/D', $name, $matches)) {
                $codeMode[$directory.'/'.$matches[1].'.status'] = true;
                continue;
            }
            if (1 !== preg_match('/^[a-f0-9]{64}(?:-[a-f0-9]{64})?\.status$/D', $name)) {
                continue;
            }
            $status = $directory.'/'.$name;
            if (null !== $this->readEvidence(substr($status, 0, -7).'.log', $status, $cutoff, null)) {
                $orphans[] = $status;
            }
        }
        if (!$this->files->valid()) {
            $this->files = null;
        }

        return [$orphans, array_keys($codeMode)];
    }

    /** @return array{exit: NativeProcessExitDTO, finishedAt: \DateTimeImmutable}|null */
    private function readEvidence(string $log, string $status, \DateTimeImmutable $cutoff, ?string $run): ?array
    {
        try {
            return $this->lifecycle->readRecoveryEvidence($log, $status, $cutoff);
        } catch (\Throwable $exception) {
            $this->logFailure($exception, $run);

            return null;
        }
    }

    private function logFailure(\Throwable $exception, ?string $run): void
    {
        // A local I/O failure preserves evidence and must not hide its cause.
        $this->logger->warning('background_process.recovery_failed', [
            'component' => 'tool.background_process', 'event_type' => 'background_process.recovery_failed',
            'run_id' => $run, 'session_id' => $run, 'exception' => $exception, 'message' => $exception->getMessage(),
        ]);
    }
}
