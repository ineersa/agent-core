<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tool;

use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

/** Retire residual lock files, not process sidecars or catalog rows. */
#[AsPeriodicTask(frequency: 300, schedule: 'default')]
final class NativeSidecarLockPruneTask
{
    private const int BATCH_SIZE = 500;
    private const int RETENTION_SECONDS = 86400;

    private ?\FilesystemIterator $files = null;

    public function __construct(
        private readonly string $lockDirectory,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function __invoke(): void
    {
        if (!$this->directoryIsSafe()) {
            $this->files = null;

            return;
        }
        // Keep only a position hint. Mutation can delay work until the next sweep.
        $this->files ??= new \FilesystemIterator($this->lockDirectory, \FilesystemIterator::SKIP_DOTS);
        $cutoff = Clock::get()->now()->getTimestamp() - self::RETENTION_SECONDS;
        for ($scanned = 0; $scanned < self::BATCH_SIZE && $this->files->valid(); ++$scanned) {
            $name = $this->files->getFilename();
            $this->files->next();
            // Symfony keeps 50 key characters and seven base64 hash characters,
            // replacing '/' with '_'. The full native key cannot be recovered.
            if (1 === preg_match('/^sf\.bash\.sidecars\.[a-f0-9]{36}\.[A-Za-z0-9+_]{7}\.lock$/D', $name)) {
                $this->prune($this->lockDirectory.'/'.$name, $cutoff);
            }
        }
        if (!$this->files->valid()) {
            $this->files = null;
        }
    }

    private function directoryIsSafe(): bool
    {
        clearstatcache(true);

        return $this->lockDirectory === realpath($this->lockDirectory)
            && is_dir($this->lockDirectory) && is_readable($this->lockDirectory) && is_executable($this->lockDirectory);
    }

    /** Symfony Lock needs the original key; opaque legacy filenames require an existing-file flock here. */
    private function prune(string $path, int $cutoff): void
    {
        clearstatcache(true, $path);
        $before = @lstat($path);
        if (false === $before || !$this->eligible($before, $cutoff) || !is_readable($path)) {
            return;
        }
        // Never create locks in maintenance. Preflight rejects special files;
        // this protocol coordinates with cooperating acquirers, not arbitrary renames.
        // Like Symfony, prefer a writable handle for filesystems that need it
        // for exclusive locks, with a read-only fallback for existing files.
        error_clear_last();
        $handle = @fopen($path, 'r+b');
        if (false === $handle) {
            error_clear_last();
            $handle = @fopen($path, 'rb');
        }
        if (false === $handle) {
            $this->logFailure('open');

            return;
        }
        $held = false;
        try {
            error_clear_last();
            $held = @flock($handle, \LOCK_EX | \LOCK_NB, $busy);
            if (!$held) {
                if (0 === $busy) {
                    $this->logFailure('acquire');
                }

                return;
            }
            if (!$this->directoryIsSafe()) {
                return;
            }
            $opened = fstat($handle);
            $current = @lstat($path);
            if (false === $opened || false === $current || !$this->eligible($opened, $cutoff) || !$this->eligible($current, $cutoff)
                || $before['dev'] !== $opened['dev'] || $before['ino'] !== $opened['ino']
                || $current['dev'] !== $opened['dev'] || $current['ino'] !== $opened['ino']) {
                return;
            }
            // Unlink while exclusively held. Only new Symfony acquirers reject
            // stale opened inodes; old versions must not overlap this protocol.
            error_clear_last();
            if (!@unlink($path)) {
                $this->logFailure('unlink');
            }
        } finally {
            if ($held) {
                error_clear_last();
                if (!@flock($handle, \LOCK_UN)) {
                    $this->logFailure('release');
                }
            }
            fclose($handle);
        }
    }

    /** @param array{mode: int, size: int, mtime: int} $stat */
    private function eligible(array $stat, int $cutoff): bool
    {
        return 0100000 === ($stat['mode'] & 0170000) && 0 === $stat['size'] && $stat['mtime'] <= $cutoff;
    }

    private function logFailure(string $operation): void
    {
        $this->logger->warning('background_process.sidecar_lock_prune_failed', [
            'component' => 'tool.background_process', 'event_type' => 'background_process.sidecar_lock_prune_failed',
            'run_id' => null, 'session_id' => null, 'operation' => $operation, 'error' => error_get_last()['message'] ?? null,
        ]);
    }
}
