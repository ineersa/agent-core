<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Session;

use Ineersa\AgentCore\Schema\SchemaVersion;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;

final readonly class SessionHistoryMigrator
{
    public function __construct(private LegacySessionRecordMigrator $records, private LockFactory $locks, private Filesystem $filesystem, #[Autowire(service: 'hatfield.controller.session_owner.lock_factory')] private LockFactory $owners)
    {
    }

    /** @param callable(string, string, int, int): void $progress */
    public function migrate(string $root, bool $dryRun, bool $cleanup, callable $progress): void
    {
        for ($component = $root; '/' !== $component && '.' !== $component; $component = \dirname($component)) {
            if (is_link($component)) {
                throw new \RuntimeException('Session storage traverses a symbolic link: '.$component);
            }
        }
        foreach ($this->directories($root) as $session) {
            $cwd = getcwd();
            $cwd = false === $cwd ? '.' : $cwd;
            $canonicalCwd = realpath($cwd);
            $cwd = false === $canonicalCwd ? $cwd : $canonicalCwd;
            $owner = $dryRun ? null : $this->owners->createLock('hatfield.controller.session.'.hash('sha256', $cwd."\0".basename($session)), ttl: null);
            if (null !== $owner && !$owner->acquire()) {
                throw new \RuntimeException('Stop Hatfield before migrating '.$session);
            }
            try {
                $paths = [$session.'/events.jsonl'];
                if (!is_link($session.'/artifacts')) {
                    foreach ($this->directories($session.'/artifacts/agents') as $child) {
                        $paths[] = $child.'/events.jsonl';
                    }
                }
                foreach ($paths as $path) {
                    if (!is_file($path) || is_link($path)) {
                        continue;
                    }
                    $size = filesize($path);
                    if (false === $size) {
                        throw new \RuntimeException('Cannot size '.$path);
                    }
                    $receipt = $this->receipt($path.'.v1-migration.json');
                    $migrated = null !== $receipt && $this->matchesMigrated($path, $receipt);
                    $cut = $cleanup
                        ? ($migrated && true === $receipt['complete'] ? $size : 0)
                        : ($migrated ? $size : (new JsonlAppendJournal())->readableOffset($path, $size));
                    // A first append has no committed identity to lock; the
                    // parent session owner lock already fences this archive.
                    $lock = null;
                    if ($cut > 0) {
                        $first = new \SplFileObject($path, 'rb');
                        $record = $this->decode($first->fgets(), $path, 1);
                        $runId = $record->run_id ?? null;
                        if (!\is_string($runId) || '' === $runId) {
                            throw new \RuntimeException('Missing run identity: '.$path);
                        }
                        $lock = $dryRun ? null : $this->locks->createLock('hatfield-run-'.$runId);
                    }
                    if (null !== $lock && !$lock->acquire()) {
                        throw new \RuntimeException('Stop Hatfield before migrating '.$path);
                    }
                    try {
                        [$status, $input, $output] = $this->file($path, $dryRun, $cleanup);
                        $progress($path, $status, $input, $output);
                    } finally {
                        $lock?->release();
                    }
                }
            } finally {
                $owner?->release();
            }
        }
    }

    /** @return iterable<string> */
    private function directories(string $root): iterable
    {
        if (!is_dir($root) || is_link($root)) {
            return;
        }
        foreach (new \FilesystemIterator($root, \FilesystemIterator::SKIP_DOTS) as $entry) {
            if ($entry->isDir() && !$entry->isLink()) {
                yield $entry->getPathname();
            }
        }
    }

    /** @return array{string, int, int} */
    private function file(string $path, bool $dryRun, bool $cleanup): array
    {
        $receiptPath = $path.'.v1-migration.json';
        $backup = $path.'.v1.bak';
        clearstatcache(true, $path);
        $size = filesize($path);
        if (false === $size) {
            throw new \RuntimeException('Cannot size '.$path);
        }
        $receipt = $this->receipt($receiptPath);
        if ($cleanup) {
            if (null === $receipt || true !== $receipt['complete'] || !$this->matchesBackup($backup, $receipt) || !$this->matchesMigrated($path, $receipt)) {
                return ['backup not verified', $size, 0];
            }
            if (!$dryRun) {
                $this->filesystem->remove($backup);
            }

            return [$dryRun ? 'would clean backup' : 'cleaned backup', $receipt['source_size'], 0];
        }
        if (null !== $receipt && $this->matchesMigrated($path, $receipt)) {
            if (false === $receipt['complete'] && !$dryRun) {
                $this->complete($path, $receiptPath, $receipt);
            }

            return ['already migrated', $size, 0];
        }

        $append = new JsonlAppendJournal();
        $cut = $append->readableOffset($path, $size);
        $journal = $append->migrationEvidence($path);
        if (0 === $cut && [] === $journal) {
            return ['already migrated', $size, 0];
        }
        $temp = $dryRun ? null : $this->filesystem->tempnam(\dirname($path), '.session-migrate-');
        try {
            $output = null === $temp ? null : new \SplFileObject($temp, 'wb');
            [$version, $length, $hash] = $this->rewrite($path, $cut, $output);
            if (SchemaVersion::V2 === $version) {
                return ['already migrated', $size, 0];
            }
            if ($dryRun) {
                return ['would migrate', $size, $length];
            }
            if (null === $temp || null === $output || !$output->fflush()) {
                throw new \RuntimeException('Cannot flush migrated log '.$path);
            }
            unset($output);
            $sourceHash = hash_file('sha256', $path);
            if (false === $sourceHash) {
                throw new \RuntimeException('Cannot hash '.$path);
            }
            $identity = stat($path);
            $target = stat($temp);
            if (false === $identity || false === $target) {
                throw new \RuntimeException('Cannot identify migration source: '.$path);
            }
            $targetIdentity = 0 === $length ? $target['dev'].':'.$target['ino'] : null;
            $expected = ['source_device' => $identity['dev'], 'source_inode' => $identity['ino'], 'version' => 1, 'complete' => false, 'source_size' => $size, 'source_hash' => $sourceHash, 'prefix_size' => $length, 'prefix_hash' => $hash, 'target_identity' => $targetIdentity, 'journal' => $journal];
            if (null === $receipt) {
                if (file_exists($backup) || is_link($backup) || file_exists($receiptPath) || is_link($receiptPath)) {
                    throw new \RuntimeException('Migration backup or receipt already exists: '.$path);
                }
            } elseif (array_replace($receipt, ['target_identity' => $targetIdentity]) !== $expected) {
                throw new \RuntimeException('Prepared migration no longer matches '.$path);
            }
            $this->writeReceipt($receiptPath, $expected);
            if (!file_exists($backup) && !is_link($backup)) {
                $this->filesystem->hardlink($path, $backup);
            }
            if (!$this->matchesBackup($backup, $expected) || !$this->matches($path, $size, $sourceHash, false)) {
                throw new \RuntimeException('Migration source or backup changed: '.$path);
            }
            $mode = fileperms($path);
            if (false === $mode) {
                throw new \RuntimeException('Cannot inspect permissions: '.$path);
            }
            $this->filesystem->chmod($temp, $mode & 0777);
            $this->filesystem->rename($temp, $path, true);
            $this->complete($path, $receiptPath, $expected);

            return [[] === $journal ? 'migrated' : 'migrated; append evidence retained beside log', $size, $length];
        } finally {
            if (null !== $temp) {
                $this->filesystem->remove($temp);
            }
        }
    }

    /** @return array{?string, int, string} */
    private function rewrite(string $path, int $cut, ?\SplFileObject $output): array
    {
        $source = new \SplFileObject($path, 'rb');
        $hash = hash_init('sha256');
        $version = null;
        $length = 0;
        for ($lineNo = 1; $source->ftell() < $cut; ++$lineNo) {
            $line = $source->fgets();
            $record = $this->decode($line, $path, $lineNo);
            try {
                if ($source->ftell() > $cut || !str_ends_with($line, "\n")) {
                    throw new \UnexpectedValueException('Incomplete committed event line.');
                }
                $rowVersion = $record->schema_version ?? SchemaVersion::V1;
                if (!\in_array($rowVersion, [SchemaVersion::V1, SchemaVersion::V2], true) || (null !== $version && $version !== $rowVersion)) {
                    throw new \UnexpectedValueException('Unsupported or mixed event schema: '.get_debug_type($rowVersion).' '.(\is_string($rowVersion) ? $rowVersion : ''));
                }
                $version = $rowVersion;
                if (SchemaVersion::V2 === $version) {
                    continue;
                }
                $converted = json_encode($this->records->migrate($record), \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION)."\n";
                $bytes = \strlen($converted);
                if (null !== $output && $bytes !== $output->fwrite($converted)) {
                    throw new \RuntimeException('Cannot write complete migrated record.');
                }
                $length += $bytes;
                hash_update($hash, $converted);
            } catch (\Throwable $exception) {
                throw new \RuntimeException(\sprintf('%s:%d (seq %s): %s', $path, $lineNo, (string) ($record->seq ?? '?'), $exception->getMessage()), previous: $exception);
            }
        }

        return [$version, $length, hash_final($hash)];
    }

    private function decode(string $line, string $path, int $lineNo): \stdClass
    {
        try {
            $record = json_decode($line, flags: \JSON_THROW_ON_ERROR);
            if (!$record instanceof \stdClass) {
                throw new \UnexpectedValueException('Event line is not a JSON object.');
            }

            return $record;
        } catch (\Throwable $exception) {
            throw new \RuntimeException(\sprintf('%s:%d: %s', $path, $lineNo, $exception->getMessage()), previous: $exception);
        }
    }

    /** @return array{source_device: int, source_inode: int, version: int, complete: bool, source_size: int, source_hash: string, prefix_size: int, prefix_hash: string, target_identity: ?string, journal: array<string, string>}|null */
    private function receipt(string $path): ?array
    {
        if (!is_file($path) || is_link($path) || filesize($path) > 4096) {
            return null;
        }
        $record = $this->decode($this->filesystem->readFile($path), $path, 1);
        $targetIdentity = $record->target_identity ?? null;
        if (!\is_int($record->source_device ?? null) || !\is_int($record->source_inode ?? null) || 1 !== ($record->version ?? null) || !\is_bool($record->complete ?? null) || !\is_int($record->source_size ?? null) || !\is_int($record->prefix_size ?? null) || !\is_string($record->source_hash ?? null) || !\is_string($record->prefix_hash ?? null) || !($record->journal ?? null) instanceof \stdClass || $record->source_size < 0 || $record->prefix_size < 0 || (0 === $record->prefix_size ? !\is_string($targetIdentity) : null !== $targetIdentity)) {
            return null;
        }
        $journal = [];
        foreach (get_object_vars($record->journal) as $name => $hash) {
            if (!\is_string($hash)) {
                return null;
            }
            $journal[$name] = $hash;
        }

        return ['source_device' => $record->source_device, 'source_inode' => $record->source_inode, 'version' => 1, 'complete' => $record->complete, 'source_size' => $record->source_size, 'source_hash' => $record->source_hash, 'prefix_size' => $record->prefix_size, 'prefix_hash' => $record->prefix_hash, 'target_identity' => $targetIdentity, 'journal' => $journal];
    }

    /** @param array{source_device: int, source_inode: int, version: int, complete: bool, source_size: int, source_hash: string, prefix_size: int, prefix_hash: string, target_identity: ?string, journal: array<string, string>} $receipt */
    private function complete(string $path, string $receiptPath, array $receipt): void
    {
        if (!$this->matchesMigrated($path, $receipt) || !$this->matchesBackup($path.'.v1.bak', $receipt)) {
            throw new \RuntimeException('Cannot verify migrated log and backup: '.$path);
        }
        (new JsonlAppendJournal())->quarantineMigrationEvidence($path, $receipt['journal']);
        $receipt['complete'] = true;
        $this->writeReceipt($receiptPath, $receipt);
    }

    /** @param array{journal: array<string, string>, ...} $receipt */
    private function writeReceipt(string $path, array $receipt): void
    {
        $receipt['journal'] = (object) $receipt['journal'];
        $this->filesystem->dumpFile($path, json_encode($receipt, \JSON_THROW_ON_ERROR));
    }

    /** @param array{source_device: int, source_inode: int, source_size: int, source_hash: string, ...} $receipt */
    private function matchesBackup(string $path, array $receipt): bool
    {
        if (!$this->matches($path, $receipt['source_size'], $receipt['source_hash'], false)) {
            return false;
        }
        $identity = stat($path);

        return false !== $identity && $identity['dev'] === $receipt['source_device'] && $identity['ino'] === $receipt['source_inode'];
    }

    /** @param array{prefix_size: int, prefix_hash: string, target_identity: ?string, ...} $receipt */
    private function matchesMigrated(string $path, array $receipt): bool
    {
        if (!$this->matches($path, $receipt['prefix_size'], $receipt['prefix_hash'], true)) {
            return false;
        }
        if (0 !== $receipt['prefix_size']) {
            return true;
        }
        $identity = stat($path);

        return false !== $identity && $identity['dev'].':'.$identity['ino'] === $receipt['target_identity'];
    }

    private function matches(string $path, int $length, string $digest, bool $allowSuffix): bool
    {
        clearstatcache(true, $path);
        if (!is_file($path) || is_link($path) || ($allowSuffix ? filesize($path) < $length : filesize($path) !== $length)) {
            return false;
        }
        if (0 === $length) {
            return hash_equals($digest, hash('sha256', ''));
        }
        $stream = fopen($path, 'rb');
        if (false === $stream) {
            throw new \RuntimeException('Cannot verify '.$path);
        }
        try {
            $hash = hash_init('sha256');

            return $length === hash_update_stream($hash, $stream, $length) && hash_equals($digest, hash_final($hash));
        } finally {
            fclose($stream);
        }
    }
}
