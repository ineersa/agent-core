<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Agent\Artifact;

use Ineersa\CodingAgent\Session\SessionAgentArtifactPathResolver;
use Ineersa\CodingAgent\Utility\AtomicFileWriter;
use Ineersa\CodingAgent\Utility\AtomicFileWriterException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Component\Uid\UuidV7;
use Symfony\Component\Validator\Validator\ValidatorInterface;

use function Amp\delay;

/**
 * File-backed parent-scoped agent artifact registry.
 *
 * Stores a registry.json and per-child metadata.json under:
 *
 *   .hatfield/sessions/<parentRunId>/artifacts/agents/
 *     registry.json           — canonical entry list
 *     <artifactId>/
 *       metadata.json         — per-child identity/status/timestamps
 *       events.jsonl          — canonical RunEvent stream (AgentChildRunEventStore)
 *       handoffs/
 *         index.json          — immutable handoff entries (id, created_at, status, summary, path)
 *         <uuid>.md           — one handoff body per finalize (append-only)
 *
 * All registry mutations are protected by a per-parent-session lock
 * (hatfield-agent-artifacts-<parentRunId>).  Per-file atomic writes use
 * temp-file + rename where possible; at minimum the Symfony lock guards
 * the write.
 *
 * Path resolution and validation are delegated to
 * {@see SessionAgentArtifactPathResolver}.  Serialization/deserialization
 * of entries and registry uses Symfony Serializer.
 *
 * No DB row is created for child runs — the registry is entirely
 * file-backed and disposable with the parent session directory.
 */
final class AgentArtifactRegistry
{
    private const SCHEMA_VERSION = 1;

    private ?string $childIdsParent = null;
    /** @var resource|null */
    private mixed $childIdsHandle = null;
    /** @var list<int> */
    private array $childIdsIdentity = [];
    /** @var list<string> */
    private array $childIds = [];
    /** @var list<string> */
    private array $childArtifactIds = [];

    public function __construct(
        private readonly SessionAgentArtifactPathResolver $pathResolver,
        private readonly NormalizerInterface&DenormalizerInterface $serializer,
        private readonly ValidatorInterface $validator,
        private readonly LockFactory $lockFactory,
        private readonly AgentIdFactory $agentIds = new AgentIdFactory(),
    ) {
    }

    /**
     * Create a new agent artifact entry, its directory, metadata file,
     * and empty handoffs/ index.
     *
     * Adds the entry to the registry.  The artifact starts in Pending
     * status; caller should transition to Running when the child run
     * actually begins.
     *
     * @param string $parentRunId parent session run ID
     * @param string $artifactId  Unique artifact identifier within the
     *                            parent session.  Must be a simple
     *                            filename-safe string.
     * @param string $agentRunId  agentCore run ID assigned to the child run
     * @param string $agentName   Agent definition name (e.g. "scout").
     *
     * @return AgentArtifactEntryDTO the newly created entry
     *
     * @throws \InvalidArgumentException when any ID contains path separators
     *                                   or traversal components
     * @throws \RuntimeException         when the artifact ID already exists
     */
    public function create(
        string $parentRunId,
        string $artifactId,
        string $agentRunId,
        string $agentName,
    ): AgentArtifactEntryDTO {
        $this->pathResolver->validatePathComponent($parentRunId, 'parentRunId');
        $this->pathResolver->validatePathComponent($artifactId, 'artifactId');
        $this->pathResolver->validatePathComponent($agentRunId, 'agentRunId');

        $lock = $this->lockFactory->createLock("hatfield-agent-artifacts-{$parentRunId}");
        while (!$lock->acquire()) {
            delay(0.02);
        }

        try {
            $entries = $this->loadRegistry($parentRunId);

            // Reject duplicate artifact IDs within the same parent scope.
            foreach ($entries as $existing) {
                if ($existing->artifactId === $artifactId) {
                    throw new \RuntimeException(\sprintf('Agent artifact "%s" already exists for parent run "%s".', $artifactId, $parentRunId));
                }
            }

            $this->assertAgentIdAvailable($parentRunId, $entries);
            $entry = $this->buildPendingEntry($parentRunId, $artifactId, $agentRunId, $agentName);
            $entries[] = $entry;
            $this->persistPendingEntry($parentRunId, $artifactId, $entry, $entries);
            $this->bindArtifactToCurrentParentLifetime($parentRunId, $artifactId);

            return $entry;
        } finally {
            $lock->release();
        }
    }

    /**
     * Idempotently reserve an artifact for an exact immutable child identity.
     *
     * When the artifact already exists with the same agentRunId and agentName,
     * returns the existing entry without mutating status (Pending, Running, or terminal).
     * Conflicting identity fields throw so retries cannot create a second child.
     */
    public function ensureReserved(
        string $parentRunId,
        string $artifactId,
        string $agentRunId,
        string $agentName,
    ): AgentArtifactEntryDTO {
        $this->pathResolver->validatePathComponent($parentRunId, 'parentRunId');
        $this->pathResolver->validatePathComponent($artifactId, 'artifactId');
        $this->pathResolver->validatePathComponent($agentRunId, 'agentRunId');

        $lock = $this->lockFactory->createLock("hatfield-agent-artifacts-{$parentRunId}");
        while (!$lock->acquire()) {
            delay(0.02);
        }

        try {
            $entries = $this->loadRegistry($parentRunId);

            foreach ($entries as $existing) {
                if ($existing->artifactId !== $artifactId) {
                    continue;
                }

                if ($existing->agentRunId !== $agentRunId
                    || $existing->agentName !== $agentName) {
                    throw new \RuntimeException(\sprintf('Agent artifact "%s" already exists for parent run "%s" with conflicting identity (agentRunId/agentName).', $artifactId, $parentRunId));
                }

                return $existing;
            }

            $this->assertAgentIdAvailable($parentRunId, $entries);
            $entry = $this->buildPendingEntry($parentRunId, $artifactId, $agentRunId, $agentName);
            $entries[] = $entry;
            $this->persistPendingEntry($parentRunId, $artifactId, $entry, $entries);
            $this->bindArtifactToCurrentParentLifetime($parentRunId, $artifactId);

            return $entry;
        } finally {
            $lock->release();
        }
    }

