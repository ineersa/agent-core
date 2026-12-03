<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tool;

use Doctrine\DBAL\Exception\RetryableException;
use Ineersa\CodingAgent\Config\BackgroundProcessConfig;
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
        $cutoff = Clock::get()->now()->modify('-'.BackgroundProcessCleanupTask::RETENTION_SECONDS.' seconds');
        $candidates = $this->store->recoveryCandidates($this->afterId, self::BATCH_SIZE);
        foreach ($candidates as $candidate) {
            $this->afterId = (int) $candidate['id'];
            $this->attempt((string) $candidate['status_path'], (string) $candidate['session_id'], function () use ($candidate, $cutoff): bool {
                $current = $this->store->recoveryCandidate((int) $candidate['id']);
                if (null === $current || $current['status_path'] !== $candidate['status_path'] || $current['session_id'] !== $candidate['session_id']) {
                    return false;
                }
                $run = (string) $current['session_id'];
                $prefix = '' === $run ? '' : hash('sha256', $run).'-';
                if (1 !== preg_match('/^'.$prefix.'[a-f0-9]{64}\.status$/D', basename((string) $current['status_path']))) {
                    return false;
                }
                $evidence = $this->lifecycle->readRecoveryEvidence((string) $current['log_path'], (string) $current['status_path'], $cutoff);
                if (null === $evidence || $this->store->referencesSidecars((string) $current['status_path'], (int) $current['id'])) {
                    return false;
                }
                $this->store->recoverBashExit((int) $current['id'], $evidence['exit'], $evidence['finishedAt']);

                return true;
            });
        }
        if (\count($candidates) < self::BATCH_SIZE) {
            $this->afterId = 0;
        }
        $this->recoverOrphans($cutoff);
    }

    private function recoverOrphans(\DateTimeImmutable $cutoff): void
    {
        $directory = $this->config->storageDir;
        clearstatcache(true, $directory);
        if (!is_dir($directory) || !is_readable($directory) || !is_executable($directory) || is_link($directory)
            || $directory !== realpath($directory)) {
            $this->files = null;

            return;
        }
        // Carry the unsorted directory stream, not an inventory, across passes.
        // Mutation/restart may skip or repeat positions; a wrong position only
        // delays work. Every candidate is freshly validated under its exact lock.
        $this->files ??= new \FilesystemIterator($directory, \FilesystemIterator::SKIP_DOTS);
        for ($scanned = 0; $scanned < self::BATCH_SIZE && $this->files->valid(); ++$scanned) {
            $name = $this->files->getFilename();
            $this->files->next();
            if (1 !== preg_match('/^[a-f0-9]{64}(?:-[a-f0-9]{64})?\.status$/D', $name)) {
                continue;
            }
            $status = $directory.'/'.$name;
            $this->attempt($status, null, function () use ($status, $cutoff): bool {
                $log = substr($status, 0, -7).'.log';
                if (null === $this->lifecycle->readRecoveryEvidence($log, $status, $cutoff)
                    || $this->store->referencesSidecars($status)) {
                    return false;
                }

                return $this->lifecycle->deleteLockedRecordSidecars($log, $status);
            });
        }
        if (!$this->files->valid()) {
            $this->files = null;
        }
    }

    /** @param callable(): bool $operation */
    private function attempt(string $status, ?string $run, callable $operation): void
    {
        try {
            $this->lifecycle->tryWithSidecarLock($status, $operation);
        } catch (RetryableException $exception) {
            // Do not multiply SQLite's busy wait across a whole page. The next
            // scheduler tick continues from the carried cursor after contention.
            throw $exception;
        } catch (\Throwable $exception) {
            // A local I/O failure preserves evidence and must not hide its cause.
            $this->logger->warning('background_process.recovery_failed', [
                'component' => 'tool.background_process', 'event_type' => 'background_process.recovery_failed',
                'run_id' => $run, 'session_id' => $run, 'exception' => $exception, 'message' => $exception->getMessage(),
            ]);
        }
    }
}
