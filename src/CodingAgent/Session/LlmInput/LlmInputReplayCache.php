<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Session\LlmInput;

use Ineersa\CodingAgent\Session\LlmInput\DTO\LlmInputReplayCacheEntryDTO;

/**
 * Process-local, byte-bounded reuse of verified replay cursors, one per run.
 *
 * Entries are never mutated after publication: checkout hands out a copy, so
 * Fibers resolving the same run concurrently advance private cursors. Only a
 * fully replayed and digest-verified cut is published, and publication never
 * replaces a later cut of the same archive. Fibers switch only at suspension
 * points, so each check-and-set here runs without interleaving.
 */
final class LlmInputReplayCache
{
    /** @var array<string, LlmInputReplayCacheEntryDTO> least recently used first */
    private array $entries = [];

    public function __construct(
        private readonly int $maxBytes,
        private readonly int $maxEntries,
        private readonly int $maxEntryBytes,
    ) {
    }

    /**
     * A private copy of the run's cached cut when it belongs to this archive
     * and lies before the requested cut. The same cut is never reused: nothing
     * new would be read, so an archive changed in place would go unnoticed.
     */
    public function checkout(string $runId, int $device, int $inode, int $endOffset): ?LlmInputReplayCacheEntryDTO
    {
        $entry = $this->entries[$runId] ?? null;
        if (null === $entry || $entry->device !== $device || $entry->inode !== $inode || $entry->endOffset >= $endOffset) {
            return null;
        }
        unset($this->entries[$runId]);
        $this->entries[$runId] = $entry;

        return new LlmInputReplayCacheEntryDTO($entry->device, $entry->inode, $entry->endOffset, $entry->lastRecordOffset, $entry->startSeq, clone $entry->cursor, $entry->estimatedBytes);
    }

    /**
     * Stores a verified cut. The caller must not advance the published cursor.
     * An oversized entry bypasses the cache; an older cut of the same archive
     * never replaces a later one.
     */
    public function publish(string $runId, LlmInputReplayCacheEntryDTO $entry): bool
    {
        if ($entry->estimatedBytes > $this->maxEntryBytes) {
            return false;
        }
        $current = $this->entries[$runId] ?? null;
        if (null !== $current && $current->device === $entry->device && $current->inode === $entry->inode && $current->endOffset >= $entry->endOffset) {
            return false;
        }
        unset($this->entries[$runId]);
        $this->entries[$runId] = $entry;
        while (\count($this->entries) > $this->maxEntries || array_sum(array_map(static fn (LlmInputReplayCacheEntryDTO $cached): int => $cached->estimatedBytes, $this->entries)) > $this->maxBytes) {
            // Run ids may be numeric strings, so evict by key rather than reindexing.
            unset($this->entries[array_key_first($this->entries)]);
        }

        return true;
    }

    public function estimatedBytes(): int
    {
        return array_sum(array_map(static fn (LlmInputReplayCacheEntryDTO $entry): int => $entry->estimatedBytes, $this->entries));
    }
}
