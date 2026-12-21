<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Session;

use Ineersa\AgentCore\Domain\Coordination\DTO\VerifiedTransitionDTO;
use Symfony\Component\Filesystem\Filesystem;

/** Exact-byte storage append recovery. The SQLite decision belongs to the owner.
 * @phpstan-type Manifest array{version: int, identity: string, run_id: string, predecessor: int, sequences: non-empty-list<int>, offset: int, device: int, inode: int, boundary_length: int, boundary_hash: string, length: int, stage_hash: string}
 */
final readonly class JsonlAppendJournal
{
    private const int CHUNK_BYTES = 65536;
    private const int MAX_STAGED_BYTES = 33554432;
    private const int MAX_RECORD_BYTES = 16777216;

    public function __construct(private Filesystem $filesystem = new Filesystem())
    {
    }

    /** @param iterable<string> $records */
    public function append(string $path, iterable $records, string $runId, int $predecessor): void
    {
        if (is_file($this->manifestPath($path))) {
            throw new \RuntimeException('Canonical append requires reconciliation of the existing pending append.');
        }
        $this->filesystem->mkdir(\dirname($path));
        $archive = $this->open($path, 'c+b');
        $stage = $this->open($this->stagePath($path), 'wb');
        try {
            $stat = fstat($archive);
            if (false === $stat) {
                throw new \RuntimeException('Cannot inspect canonical archive.');
            }
            $length = 0;
            $sequences = [];
            $previousSequence = $predecessor;
            foreach ($records as $record) {
                $bytes = \strlen($record);
                if ($bytes > self::MAX_RECORD_BYTES || $length + $bytes > self::MAX_STAGED_BYTES) {
                    throw new \RuntimeException('Canonical append exceeds the staging byte limit.');
                }
                $this->writeAll($stage, $record);
                $length += $bytes;
                $decoded = json_decode($record, true, 512, \JSON_THROW_ON_ERROR);
                if (!\is_array($decoded) || !\is_int($decoded['seq'] ?? null) || $decoded['seq'] <= $previousSequence) {
                    throw new \RuntimeException('Staged event has no allocated sequence.');
                }
                $sequences[] = $decoded['seq'];
                $previousSequence = $decoded['seq'];
                unset($decoded);
            }
            if (!fflush($stage)) {
                throw new \RuntimeException('Cannot flush staged canonical bytes.');
            }
            if ([] === $sequences) {
                throw new \InvalidArgumentException('Only non-empty canonical batches require staging.');
            }
            $boundaryLength = min(self::CHUNK_BYTES, $stat['size']);
            $boundary = $this->readAt($archive, $stat['size'] - $boundaryLength, $boundaryLength);
            $manifest = [
                'version' => 2,
                'run_id' => $runId,
                'predecessor' => $predecessor,
                'sequences' => $sequences,
                'offset' => $stat['size'],
                'device' => $stat['dev'],
                'inode' => $stat['ino'],
                'boundary_length' => $boundaryLength,
                'boundary_hash' => hash('sha256', $boundary),
                'length' => $length,
                'stage_hash' => hash_file('sha256', $this->stagePath($path)),
            ];
            // The same digest is committed with the SQL changes. Check the manifest
            // itself before deciding that a different identity means rollback.
            $manifest['identity'] = hash('sha256', json_encode($manifest, \JSON_THROW_ON_ERROR));
            $this->filesystem->dumpFile($this->manifestPath($path), json_encode($manifest, \JSON_THROW_ON_ERROR));
        } finally {
            fclose($stage);
            fclose($archive);
        }
    }

    public function verifiedPending(string $path): ?VerifiedTransitionDTO
    {
        $manifest = $this->manifest($path);
        if (null === $manifest) {
            return null;
        }

        return new VerifiedTransitionDTO($manifest['identity'], $manifest['run_id'], $manifest['sequences'], $manifest['predecessor']);
    }

    /**
     * Exact staged JSONL records for a verified pending transition.
     *
     * @return list<string>
     */
    public function verifiedStagedRecords(string $path, string $identity): array
    {
        $manifest = $this->matchingManifest($path, $identity);
        $this->checkBytes($path, $manifest, false);
        $contents = file_get_contents($this->stagePath($path));
        if (false === $contents || \strlen($contents) !== $manifest['length'] || hash('sha256', $contents) !== $manifest['stage_hash']) {
            throw new \RuntimeException('Staged canonical bytes are corrupt.');
        }
        if ('' === $contents) {
            return [];
        }

        $records = [];
        $offset = 0;
        $length = \strlen($contents);
        while ($offset < $length) {
            $end = strpos($contents, "\n", $offset);
            if (false === $end) {
                throw new \RuntimeException('Staged canonical records are incomplete.');
            }
            $records[] = substr($contents, $offset, $end - $offset + 1);
            $offset = $end + 1;
        }

        return $records;
    }

    public function assertVerified(string $path, string $identity): void
    {
        $this->checkBytes($path, $this->matchingManifest($path, $identity), false);
    }

    public function finalizeVerified(string $path, string $identity, bool $committed): void
    {
        $this->checkBytes($path, $this->matchingManifest($path, $identity), $committed, !$committed);
        // Removing the manifest publishes the complete suffix. A crash after this
        // point leaves at most an unreferenced stage, overwritten on next prepare.
        $this->filesystem->remove($this->manifestPath($path));
        $this->filesystem->remove($this->stagePath($path));
    }

    public function assertReady(string $path): void
    {
        if (null !== $this->manifest($path)) {
            throw new \RuntimeException('Owner transition requires coordination recovery; prepared evidence was retained.');
        }
    }

    public function readableOffset(string $path, int $physicalSize): int
    {
        $manifest = $this->manifest($path);
        if (null === $manifest) {
            return $physicalSize;
        }
        clearstatcache(true, $path);
        $stat = stat($path);
        if (false === $stat || $stat['dev'] !== $manifest['device'] || $stat['ino'] !== $manifest['inode']) {
            throw new \RuntimeException('Canonical archive identity changed while an append was pending.');
        }
        if ($physicalSize < $manifest['offset'] || $physicalSize > $manifest['offset'] + $manifest['length']) {
            throw new \RuntimeException('Canonical archive size is inconsistent with its pending append.');
        }

        return $manifest['offset'];
    }

    /** @param Manifest $manifest */
    private function checkBytes(string $path, array $manifest, bool $append, bool $discard = false): void
    {
        $archive = $this->open($path, 'r+b');
        $stage = null;
        try {
            $stat = fstat($archive);
            if (false === $stat || $stat['dev'] !== $manifest['device'] || $stat['ino'] !== $manifest['inode']
                || $stat['size'] < $manifest['offset'] || $stat['size'] > $manifest['offset'] + $manifest['length']) {
                throw new \RuntimeException('Canonical append predecessor or tail is inconsistent.');
            }
            $boundary = $this->readAt($archive, $manifest['offset'] - $manifest['boundary_length'], $manifest['boundary_length']);
            if (hash('sha256', $boundary) !== $manifest['boundary_hash']) {
                throw new \RuntimeException('Canonical append predecessor boundary changed.');
            }
            $present = $stat['size'] - $manifest['offset'];
            if ($discard) {
                if (0 !== $present) {
                    throw new \RuntimeException('Cannot discard a transition with physical archive bytes.');
                }

                // A rolled-back decision needs no staged bytes to retry the input.
                return;
            }
            if (!is_file($this->stagePath($path)) || hash_file('sha256', $this->stagePath($path)) !== $manifest['stage_hash']) {
                throw new \RuntimeException('Staged canonical bytes are missing or corrupt.');
            }
            $stage = $this->open($this->stagePath($path), 'rb');
            $stagedStat = fstat($stage);
            if (false === $stagedStat || $stagedStat['size'] !== $manifest['length']) {
                throw new \RuntimeException('Staged canonical bytes have inconsistent length.');
            }
            for ($position = 0; $position < $present; $position += self::CHUNK_BYTES) {
                $bytes = min(self::CHUNK_BYTES, $present - $position);
                if ($this->readAt($archive, $manifest['offset'] + $position, $bytes) !== $this->readAt($stage, $position, $bytes)) {
                    throw new \RuntimeException('Canonical append suffix does not match prepared bytes.');
                }
            }
            if (!$append) {
                return;
            }
            $this->seek($archive, $manifest['offset'] + $present);
            for ($position = $present; $position < $manifest['length']; $position += self::CHUNK_BYTES) {
                $this->writeAll($archive, $this->readAt($stage, $position, min(self::CHUNK_BYTES, $manifest['length'] - $position)));
            }
            if (!fflush($archive)) {
                throw new \RuntimeException('Cannot flush canonical append.');
            }
        } finally {
            if (null !== $stage) {
                fclose($stage);
            }
            fclose($archive);
        }
    }

    /** @return Manifest */
    private function matchingManifest(string $path, string $identity): array
    {
        $manifest = $this->manifest($path);
        if (null === $manifest || $manifest['identity'] !== $identity) {
            throw new \RuntimeException('Prepared transition identity changed before finalization.');
        }

        return $manifest;
    }

    /** @return Manifest|null */
    private function manifest(string $path): ?array
    {
        $file = $this->manifestPath($path);
        if (!is_file($file)) {
            return null;
        }
        $size = filesize($file);
        if (false === $size || $size > self::MAX_STAGED_BYTES) {
            throw new \RuntimeException('Invalid canonical append manifest size.');
        }
        $contents = file_get_contents($file);
        if (false === $contents) {
            throw new \RuntimeException('Cannot read canonical append manifest.');
        }
        $data = json_decode($contents, true, 16, \JSON_THROW_ON_ERROR);
        if (!\is_array($data) || 2 !== ($data['version'] ?? null)) {
            throw new \RuntimeException('Invalid canonical append manifest.');
        }
        $identity = $data['identity'] ?? null;
        unset($data['identity']);
        if ($identity !== hash('sha256', json_encode($data, \JSON_THROW_ON_ERROR))) {
            throw new \RuntimeException('Prepared transition identity changed.');
        }
        $data['identity'] = $identity;
        if (!\is_string($data['run_id'] ?? null) || '' === $data['run_id'] || !\is_array($data['sequences'] ?? null) || [] === $data['sequences']) {
            throw new \RuntimeException('Invalid canonical transition identity.');
        }
        foreach (['predecessor', 'offset', 'device', 'inode', 'boundary_length', 'length'] as $field) {
            if (!\is_int($data[$field] ?? null) || $data[$field] < 0) {
                throw new \RuntimeException('Invalid canonical append manifest scalar.');
            }
        }
        if ($data['length'] > self::MAX_STAGED_BYTES || $data['boundary_length'] > self::CHUNK_BYTES || $data['boundary_length'] > $data['offset']) {
            throw new \RuntimeException('Invalid canonical append manifest bounds.');
        }
        foreach (['boundary_hash', 'stage_hash'] as $field) {
            if (!\is_string($data[$field] ?? null) || 1 !== preg_match('/^[a-f0-9]{64}$/D', $data[$field])) {
                throw new \RuntimeException('Invalid canonical append manifest digest.');
            }
        }

        /* @var Manifest $data */
        return $data;
    }

    private function manifestPath(string $path): string
    {
        return $path.'.append.pending.json';
    }

    private function stagePath(string $path): string
    {
        return $path.'.append.staged';
    }

    /** @return resource */
    private function open(string $path, string $mode)
    {
        $handle = fopen($path, $mode);
        if (false === $handle) {
            throw new \RuntimeException('Cannot open canonical append file.');
        }

        return $handle;
    }

    /** @param resource $handle */
    private function seek($handle, int $position): void
    {
        if (0 !== fseek($handle, $position)) {
            throw new \RuntimeException('Cannot seek canonical append file.');
        }
    }

    /** @param resource $handle */
    private function readAt($handle, int $position, int $length): string
    {
        $this->seek($handle, $position);
        $data = '';
        while (\strlen($data) < $length) {
            $chunk = fread($handle, $length - \strlen($data));
            if (false === $chunk || '' === $chunk) {
                throw new \RuntimeException('Cannot read expected canonical append bytes.');
            }
            $data .= $chunk;
        }

        return $data;
    }

    /** @param resource $handle */
    private function writeAll($handle, string $bytes): void
    {
        $position = 0;
        while ($position < \strlen($bytes)) {
            $written = fwrite($handle, substr($bytes, $position, self::CHUNK_BYTES));
            if (false === $written || 0 === $written) {
                throw new \RuntimeException('Cannot write prepared canonical bytes.');
            }
            $position += $written;
        }
    }
}