    /**
     * Update an existing artifact entry.
     *
     * Only the status, timestamps, summary, and error/clarification
     * fields are mutable — identity fields (artifactId, parentRunId,
     * agentRunId, agentName, paths, createdAt) are preserved from the
     * existing entry.
     *
     * Sentinels: nullable parameters use null as "leave existing field
     * unchanged".  This means a lifecycle field (e.g., summary) cannot
     * be cleared back to null after it has been set.  This matches the
     * write-once-forward lifecycle model.
     *
     * The registry and metadata file are kept in sync. If the artifact ID is
     * not found, the registry is unchanged and the method returns null.
     * An optional handoff is committed under the same lock. Repeated source IDs
     * retain their completion time without appending another handoff.
     * A new source ID starts a new outcome; replaying an older
     * source leaves a running/resumed artifact unchanged.
     *
     * @return AgentArtifactEntryDTO|null the updated entry, or null when
     *                                    the artifact is not found
     */
    public function update(
        string $parentRunId,
        string $artifactId,
        ?AgentArtifactStatusEnum $status = null,
        ?\DateTimeImmutable $startedAt = null,    // sentinel: null = no change
        ?\DateTimeImmutable $completedAt = null,  // sentinel: null = no change
        ?string $summary = null,                   // sentinel: null = no change
        ?string $failureReason = null,             // sentinel: null = no change
        ?string $needsClarification = null,        // sentinel: null = no change
        ?string $handoffContent = null,
        ?string $handoffId = null,
    ): ?AgentArtifactEntryDTO {
        $this->pathResolver->validatePathComponent($parentRunId, 'parentRunId');
        $this->pathResolver->validatePathComponent($artifactId, 'artifactId');

        $lock = $this->lockFactory->createLock("hatfield-agent-artifacts-{$parentRunId}");
        while (!$lock->acquire()) {
            delay(0.02);
        }

        try {
            $entries = $this->loadRegistry($parentRunId);
            $updated = null;

            foreach ($entries as $i => $entry) {
                if ($entry->artifactId !== $artifactId) {
                    continue;
                }

                $publicationSequence = $entry->terminalPublicationSequence;
                if (null !== $handoffContent) {
                    // Stage the exact immutable source before publishing resumable status.
                    $publicationSequence = $this->appendImmutableHandoff(
                        $parentRunId, $artifactId, $handoffContent, $status, $summary, $handoffId,
                    );
                    if (null !== $handoffId && $publicationSequence > 0
                        && $publicationSequence <= $entry->terminalPublicationSequence) {
                        // Resume preserves this watermark. Replaying an older publication
                        // must not restore its terminal status over a newer attempt.
                        // Repair sidecars from the current entry, not the replayed outcome.
                        if (!$this->metadataMatches($parentRunId, $entry)) {
                            $this->writeMetadata($parentRunId, $entry);
                        }

                        return $entry;
                    }
                }

                $updated = new AgentArtifactEntryDTO(
                    artifactId: $entry->artifactId,
                    parentRunId: $entry->parentRunId,
                    agentRunId: $entry->agentRunId,
                    agentName: $entry->agentName,
                    status: $status ?? $entry->status,
                    paths: $entry->paths,
                    createdAt: $entry->createdAt,
                    startedAt: $startedAt ?? $entry->startedAt,
                    completedAt: $completedAt ?? $entry->completedAt,
                    summary: $summary ?? $entry->summary,
                    failureReason: $failureReason ?? $entry->failureReason,
                    needsClarification: $needsClarification ?? $entry->needsClarification,
                    terminalPublicationSequence: $publicationSequence,
                );

                $entries[$i] = $updated;

                // Registry status is the resume admission boundary. Publish it last:
                // a crash beforehand leaves a staged handoff that retry can finish.
                if (!$this->metadataMatches($parentRunId, $updated)) {
                    $this->writeMetadata($parentRunId, $updated);
                }
                if (null === $handoffId || $this->normalizeEntry($updated) !== $this->normalizeEntry($entry)) {
                    $this->writeRegistry($parentRunId, $entries);
                }

                break;
            }

            if (null === $updated) {
                if (null !== $handoffContent) {
                    $this->appendImmutableHandoff($parentRunId, $artifactId, $handoffContent, $status, $summary, $handoffId);
                }

                return null;
            }

            return $updated;
        } finally {
            $lock->release();
        }
    }

