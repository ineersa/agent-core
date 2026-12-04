<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tool;

use Ineersa\CodingAgent\Config\BackgroundProcessConfig;
use Ineersa\CodingAgent\Entity\BackgroundProcessRepository;
use Ineersa\CodingAgent\Entity\BackgroundProcessStatusEnum;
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

    private const int CODE_MODE_RETENTION_SECONDS = 7 * 86400;

    private int $afterId = 0;
    private ?\FilesystemIterator $files = null;

    public function __construct(
        private readonly ProcessStore $store,
        private readonly BackgroundProcessRepository $records,
        private readonly ProcessLifecycle $lifecycle,
        private readonly BackgroundProcessConfig $config,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function __invoke(): void
    {
        $now = Clock::get()->now();
        $cutoff = $now->modify('-'.BackgroundProcessCleanupTask::RETENTION_SECONDS.' seconds');
        $codeModeCutoff = $now->getTimestamp() - self::CODE_MODE_RETENTION_SECONDS;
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
        $orphans = $this->orphanCandidates($cutoff, $codeModeCutoff);
        $keys = array_unique([...array_values($paths), ...$orphans]);
        foreach (array_chunk($keys, ProcessLifecycle::LOCK_BATCH_SIZE) as $chunk) {
            $this->recoverChunk($chunk, $paths, $initial, $orphans, $cutoff, $codeModeCutoff);
        }
    }

    /**
     * @param list<string>                     $chunk
     * @param array<int, string>               $paths
     * @param array<int, array<string, mixed>> $initial
     * @param list<string>                     $orphans
     */
    private function recoverChunk(array $chunk, array $paths, array $initial, array $orphans, \DateTimeImmutable $cutoff, int $codeModeCutoff): void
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
                if (null !== $record['code_mode_id']) {
                    $this->recoverCodeMode($id, $run, (string) $record['code_mode_id'], $log, $status, $codeModeCutoff, BackgroundProcessStatusEnum::Running->value === $record['status']);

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
                if ($this->isRetirableOrphan($log, $status, $cutoff, $codeModeCutoff)) {
                    if (str_starts_with(basename($status), 'code-mode-')) {
                        $this->retireCodeMode($log, $status);

                        continue;
                    }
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

    private function recoverCodeMode(int $id, string $run, string $invocation, string $log, string $status, int $codeModeCutoff, bool $running): void
    {
        if ('' === $run || '' === $invocation || basename($status) !== 'code-mode-'.hash('sha256', $run).'-'.hash('sha256', $invocation).'.status') {
            return;
        }
        $mtime = $this->readCodeModeExitMtime($log, $status, $run);
        if (null === $mtime) {
            return;
        }
        if ($running) {
            $this->store->classifyForegroundCodeModeExit($id);
        }
        if ($mtime >= $codeModeCutoff || !$this->store->canRetireCodeModeRecord($id)) {
            return;
        }
        $this->retireCodeMode($log, $status, $run, $invocation);
    }

    private function retireCodeMode(string $log, string $status, ?string $run = null, ?string $invocation = null): void
    {
        try {
            if (!$this->lifecycle->deleteLockedRecordSidecars($log, $status, keepStatus: true)) {
                return;
            }
        } catch (\Throwable $exception) {
            $this->logFailure($exception, $run);

            return;
        }
        // Keep the native marker until catalog deletion succeeds. A failed DB
        // write leaves a tracked retry; a failed final unlink leaves a rowless retry.
        if (null !== $run && null !== $invocation) {
            $this->records->removeCodeModeLaunch($run, $invocation);
        }
        try {
            $this->lifecycle->deleteLockedCodeModeStatus($log, $status);
        } catch (\Throwable $exception) {
            $this->logFailure($exception, $run);
        }
    }

    private function isRetirableOrphan(string $log, string $status, \DateTimeImmutable $cutoff, int $codeModeCutoff): bool
    {
        if (str_starts_with(basename($status), 'code-mode-')) {
            $mtime = $this->readCodeModeExitMtime($log, $status, null);

            return null !== $mtime && $mtime < $codeModeCutoff;
        }

        return null !== $this->readEvidence($log, $status, $cutoff, null);
    }

    /** @return list<string> */
    private function orphanCandidates(\DateTimeImmutable $cutoff, int $codeModeCutoff): array
    {
        $directory = $this->config->storageDir;
        clearstatcache(true, $directory);
        if (!is_dir($directory) || !is_readable($directory) || !is_executable($directory) || is_link($directory)
            || $directory !== realpath($directory)) {
            $this->files = null;

            return [];
        }
        // Carry the unsorted directory stream, not an inventory, across passes.
        // Mutation/restart may skip or repeat positions; a wrong position only
        // delays work. Every candidate is freshly validated under its exact lock.
        $this->files ??= new \FilesystemIterator($directory, \FilesystemIterator::SKIP_DOTS);
        $orphans = [];
        for ($scanned = 0; $scanned < self::BATCH_SIZE && $this->files->valid(); ++$scanned) {
            $name = $this->files->getFilename();
            $this->files->next();
            if (1 !== preg_match('/^(?:[a-f0-9]{64}(?:-[a-f0-9]{64})?|code-mode-[a-f0-9]{64}-[a-f0-9]{64})\.status$/D', $name)) {
                continue;
            }
            $status = $directory.'/'.$name;
            if ($this->isRetirableOrphan(substr($status, 0, -7).'.log', $status, $cutoff, $codeModeCutoff)) {
                $orphans[] = $status;
            }
        }
        if (!$this->files->valid()) {
            $this->files = null;
        }

        return $orphans;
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

    private function readCodeModeExitMtime(string $log, string $status, ?string $run): ?int
    {
        try {
            return $this->lifecycle->readCodeModeExitMtime($log, $status);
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
