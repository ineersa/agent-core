<?php

declare(strict_types=1);

namespace Ineersa\Tui\Completion;

use Ineersa\CodingAgent\CLI\DTO\FileMentionIndexEntryDTO;
use Ineersa\CodingAgent\CLI\FileMentionIndexBuilder;

/**
 * In-memory reader for the file mention completion index.
 *
 * Loads a JSONL index file produced by
 * {@see FileMentionIndexBuilder},
 * caches the parsed entries in memory, and reloads automatically when
 * the index is replaced or its modification time changes.
 *
 * Missing or unreadable index files are treated as empty — the caller
 * never receives an exception from index access.  This is intentional
 * local degradation: completion silently returns no suggestions until
 * {@see FileMentionIndexBuilder::refreshScheduled()}
 * (scheduler) produces an index.  When the index file exists and can be
 * read but every line within it is invalid JSON, the loaded index becomes
 * empty (no previous cache is retained).  The previous in-memory
 * entries are preserved only when the file cannot be read at all
 * (missing, unreadable, or file() returns false).
 *
 * Invalid JSON lines within a valid index file are skipped with
 * a best-effort approach — the line is dropped and the remaining
 * entries are preserved.
 */
final class FileMentionIndexReader
{
    /** @var list<FileMentionIndexEntryDTO> */
    private array $entries = [];

    /** @var array{int, int}|null */
    private ?array $loadedIdentity = null;

    /** @var list<string> */
    private array $pathsLower = [];

    /** @var list<string> */
    private array $basenamesLower = [];

    public function __construct(
        private readonly string $indexPath,
        private readonly bool $enabled = true,
    ) {
    }

    public static function fromBuilder(string $indexPath, FileMentionIndexBuilder $builder): self
    {
        // Resolve once, never spawn Git on each keystroke.
        return new self($indexPath, $builder->isAutomaticIndexEnabled());
    }

    /**
     * All indexed entries, reloaded from disk if the index file
     * has changed since the last load.
     *
     * @return list<FileMentionIndexEntryDTO>
     */
    public function getEntries(): array
    {
        $this->ensureLoaded();

        return $this->entries;
    }

    /**
     * Flat list of lowercased paths for cheap substring/prefix
     * matching in providers.
     *
     * Index position matches {@see getEntries()}.
     *
     * @return list<string>
     */
    public function getPathsLower(): array
    {
        $this->ensureLoaded();

        return $this->pathsLower;
    }

    /**
     * Flat list of lowercased basenames for cheap matching.
     *
     * Index position matches {@see getEntries()}.
     *
     * @return list<string>
     */
    public function getBasenamesLower(): array
    {
        $this->ensureLoaded();

        return $this->basenamesLower;
    }

    // ─── Internal ──────────────────────────────────────────────────

    private function ensureLoaded(): void
    {
        if (!$this->enabled) {
            return;
        }

        // Atomic replacements can share a second-resolution mtime. An unchanged
        // scheduled scan no longer republishes the index to correct a missed change.
        clearstatcache(true, $this->indexPath);
        $stat = @stat($this->indexPath);
        if (false === $stat || !is_file($this->indexPath)) {
            $this->loadedIdentity = null;

            return;
        }
        $identity = [$stat['ino'], $stat['mtime']];
        if ($identity === $this->loadedIdentity || !is_readable($this->indexPath)) {
            return;
        }

        $lines = file($this->indexPath, \FILE_IGNORE_NEW_LINES | \FILE_SKIP_EMPTY_LINES);
        if (false === $lines) {
            // Could not read file — keep previous data if any.
            return;
        }
        $this->loadedIdentity = $identity;

        $entries = [];
        foreach ($lines as $line) {
            try {
                $decoded = json_decode($line, true, 512, \JSON_THROW_ON_ERROR);

                if (!\is_array($decoded) || !isset($decoded['path']) || !\is_string($decoded['path'])) {
                    continue;
                }

                $entries[] = new FileMentionIndexEntryDTO(
                    path: $decoded['path'],
                    isDirectory: (bool) ($decoded['dir'] ?? false),
                );
            } catch (\JsonException) {
                // Invalid JSON line — skip, preserving surrounding entries.
                continue;
            }
        }

        $this->entries = $entries;

        // Build lookup structures
        $this->pathsLower = [];
        $this->basenamesLower = [];

        foreach ($entries as $entry) {
            $this->pathsLower[] = mb_strtolower($entry->path);
            $this->basenamesLower[] = mb_strtolower(basename($entry->path));
        }
    }
}