    /**
     * Atomically promote Pending/NeedsClarification to Running under the parent artifact lock.
     *
     * Running and terminal statuses are left unchanged so a concurrent terminal write cannot be
     * regressed by a later forward-only promotion.
     */
    public function promoteToRunningForwardOnly(
        string $parentRunId,
        string $artifactId,
        \DateTimeImmutable $startedAt,
    ): ?AgentArtifactEntryDTO {
        $this->pathResolver->validatePathComponent($parentRunId, 'parentRunId');
        $this->pathResolver->validatePathComponent($artifactId, 'artifactId');

        $lock = $this->lockFactory->createLock("hatfield-agent-artifacts-{$parentRunId}");
        while (!$lock->acquire()) {
            delay(0.02);
        }

        try {
            $entries = $this->loadRegistry($parentRunId);
            $updated = null;

            foreach ($entries as $i => $entry) {
                if ($entry->artifactId !== $artifactId) {
                    continue;
                }

                if (\in_array($entry->status, [
                    AgentArtifactStatusEnum::Completed,
                    AgentArtifactStatusEnum::Failed,
                    AgentArtifactStatusEnum::Cancelled,
                ], true)) {
                    return $entry;
                }

                if (AgentArtifactStatusEnum::Running === $entry->status) {
                    return $entry;
                }

                if (!\in_array($entry->status, [
                    AgentArtifactStatusEnum::Pending,
                    AgentArtifactStatusEnum::NeedsClarification,
                ], true)) {
                    return $entry;
                }

                $updated = new AgentArtifactEntryDTO(
                    artifactId: $entry->artifactId,
                    parentRunId: $entry->parentRunId,
                    agentRunId: $entry->agentRunId,
                    agentName: $entry->agentName,
                    status: AgentArtifactStatusEnum::Running,
                    paths: $entry->paths,
                    createdAt: $entry->createdAt,
                    startedAt: $startedAt,
                    completedAt: $entry->completedAt,
                    summary: $entry->summary,
                    failureReason: $entry->failureReason,
                    needsClarification: $entry->needsClarification,
                    terminalPublicationSequence: $entry->terminalPublicationSequence,
                );

                $entries[$i] = $updated;

                break;
            }

            if (null === $updated) {
                return null;
            }

            $this->writeRegistry($parentRunId, $entries);
            $this->writeMetadata($parentRunId, $updated);

            return $updated;
        } finally {
            $lock->release();
        }
    }

    /**
     * Look up a single artifact entry by artifact ID within a parent scope.
     */
    public function get(string $parentRunId, string $artifactId): ?AgentArtifactEntryDTO
    {
        $this->pathResolver->validatePathComponent($parentRunId, 'parentRunId');
        $this->pathResolver->validatePathComponent($artifactId, 'artifactId');

        foreach ($this->list($parentRunId) as $entry) {
            if ($entry->artifactId === $artifactId) {
                return $entry;
            }
        }

        return null;
    }

    /**
     * Look up a single artifact entry by agent run ID within a parent scope.
     *
     * The agentRunId is the AgentCore child run ID embedded in
     * child events and state.  Returns null when no matching entry exists.
     */
    public function findByAgentRunId(string $parentRunId, string $agentRunId): ?AgentArtifactEntryDTO
    {
        $this->pathResolver->validatePathComponent($parentRunId, 'parentRunId');
        $this->pathResolver->validatePathComponent($agentRunId, 'agentRunId');

        foreach ($this->list($parentRunId) as $entry) {
            if ($entry->agentRunId === $agentRunId) {
                return $entry;
            }
        }

        return null;
    }

    /**
     * Resolve a model-facing agent_id among this parent's own children only.
     *
     * Returns null for a malformed handle or one this parent never assigned.
     */
    public function findByAgentId(string $parentRunId, string $agentId): ?AgentArtifactEntryDTO
    {
        if (1 !== preg_match(AgentIdFactory::PATTERN, $agentId)) {
            return null;
        }

        return $this->indexByAgentId($parentRunId)[$agentId] ?? null;
    }

    /**
     * agent_id of one child, or null before its reservation.
     */
    public function agentIdOf(string $parentRunId, string $artifactId): ?string
    {
        return $this->agentIds($parentRunId)[$artifactId] ?? null;
    }

    /** The agent_id of this parent's child run, from the same identity snapshot. */
    public function agentIdOfRun(string $parentRunId, string $childRunId): ?string
    {
        $position = array_search($childRunId, $this->childRunIds($parentRunId), true);

        return false === $position ? null : $this->agentIds->forPosition($parentRunId, $position);
    }

    /**
     * One read of this parent's children, keyed by agent_id, for repeated lookups.
     *
     * @return array<string, AgentArtifactEntryDTO>
     */
    public function indexByAgentId(string $parentRunId): array
    {
        return $this->agentIds->index($parentRunId, $this->list($parentRunId));
    }

    /**
     * agent_id of every child of one parent, keyed by artifact ID.
     *
     * Served from the same snapshot as {@see childRunIds()}, so an unchanged
     * registry is not hydrated again.
     *
     * @return array<string, string>
     */
    public function agentIds(string $parentRunId): array
    {
        $this->childRunIds($parentRunId);
        $agentIds = [];
        foreach ($this->childArtifactIds as $position => $artifactId) {
            $agentIds[$artifactId] = $this->agentIds->forPosition($parentRunId, $position);
        }

        return $agentIds;
    }

    /**
     * @return list<AgentArtifactEntryDTO>
     */
    public function list(string $parentRunId): array
    {
        $this->pathResolver->validatePathComponent($parentRunId, 'parentRunId');

        $lock = $this->lockFactory->createLock("hatfield-agent-artifacts-{$parentRunId}");
        while (!$lock->acquire()) {
            delay(0.02);
        }

        try {
            return $this->loadRegistry($parentRunId);
        } finally {
            $lock->release();
        }
    }

    /** @return list<string> */
    public function childRunIds(string $parentRunId): array
    {
        $this->pathResolver->validatePathComponent($parentRunId, 'parentRunId');
        if ($this->childIdsParent !== $parentRunId) {
            $this->clearChildIdsSnapshot();
        }
        $lock = $this->lockFactory->createLock("hatfield-agent-artifacts-{$parentRunId}");
        try {
            while (!$lock->acquire(false)) {
                delay(0.02);
            }
            $path = $this->pathResolver->registryPath($parentRunId);
            clearstatcache(true, $path);
            if (!is_file($path)) {
                $this->clearChildIdsSnapshot();

                return [];
            }
            $stat = @stat($path);
            if (false === $stat || !is_readable($path)) {
                $this->clearChildIdsSnapshot();
                throw new \RuntimeException(\sprintf('Registry.json for parent run "%s" exists but is not readable.', $parentRunId));
            }
            if ($this->childIdsParent === $parentRunId && $this->childIdsIdentity === $this->fileIdentity($stat)) {
                return $this->childIds;
            }
            $this->clearChildIdsSnapshot();
            $handle = @fopen($path, 'rb');
            if (false === $handle) {
                throw new \RuntimeException(\sprintf('Registry.json for parent run "%s" exists but is not readable.', $parentRunId));
            }
            try {
                // Read and stamp the same opened snapshot. Keeping it open pins
                // its inode, so same-second atomic replacement cannot look equal
                // through inode reuse. Only one parent's scalar IDs are retained.
                $stat = fstat($handle);
                $json = stream_get_contents($handle);
                if (false === $stat || false === $json) {
                    throw new \RuntimeException('Cannot read agent registry snapshot.');
                }
                $entries = $this->decodeRegistry($json, $parentRunId);
                $this->childIdsParent = $parentRunId;
                $this->childIdsIdentity = $this->fileIdentity($stat);
                $this->childIds = array_map(static fn (AgentArtifactEntryDTO $entry): string => $entry->agentRunId, $entries);
                $this->childArtifactIds = array_map(static fn (AgentArtifactEntryDTO $entry): string => $entry->artifactId, $entries);
                $this->childIdsHandle = $handle;
            } finally {
                if ($this->childIdsHandle !== $handle) {
                    fclose($handle);
                }
            }

            return $this->childIds;
        } finally {
            $lock->release();
        }
    }

    // ── Public file writers ─────────────────────────────────────────────

    /**
     * Read the latest immutable handoff body for an artifact.
     *
     * Latest is the index entry with the greatest created_at, with id as a
     * stable tie-break. Returns an empty string when no handoffs exist yet.
     *
     * @throws \InvalidArgumentException when IDs contain path separators
     * @throws \RuntimeException         when the latest handoff file is unreadable
     */
    public function readHandoff(string $parentRunId, string $artifactId): string
    {
        $this->pathResolver->validatePathComponent($parentRunId, 'parentRunId');
        $this->pathResolver->validatePathComponent($artifactId, 'artifactId');

        $latest = $this->latestHandoffEntry($parentRunId, $artifactId);
        if (null === $latest) {
            return '';
        }

        return $this->readHandoffFile($parentRunId, $artifactId, $latest['id']);
    }

    /**
     * Starts a new parent invocation lifetime without touching persistent artifacts.
     *
     * New artifacts are bound to this lifetime; cancellation and steering accept
     * only matching bindings, while agent_resume and agent_retrieve reach every
     * artifact of the same parent. A continuation that agent_resume starts here is
     * bound on start (see bindToCurrentParentLifetime); other children keep theirs.
     */
    public function beginParentLifetime(string $parentRunId): void
    {
        $this->pathResolver->validatePathComponent($parentRunId, 'parentRunId');
        $lock = $this->lockFactory->createLock("hatfield-agent-artifacts-{$parentRunId}");
        while (!$lock->acquire()) {
            delay(0.02);
        }

        try {
            $lifetime = $this->readParentLifetimes($parentRunId);
            $lifetime['current_id'] = UuidV7::v7()->toRfc4122();
            $this->writeParentLifetimes($parentRunId, $lifetime);
        } finally {
            $lock->release();
        }
    }

    /**
     * Binds one existing artifact to the current parent lifetime, under the parent lock the
     * other lifetime writes take.
     *
     * Used where a continuation of this parent's own child starts in this lifetime, so the
     * live controls (cancellation, steering, child notices) apply to that continuation as to
     * any child launched here. It grants nothing to earlier activities: their batch lifecycle
     * and origin checks stay with the callers, and other children keep their binding.
     */
    public function bindToCurrentParentLifetime(string $parentRunId, string $artifactId): void
    {
        $this->pathResolver->validatePathComponent($parentRunId, 'parentRunId');
        $this->pathResolver->validatePathComponent($artifactId, 'artifactId');
        $lock = $this->lockFactory->createLock("hatfield-agent-artifacts-{$parentRunId}");
        while (!$lock->acquire()) {
            delay(0.02);
        }

        try {
            $this->bindArtifactToCurrentParentLifetime($parentRunId, $artifactId);
        } finally {
            $lock->release();
        }
    }

    /**
     * The lifetime an artifact was launched in, only when that binding and the current parent
     * lifetime are both known, nonempty and distinct: positive evidence that the artifact
     * predates the current parent invocation.
     *
     * Null for an artifact of the current lifetime and for any unknown evidence (missing,
     * unreadable or corrupt lifetime metadata, missing current lifetime or binding), which
     * callers must treat as unknown, never as prior. Reads only; nothing is minted or rewritten.
     */
    public function knownPriorLifetimeOf(string $parentRunId, string $artifactId): ?string
    {
        $this->pathResolver->validatePathComponent($parentRunId, 'parentRunId');
        $this->pathResolver->validatePathComponent($artifactId, 'artifactId');
        $lifetime = $this->readParentLifetimes($parentRunId);
        $currentId = $lifetime['current_id'] ?? null;
        $boundId = $lifetime['artifact_lifetimes'][$artifactId] ?? null;
        if (!\is_string($currentId) || '' === $currentId || !\is_string($boundId) || '' === $boundId || $currentId === $boundId) {
            return null;
        }

        return $boundId;
    }

    /**
     * True only when the artifact was launched, or continued, in the current parent invocation.
     * False also when the lifetime evidence is unknown; use knownPriorLifetimeOf to tell the
     * two apart.
     */
    public function belongsToCurrentParentLifetime(string $parentRunId, string $artifactId): bool
    {
        $this->pathResolver->validatePathComponent($parentRunId, 'parentRunId');
        $this->pathResolver->validatePathComponent($artifactId, 'artifactId');
        $lifetime = $this->readParentLifetimes($parentRunId);
        $currentId = $lifetime['current_id'] ?? null;

        return \is_string($currentId) && '' !== $currentId
            && $currentId === ($lifetime['artifact_lifetimes'][$artifactId] ?? null);
    }

    /**
     * List immutable handoffs for an artifact (oldest → newest by created_at, id tie-break).
     *
     * @return list<array{id: string, created_at: string, status: ?string, summary: ?string, path: string}>
     */
    public function listHandoffHistory(string $parentRunId, string $artifactId): array
    {
        $this->pathResolver->validatePathComponent($parentRunId, 'parentRunId');
        $this->pathResolver->validatePathComponent($artifactId, 'artifactId');

        $entries = $this->normalizedHandoffEntries($parentRunId, $artifactId);
        foreach (array_keys($entries) as $index) {
            unset($entries[$index]['publication_sequence']);
        }

        return $entries;
    }

    /**
     * Read one immutable handoff body by handoff id (uuid).
     *
     * @throws \InvalidArgumentException when the handoff does not exist
     */
    public function readHandoffHistoryEntry(string $parentRunId, string $artifactId, string $handoffId): string
    {
        $this->pathResolver->validatePathComponent($parentRunId, 'parentRunId');
        $this->pathResolver->validatePathComponent($artifactId, 'artifactId');

        $handoffId = trim($handoffId);
        if ('' === $handoffId) {
            throw new \InvalidArgumentException('Handoff id must not be blank.');
        }
        $this->pathResolver->validatePathComponent($handoffId, 'handoffId');

        foreach ($this->normalizedHandoffEntries($parentRunId, $artifactId) as $entry) {
            if ($entry['id'] === $handoffId) {
                return $this->readHandoffFile($parentRunId, $artifactId, $handoffId);
            }
        }

        throw new \InvalidArgumentException(\sprintf('No handoff "%s" for artifact "%s".', $handoffId, $artifactId));
    }

    private function clearChildIdsSnapshot(): void
    {
        if (\is_resource($this->childIdsHandle)) {
            fclose($this->childIdsHandle);
        }
        $this->childIdsHandle = null;
        $this->childIdsParent = null;
        $this->childIdsIdentity = [];
        $this->childIds = [];
        $this->childArtifactIds = [];
    }

    /**
     * A new child takes the next registry position, which must still have a handle.
     * Retries of an existing entry never reach this check.
     *
     * @param list<AgentArtifactEntryDTO> $entries
     */
    private function assertAgentIdAvailable(string $parentRunId, array $entries): void
    {
        $this->agentIds->forPosition($parentRunId, \count($entries));
    }

    /** @param array<int|string, int> $stat
     * @return list<int>
     */
    private function fileIdentity(array $stat): array
    {
        return [$stat['dev'], $stat['ino'], $stat['size'], $stat['mtime'], $stat['ctime'], $stat['mode'], $stat['uid'], $stat['gid']];
    }

    // ── Internal read/write methods ─────────────────────────────────────

    private function buildPendingEntry(
        string $parentRunId,
        string $artifactId,
        string $agentRunId,
        string $agentName,
    ): AgentArtifactEntryDTO {
        $now = new \DateTimeImmutable();
        $paths = AgentArtifactPathsDTO::forArtifactId($artifactId);

        return new AgentArtifactEntryDTO(
            artifactId: $artifactId,
            parentRunId: $parentRunId,
            agentRunId: $agentRunId,
            agentName: $agentName,
            status: AgentArtifactStatusEnum::Pending,
            paths: $paths,
            createdAt: $now,
        );
    }

    /**
     * @param list<AgentArtifactEntryDTO> $entries
     */
    private function persistPendingEntry(
        string $parentRunId,
        string $artifactId,
        AgentArtifactEntryDTO $entry,
        array $entries,
    ): void {
        $this->ensureArtifactDir($parentRunId, $artifactId);
        $this->ensureEmptyHandoffsIndex($parentRunId, $artifactId);

        // Write the canonical registry first — if a later sidecar write
        // fails, the canonical registry is still correct.  metadata.json
        // is not authoritative; retries can repair this inspectable sidecar.
        $this->writeRegistry($parentRunId, $entries);
        $this->writeMetadata($parentRunId, $entry);
    }

    /**
     * @return list<AgentArtifactEntryDTO>
     */
    private function loadRegistry(string $parentRunId): array
    {
        $path = $this->pathResolver->registryPath($parentRunId);

        // Missing file is legitimate empty (no artifacts yet).
        // An existing but unreadable registry is a data integrity failure.
        if (!is_file($path)) {
            return [];
        }

        if (!is_readable($path)) {
            throw new \RuntimeException(\sprintf('Registry.json for parent run "%s" exists but is not readable.', $parentRunId));
        }

        $json = file_get_contents($path);

        return false === $json ? [] : $this->decodeRegistry($json, $parentRunId);
    }

    /** @return list<AgentArtifactEntryDTO> */
    private function decodeRegistry(string $json, string $parentRunId): array
    {
        if ('' === trim($json)) {
            return [];
        }

        try {
            $data = json_decode($json, true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \RuntimeException(\sprintf('Corrupt registry.json for parent run "%s" — not parseable as JSON: %s', $parentRunId, $e->getMessage()), previous: $e);
        }

        if (!\is_array($data) || !isset($data['entries']) || !\is_array($data['entries'])) {
            throw new \RuntimeException(\sprintf('Registry.json for parent run "%s" missing required "entries" key.', $parentRunId));
        }

        $schemaVersion = $data['schema_version'] ?? null;
        if (self::SCHEMA_VERSION !== $schemaVersion) {
            throw new \RuntimeException(\sprintf('Registry.json for parent run "%s" has unsupported schema_version "%s" (expected %d).', $parentRunId, var_export($schemaVersion, true), self::SCHEMA_VERSION));
        }

        $entries = [];
        foreach ($data['entries'] as $entryData) {
            if (!\is_array($entryData)) {
                throw new \RuntimeException(\sprintf('Registry.json for parent run "%s" contains a non-associative entry.', $parentRunId));
            }

            $entries[] = $this->hydrateEntry($entryData, $parentRunId);
        }

        return $entries;
    }

    /**
     * Write entries to registry.json for a parent session.
     *
     * Uses Serializer for entry normalization and temp-file+rename for
     * atomic replacement.
     *
     * @param list<AgentArtifactEntryDTO> $entries
     */
    private function writeRegistry(string $parentRunId, array $entries): void
    {
        $path = $this->pathResolver->registryPath($parentRunId);

        $json = json_encode(
            [
                'schema_version' => self::SCHEMA_VERSION,
                'entries' => array_map(
                    fn (AgentArtifactEntryDTO $entry): array => $this->normalizeEntry($entry),
                    $entries,
                ),
            ],
            \JSON_PRETTY_PRINT | \JSON_THROW_ON_ERROR,
        );

        try {
            AtomicFileWriter::write($path, $json, fileMode: SessionAgentArtifactPathResolver::FILE_PERMISSIONS);
        } catch (AtomicFileWriterException $exception) {
            throw new \RuntimeException(\sprintf('Failed to write registry.json for parent run "%s".', $parentRunId), previous: $exception);
        }
    }

    /**
     * Write per-child metadata.json.
     *
     * metadata.json is an inspectable sidecar for external tooling.
     * registry.json remains the canonical load source —
     * metadata.json is compared only to detect incomplete sidecar persistence.
     */
    private function metadataMatches(string $parentRunId, AgentArtifactEntryDTO $entry): bool
    {
        $path = $this->pathResolver->absolutePath($parentRunId, $entry->paths->metadataPath);

        return is_file($path) && is_readable($path)
            && file_get_contents($path) === json_encode($this->normalizeEntry($entry), \JSON_PRETTY_PRINT | \JSON_THROW_ON_ERROR);
    }

    private function writeMetadata(string $parentRunId, AgentArtifactEntryDTO $entry): void
    {
        $path = $this->pathResolver->absolutePath($parentRunId, $entry->paths->metadataPath);

        $json = json_encode($this->normalizeEntry($entry), \JSON_PRETTY_PRINT | \JSON_THROW_ON_ERROR);

        try {
            AtomicFileWriter::write($path, $json, fileMode: SessionAgentArtifactPathResolver::FILE_PERMISSIONS);
        } catch (AtomicFileWriterException $exception) {
            throw new \RuntimeException(\sprintf('Failed to write metadata.json for artifact "%s" parent "%s".', $entry->artifactId, $parentRunId), previous: $exception);
        }
    }

    /**
     * Append one immutable handoff file + index entry and return its publication sequence.
     * Caller must hold the parent lock. Sequence allocation does not depend on wall-clock order.
     */
    private function appendImmutableHandoff(
        string $parentRunId,
        string $artifactId,
        string $content,
        ?AgentArtifactStatusEnum $status,
        ?string $summary,
        ?string $handoffId = null,
    ): int {
        $this->ensureArtifactDir($parentRunId, $artifactId);

        $handoffId ??= UuidV7::v7()->toRfc4122();
        $this->pathResolver->validatePathComponent($handoffId, 'handoffId');
        $paths = AgentArtifactPathsDTO::forArtifactId($artifactId);
        $relative = "{$paths->artifactDir}/handoffs/{$handoffId}.md";
        $absolute = $this->pathResolver->absolutePath($parentRunId, $relative);

        try {
            if (!is_file($absolute)) {
                AtomicFileWriter::write($absolute, $content, fileMode: SessionAgentArtifactPathResolver::FILE_PERMISSIONS);
            } elseif ($this->readHandoffFile($parentRunId, $artifactId, $handoffId) !== $content) {
                throw new \RuntimeException('An immutable handoff ID already contains different content.');
            }
        } catch (AtomicFileWriterException $exception) {
            throw new \RuntimeException(\sprintf('Failed to write handoff "%s" for artifact "%s" parent "%s".', $handoffId, $artifactId, $parentRunId), previous: $exception);
        }

        if (null !== $summary && '' !== trim($summary)) {
            $summary = mb_substr(preg_replace('/\s+/', ' ', $summary) ?? $summary, 0, 240);
        } else {
            $summary = null;
        }

        $entries = $this->normalizedHandoffEntries($parentRunId, $artifactId);
        foreach ($entries as $entry) {
            if ($entry['id'] === $handoffId) {
                return $entry['publication_sequence'];
            }
        }
        $publicationSequence = max([\count($entries), ...array_column($entries, 'publication_sequence')]) + 1;
        $entries[] = [
            'id' => $handoffId,
            'publication_sequence' => $publicationSequence,
            // Deterministic terminal IDs are not time-ordered like UUIDv7.
            'created_at' => (new \DateTimeImmutable())->format('Y-m-d\TH:i:s.uP'),
            'status' => $status?->value,
            'summary' => $summary,
            'path' => $relative,
        ];

        $this->writeHandoffIndex($parentRunId, $artifactId, [
            'schema_version' => 1,
            'entries' => $entries,
        ]);

        return $publicationSequence;
    }

    /**
     * Ensure handoffs/ exists with an empty index.json (create-time placeholder).
     * Caller must already hold the parent lock when used from persistPendingEntry.
     */
    private function ensureEmptyHandoffsIndex(string $parentRunId, string $artifactId): void
    {
        $index = $this->readHandoffIndex($parentRunId, $artifactId);
        if ([] !== ($index['entries'] ?? [])) {
            return;
        }

        $this->writeHandoffIndex($parentRunId, $artifactId, [
            'schema_version' => 1,
            'entries' => [],
        ]);
    }

    /**
     * @return list<array{id: string, publication_sequence: int, created_at: string, status: ?string, summary: ?string, path: string}>
     */
    private function normalizedHandoffEntries(string $parentRunId, string $artifactId): array
    {
        $index = $this->readHandoffIndex($parentRunId, $artifactId);
        $entries = $index['entries'] ?? [];
        if (!\is_array($entries)) {
            return [];
        }

        $out = [];
        foreach ($entries as $entry) {
            if (!\is_array($entry) || !isset($entry['id']) || !\is_string($entry['id']) || '' === trim($entry['id'])) {
                continue;
            }
            $id = trim($entry['id']);
            $out[] = [
                'id' => $id,
                'publication_sequence' => \is_int($entry['publication_sequence'] ?? null) ? $entry['publication_sequence'] : 0,
                'created_at' => \is_string($entry['created_at'] ?? null) ? $entry['created_at'] : '',
                'status' => \is_string($entry['status'] ?? null) ? $entry['status'] : null,
                'summary' => \is_string($entry['summary'] ?? null) ? $entry['summary'] : null,
                'path' => \is_string($entry['path'] ?? null) && '' !== $entry['path']
                    ? $entry['path']
                    : "artifacts/agents/{$artifactId}/handoffs/{$id}.md",
            ];
        }

        usort(
            $out,
            static function (array $a, array $b): int {
                $cmp = strcmp($a['created_at'], $b['created_at']);
                if (0 !== $cmp) {
                    return $cmp;
                }

                return strcmp($a['id'], $b['id']);
            },
        );

        return $out;
    }

    /**
     * @return array{id: string, created_at: string, status: ?string, summary: ?string, path: string}|null
     */
    private function latestHandoffEntry(string $parentRunId, string $artifactId): ?array
    {
        $entries = $this->normalizedHandoffEntries($parentRunId, $artifactId);
        if ([] === $entries) {
            return null;
        }

        return $entries[array_key_last($entries)];
    }

    private function readHandoffFile(string $parentRunId, string $artifactId, string $handoffId): string
    {
        // Derive the FS path from validated components only. Index `path` is
        // informational — never open a stored relative path from index.json.
        $this->pathResolver->validatePathComponent($handoffId, 'handoffId');
        $paths = AgentArtifactPathsDTO::forArtifactId($artifactId);
        $relative = "{$paths->artifactDir}/handoffs/{$handoffId}.md";
        $path = $this->pathResolver->absolutePath($parentRunId, $relative);
        if (!is_file($path)) {
            throw new \InvalidArgumentException(\sprintf('No handoff "%s" for artifact "%s".', $handoffId, $artifactId));
        }
        if (!is_readable($path)) {
            throw new \RuntimeException(\sprintf('Handoff "%s" for artifact "%s" parent "%s" is not readable.', $handoffId, $artifactId, $parentRunId));
        }

        $content = file_get_contents($path);

        return false === $content ? '' : $content;
    }

    /**
     * @return array{schema_version?: int, entries?: list<mixed>}
     */
    private function readHandoffIndex(string $parentRunId, string $artifactId): array
    {
        $paths = AgentArtifactPathsDTO::forArtifactId($artifactId);
        $indexPath = $this->pathResolver->absolutePath($parentRunId, "{$paths->artifactDir}/handoffs/index.json");
        if (!is_file($indexPath) || !is_readable($indexPath)) {
            return ['schema_version' => 1, 'entries' => []];
        }

        $raw = file_get_contents($indexPath);
        if (false === $raw || '' === trim($raw)) {
            return ['schema_version' => 1, 'entries' => []];
        }

        try {
            $decoded = json_decode($raw, true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return ['schema_version' => 1, 'entries' => []];
        }

        return \is_array($decoded) ? $decoded : ['schema_version' => 1, 'entries' => []];
    }

    /**
     * @param array{schema_version: int, entries: list<array<string, mixed>>} $index
     */
    private function writeHandoffIndex(string $parentRunId, string $artifactId, array $index): void
    {
        $paths = AgentArtifactPathsDTO::forArtifactId($artifactId);
        $indexPath = $this->pathResolver->absolutePath($parentRunId, "{$paths->artifactDir}/handoffs/index.json");

        try {
            AtomicFileWriter::write(
                $indexPath,
                json_encode($index, \JSON_THROW_ON_ERROR | \JSON_PRETTY_PRINT)."\n",
                fileMode: SessionAgentArtifactPathResolver::FILE_PERMISSIONS,
            );
        } catch (AtomicFileWriterException|\JsonException $exception) {
            throw new \RuntimeException(\sprintf('Failed to write handoffs/index.json for artifact "%s" parent "%s".', $artifactId, $parentRunId), previous: $exception);
        }
    }

    /**
     * @param array{current_id?: string, artifact_lifetimes?: array<string, string>} $lifetime
     */
    private function writeParentLifetimes(string $parentRunId, array $lifetime): void
    {
        $directory = $this->pathResolver->resolveArtifactsBasePath($parentRunId);
        if (!is_dir($directory) && !@mkdir($directory, SessionAgentArtifactPathResolver::DIR_PERMISSIONS, true) && !is_dir($directory)) {
            throw new \RuntimeException(\sprintf('Failed to create agent artifact directory for parent run "%s".', $parentRunId));
        }

        try {
            AtomicFileWriter::write(
                $this->parentLifetimesPath($parentRunId),
                json_encode($lifetime, \JSON_THROW_ON_ERROR | \JSON_PRETTY_PRINT)."\n",
                fileMode: SessionAgentArtifactPathResolver::FILE_PERMISSIONS,
            );
        } catch (AtomicFileWriterException|\JsonException $exception) {
            throw new \RuntimeException(\sprintf('Failed to write agent parent lifetime for "%s".', $parentRunId), previous: $exception);
        }
    }

    private function bindArtifactToCurrentParentLifetime(string $parentRunId, string $artifactId): void
    {
        $lifetime = $this->readParentLifetimes($parentRunId);
        $currentId = $lifetime['current_id'] ?? null;
        if (!\is_string($currentId) || '' === $currentId) {
            $currentId = UuidV7::v7()->toRfc4122();
            $lifetime['current_id'] = $currentId;
        }
        $lifetime['artifact_lifetimes'][$artifactId] = $currentId;
        $this->writeParentLifetimes($parentRunId, $lifetime);
    }

    /**
     * @return array{current_id?: string, artifact_lifetimes: array<string, string>}
     */
    private function readParentLifetimes(string $parentRunId): array
    {
        $path = $this->parentLifetimesPath($parentRunId);
        if (!is_file($path) || !is_readable($path)) {
            return ['artifact_lifetimes' => []];
        }

        try {
            $decoded = json_decode((string) file_get_contents($path), true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return ['artifact_lifetimes' => []];
        }
        if (!\is_array($decoded)) {
            return ['artifact_lifetimes' => []];
        }

        $artifactLifetimes = [];
        foreach (($decoded['artifact_lifetimes'] ?? []) as $artifactId => $lifetimeId) {
            if (\is_string($artifactId) && \is_string($lifetimeId) && '' !== $lifetimeId) {
                $artifactLifetimes[$artifactId] = $lifetimeId;
            }
        }

        return [
            'current_id' => \is_string($decoded['current_id'] ?? null) ? $decoded['current_id'] : null,
            'artifact_lifetimes' => $artifactLifetimes,
        ];
    }

    private function parentLifetimesPath(string $parentRunId): string
    {
        return $this->pathResolver->absolutePath($parentRunId, 'artifacts/agents/lifetimes.json');
    }

    // ── Helpers ──────────────────────────────────────────────────────────

    /**
     * Ensure the artifact directory exists for a given parent + artifact ID.
     */
    private function ensureArtifactDir(string $parentRunId, string $artifactId): void
    {
        $path = $this->pathResolver->resolveArtifactDir($parentRunId, $artifactId);
        if (!is_dir($path)) {
            mkdir($path, SessionAgentArtifactPathResolver::DIR_PERMISSIONS, true);
        }
    }

    /**
     * Normalize an entry for JSON storage using Symfony Serializer.
     *
     * Produces a snake_case array suitable for registry.json or metadata.json.
     *
     * @return array<string, mixed>
     */
    private function normalizeEntry(AgentArtifactEntryDTO $entry): array
    {
        /* @var array<string, mixed> */
        return $this->serializer->normalize($entry);
    }

    /**
     * Denormalize an entry from registry array data using Symfony Serializer,
     * then validate with Symfony Validator.
     *
     * Throws on corrupt/malformed entries so corruption cannot be
     * silently clobbered on the next write.
     *
     * @param array<string, mixed> $data
     * @param string               $parentRunId for error context
     *
     * @throws \RuntimeException when required fields are missing, malformed,
     *                           or validation fails
     */
    private function hydrateEntry(array $data, string $parentRunId): AgentArtifactEntryDTO
    {
        try {
            /** @var AgentArtifactEntryDTO $entry */
            $entry = $this->serializer->denormalize($data, AgentArtifactEntryDTO::class);
        } catch (\Throwable $e) {
            // Serializer throws various exceptions for type mismatches,
            // missing constructors, unrecognized enum values, etc.
            $artifactId = \is_string($data['artifact_id'] ?? null) ? $data['artifact_id'] : 'unknown';
            throw new \RuntimeException(\sprintf('Registry entry for parent run "%s" artifact "%s" could not be denormalized: %s', $parentRunId, $artifactId, $e->getMessage()), previous: $e);
        }

        // Validate stored paths match the canonical paths for this artifact ID.
        $expectedPaths = AgentArtifactPathsDTO::forArtifactId($entry->artifactId);
        if ($entry->paths->artifactDir !== $expectedPaths->artifactDir
            || $entry->paths->metadataPath !== $expectedPaths->metadataPath
            || $entry->paths->eventsPath !== $expectedPaths->eventsPath
        ) {
            throw new \RuntimeException(\sprintf('Registry entry for parent run "%s" artifact "%s" has unexpected paths.', $parentRunId, $entry->artifactId));
        }

        // Run Symfony Validator on the denormalized entry to catch type/domain errors.
        $violations = $this->validator->validate($entry);
        if ($violations->count() > 0) {
            $messages = [];
            foreach ($violations as $violation) {
                $messages[] = \sprintf('%s: %s', $violation->getPropertyPath(), $violation->getMessage());
            }
            throw new \RuntimeException(\sprintf('Registry entry for parent run "%s" artifact "%s" failed validation: %s', $parentRunId, $entry->artifactId, implode('; ', $messages)));
        }

        return $entry;
    }
}
