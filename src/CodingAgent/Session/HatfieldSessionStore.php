<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Session;

use Doctrine\ORM\EntityManagerInterface;
use Ineersa\CodingAgent\Config\Ai\AiModelReference;
use Ineersa\CodingAgent\Config\AppConfig;
use Ineersa\CodingAgent\Entity\HatfieldSession;
use Ineersa\CodingAgent\Entity\HatfieldSessionRepository;
use Ineersa\CodingAgent\Runtime\Messenger\SessionSqliteQueuePaths;
use Ineersa\CodingAgent\Session\DTO\SessionModelMetadataDTO;
use Ineersa\CodingAgent\Session\Event\ControllerSessionShutdownEvent;
use Ineersa\CodingAgent\Session\Event\SessionDeletedEvent;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;

use function Symfony\Component\String\u;

/**
 * Session persistence backed by the hatfield_session DB table and the
 * Hatfield config filesystem.
 *
 * Sessions are stored under the configured sessions.path (defaults to
 * .hatfield/sessions/). Each session is a directory containing:
 *
 *   <session-id>/
 *     events.jsonl        AgentCore RunEvent canonical stream (via SessionRunEventStore)
 *     (no separate projection file — transcript rebuilt from events.jsonl)
 *
 * Session metadata (identity, prompt, model, reasoning, name,
 * fork tree links) lives in the hatfield_session DB table — not in a
 * metadata.yaml file.  The DB row is the canonical source of truth for
 * session identity.
 *
 * A user-visible display name (`name`), initialized from the first user
 * message and later customizable via `/rename`.
 *
 * session_id === run_id in Hatfield. One directory equals one session
 * equals one agent run equals one future fork tree node.
 *
 * Session IDs are DB-issued auto-increment integers converted to strings.
 * The integer primary key in hatfield_session is the canonical identifier;
 * external representations (session_id / runId) use its string form.
 * There is no separate public_id column.
 *
 * Session metadata updates are persisted via Doctrine ORM with its own
 * transactional guarantees. Canonical event files are locked by
 * SessionRunEventStore.
 */
final class HatfieldSessionStore
{
    /** @var array<string, bool> Authority is valid only while this storage lock is held. */
    private array $storageLocks = [];

    public function __construct(
        private readonly AppConfig $appConfig,
        private readonly EntityManagerInterface $entityManager,
        private readonly EventDispatcherInterface $dispatcher,
        private readonly LockFactory $lockFactory,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    public function withStorage(string $sessionId, callable $write): mixed
    {
        return $this->withStorageLock($sessionId, $write);
    }

    /**
     * Create a new session, insert a DB metadata row, and return its ID.
     *
     * Inserts a HatfieldSession entity to obtain an auto-increment
     * integer ID, generates the initial session name from the prompt
     * (trimmed, collapsed to one line, capped at 200 chars), then
     * creates the session directory under .hatfield/sessions/<id>/
     * containing an empty events.jsonl.
     *
     * Metadata is the DB row — no metadata.yaml is written.
     *
     * If file creation fails after DB insert, the session row is
     * removed from the DB to avoid silently inconsistent state.
     *
     * @param string $prompt    Optional initial prompt for metadata
     * @param bool   $temporary Not kept: hidden from listings, never resumable, deleted when it ends
     *
     * @return string The session/run ID (numeric string)
     *
     * @throws \RuntimeException if session creation cannot complete
     */
    public function createSession(string $prompt = '', bool $draft = false, ?AiModelReference $model = null, ?string $reasoning = null, bool $temporary = false): string
    {
        $session = new HatfieldSession();
        $session->cwd = $this->appConfig->cwd;
        $session->prompt = '' !== $prompt ? $prompt : null;
        $session->draft = $draft;
        $session->temporary = $temporary;
        $session->model = $model?->toString();
        $session->modelProvider = $model?->providerId;
        $session->modelName = $model?->modelName;
        $session->reasoning = $reasoning;
        $session->name = $this->resolveDefaultName($prompt);

        $this->entityManager->persist($session);
        $this->entityManager->flush();

        // ID is the DB-issued auto-increment integer, used as
        // both the string session ID and the AgentCore runId.
        $sessionId = (string) $session->id;

        try {
            // Atomic exclusive mkdir inside writeSessionFiles — never truncate
            // an existing orphan directory (file/dir/symlink or concurrent winner).
            $this->writeSessionFiles($sessionId, $prompt);
        } catch (\Throwable $e) {
            // Roll back the DB row — no silently inconsistent state.
            try {
                $this->entityManager->remove($session);
                $this->entityManager->flush();
            } catch (\Throwable $cleanup) {
                // Best-effort cleanup; log would be better but we avoid
                // a logger dependency to keep this class focused.
                throw new \RuntimeException(\sprintf('Failed to create session files for ID "%s" and cleanup also failed: %s. Original error: %s', $sessionId, $cleanup->getMessage(), $e->getMessage()), 0, $e);
            }

            throw new \RuntimeException(\sprintf('Failed to create session files for ID "%s": %s', $sessionId, $e->getMessage()), 0, $e);
        }

        return $sessionId;
    }

    /**
     * Load the persisted session row by public session id (numeric string).
     *
     * Callers must treat the returned entity as read-only; mutations and flush
     * belong on HatfieldSessionStore write APIs (updateMetadata, createSession).
     */
    public function findSession(string $sessionId): ?HatfieldSession
    {
        return $this->fetchEntityOrNull($sessionId);
    }

    public function findDisplayTitle(string $sessionId): ?string
    {
        $session = $this->findSession($sessionId);

        return null === $session ? null : $this->resolveDisplayTitle($sessionId, $session->name, $this->resolvePromptPreview($session->prompt));
    }

    public function findModelMetadata(string $sessionId): ?SessionModelMetadataDTO
    {
        $id = $this->parsePositiveSessionId($sessionId);
        if (null === $id) {
            return null;
        }
        $row = $this->entityManager->getConnection()->fetchAssociative('SELECT model, reasoning, provider_cache_key FROM hatfield_session WHERE id = ?', [$id]);

        return false === $row ? null : new SessionModelMetadataDTO($row['model'], $row['reasoning'], $row['provider_cache_key']);
    }

    /**
     * The system prompt text a client gave the session (to append, or to replace Hatfield's context when the session is isolated), or null when it has none.
     *
     * Read with a scalar query for the same reason as findModelMetadata(): the
     * controller process that builds the system message must see the write another
     * process made at session/load, which Doctrine's identity map would hide.
     */
    public function findClientSystemPrompt(string $sessionId): ?string
    {
        $id = $this->parsePositiveSessionId($sessionId);
        if (null === $id) {
            return null;
        }
        $text = $this->entityManager->getConnection()->fetchOne('SELECT client_system_prompt FROM hatfield_session WHERE id = ?', [$id]);

        return \is_string($text) && '' !== $text ? $text : null;
    }

    /**
     * Whether the session is isolated: its client's system prompt replaces Hatfield's context (ACP override mode).
     *
     * A scalar query for the same reason as findClientSystemPrompt(): the controller process, and each concern that
     * stands aside for an isolated session, must see the write the ACP process made.
     */
    public function isIsolated(string $sessionId): bool
    {
        $id = $this->parsePositiveSessionId($sessionId);
        if (null === $id) {
            return false;
        }

        return (bool) $this->entityManager->getConnection()->fetchOne('SELECT client_system_prompt_override FROM hatfield_session WHERE id = ?', [$id]);
    }

    /**
     * Update session metadata fields on the database row.
     *
     * Creates a new HatfieldSession entity when one does not yet exist
     * given session ID. Known keys are mapped to entity fields;
     * unknown keys are silently ignored. Does nothing when no
     * matching session row exists — session creation is always
     * through createSession().
     *
     * @param array<string, mixed> $meta
     */
    public function updateMetadata(string $sessionId, array $meta): void
    {
        $entity = $this->fetchEntityOrNull($sessionId);

        if (null === $entity) {
            // No matching session row — update is a no-op.
            // Session rows are only created by createSession().
            return;
        }

        $dirty = false;

        if (\array_key_exists('prompt', $meta) && \is_string($meta['prompt'])) {
            $entity->prompt = $meta['prompt'];
            $dirty = true;
        }
        if (\array_key_exists('model', $meta) && \is_string($meta['model'])) {
            $entity->model = $meta['model'];
            $dirty = true;
        }
        if (\array_key_exists('model_provider', $meta) && \is_string($meta['model_provider'])) {
            $entity->modelProvider = $meta['model_provider'];
            $dirty = true;
        }
        if (\array_key_exists('model_name', $meta) && \is_string($meta['model_name'])) {
            $entity->modelName = $meta['model_name'];
            $dirty = true;
        }
        if (\array_key_exists('reasoning', $meta) && \is_string($meta['reasoning'])) {
            $entity->reasoning = $meta['reasoning'];
            $dirty = true;
        }
        if (\array_key_exists('client_system_prompt', $meta) && \is_string($meta['client_system_prompt'])) {
            // The empty string is no client text.
            $entity->clientSystemPrompt = '' !== $meta['client_system_prompt'] ? $meta['client_system_prompt'] : null;
            $dirty = true;
        }
        if (\array_key_exists('client_system_prompt_override', $meta) && \is_bool($meta['client_system_prompt_override'])) {
            $entity->clientSystemPromptOverride = $meta['client_system_prompt_override'];
            $dirty = true;
        }
        if (\array_key_exists('parent_id', $meta)) {
            $entity->parentId = \is_string($meta['parent_id']) ? $meta['parent_id'] : null;
            // A child shares its parent's lifetime: it is kept only if the parent is kept.
            $parent = null === $entity->parentId ? null : $this->fetchEntityOrNull($entity->parentId);
            if (null !== $parent) {
                $entity->temporary = $parent->temporary;
            }
            $dirty = true;
        }
        if (\array_key_exists('root_id', $meta)) {
            $entity->rootId = \is_string($meta['root_id']) ? $meta['root_id'] : null;
            $dirty = true;
        }
        if (\array_key_exists('cwd', $meta) && \is_string($meta['cwd'])) {
            $entity->cwd = $meta['cwd'];
            $dirty = true;
        }
        if (\array_key_exists('name', $meta)) {
            if (\is_string($meta['name'])) {
                $name = u($meta['name'])
                    ->trim()
                    ->replaceMatches('/\s+/u', ' ')
                    ->truncate(200, '');
                $nameStr = $name->toString();
                $entity->name = '' !== $nameStr ? $nameStr : 'Session';
            } else {
                $entity->name = 'Session';
            }
            $dirty = true;
        }

        if ($dirty) {
            $this->entityManager->flush();
        }
    }

    /** Check existence and promotion in one database read for explicit resume. */
    public function isResumable(string $sessionId): bool
    {
        $id = $this->parsePositiveSessionId($sessionId);

        return null !== $id && false !== $this->entityManager->getConnection()->fetchOne(
            'SELECT id FROM hatfield_session WHERE id = ? AND draft = 0 AND is_temporary = 0',
            [$id],
        );
    }

    /**
     * Check whether a session exists by looking up its database row.
     *
     * Only DB-issued numeric session IDs are valid. Non-numeric IDs
     * (e.g., old-style hex strings from pre-DB sessions) always return false.
     */
    public function exists(string $sessionId): bool
    {
        $id = $this->parsePositiveSessionId($sessionId);
        if (null === $id) {
            return false;
        }

        return $this->getRepository()->existsById($id);
    }

    /**
     * Delete a session's DB row and remove its filesystem directory tree.
     *
     * Only pure-digit session IDs are accepted (same rule as {@see exists()}).
     * Missing sessions throw so callers do not silently ignore stale picker rows,
     * unless the caller only needs the session gone and passes $allowMissing.
     *
     * @throws \RuntimeException when the session id is invalid or not found
     */
    public function deleteSession(string $sessionId, bool $allowMissing = false): void
    {
        $this->withStorageLock(
            $sessionId,
            fn () => $this->deleteStoredSession($sessionId, allowMissing: $allowMissing),
            allowMissing: $allowMissing,
        );
    }

    public function promoteDraft(string $sessionId, string $prompt): void
    {
        $this->withStorage($sessionId, function () use ($sessionId, $prompt): void {
            $session = $this->fetchEntityOrNull($sessionId);
            if (null === $session) {
                throw new \RuntimeException(\sprintf('Draft session "%s" not found.', $sessionId));
            }
            $this->entityManager->refresh($session);
            if ($session->draft) {
                $session->draft = false;
                $session->prompt = '' !== $prompt ? $prompt : null;
                $session->name = $this->resolveDefaultName($prompt);
                $this->entityManager->flush();
            }
        });
    }

    public function deleteDraft(string $sessionId): void
    {
        $this->withStorageLock($sessionId, fn () => $this->deleteStoredSession($sessionId, draftOnly: true), allowMissing: true);
    }

    /**
     * Return all sessions with metadata suitable for picker/catalog display,
     * sorted by updated_at DESC (most recent first).
     *
     * Delegates the DB query to HatfieldSessionRepository::findForCatalog()
     * and enriches each row with a computed, non-persisted promptPreview.
     * The `name` field is guaranteed non-empty (generated from the first user
     * message or set to the fallback "Session"); `displayTitle` equals `name`.
     *
     * @return list<array{
     *     sessionId: string,
     *     name: string,
     *     displayTitle: string,
     *     cwd: string,
     *     prompt: ?string,
     *     promptPreview: ?string,
     *     model: ?string,
     *     model_provider: ?string,
     *     model_name: ?string,
     *     reasoning: ?string,
     *     created_at: string,
     *     updated_at: string,
     * }>
     */
    public function listSessions(?\DateTimeImmutable $since = null, ?\DateTimeImmutable $until = null, ?string $query = null, ?int $limit = null, int $offset = 0): array
    {
        if (0 === $limit) {
            return [];
        }
        $needle = null === $query ? '' : u($query)->folded(false)->toString();
        $searching = '' !== $needle;
        $batchSize = $searching ? 200 : $limit;
        $candidateOffset = $searching ? 0 : $offset;
        $repository = $this->getRepository();
        $result = [];

        // SQLite cannot fold and truncate the picker title exactly. Apply the
        // match and its offset after resolving titles, in bounded SQL batches.
        do {
            $sessions = $repository->findForCatalog($since, $until, $batchSize, $candidateOffset);
            foreach ($sessions as $session) {
                $id = (string) $session['id'];
                $name = $session['name'];
                $promptPreview = $this->resolvePromptPreview($session['prompt']);
                $displayTitle = $this->resolveDisplayTitle($id, $name, $promptPreview);

                if ($searching && !str_contains(u($displayTitle)->folded(false)->toString(), $needle) && !str_contains($id, $needle)) {
                    continue;
                }
                if ($searching && $offset > 0) {
                    --$offset;
                    continue;
                }

                $result[] = [
                    'sessionId' => $id,
                    'name' => $name,
                    'displayTitle' => $displayTitle,
                    'cwd' => $session['cwd'],
                    'prompt' => $session['prompt'],
                    'promptPreview' => $promptPreview,
                    'model' => $session['model'],
                    'model_provider' => $session['model_provider'],
                    'model_name' => $session['model_name'],
                    'reasoning' => $session['reasoning'],
                    'created_at' => (new \DateTimeImmutable($session['created_at']))->format(\DateTimeInterface::ATOM),
                    'updated_at' => (new \DateTimeImmutable($session['updated_at']))->format(\DateTimeInterface::ATOM),
                ];
                if (null !== $limit && \count($result) === $limit) {
                    return $result;
                }
            }

            $candidateOffset += \count($sessions);
        } while ($searching && \count($sessions) === $batchSize);

        return $result;
    }

    /** @return list<array{id: int, total: int, parent: int, children: int, queue: int, attachments: int, other: int, status: string}> */
    public function listSessionStorage(?\DateTimeImmutable $since, ?\DateTimeImmutable $until, int $limit, int $offset): array
    {
        $base = $this->resolveSessionsBasePath();
        // Check each component before descending, including configured root ancestors.
        $root = '';
        foreach (explode('/', $base) as $part) {
            if ('' === $part) {
                continue;
            }
            $root .= '/'.$part;
            if ('dir' !== @filetype($root)) {
                $root = null;
                break;
            }
        }

        $rows = [];
        foreach ($this->getRepository()->findCatalogIds($since, $until) as $id) {
            $bytes = ['parent' => 0, 'children' => 0, 'queue' => 0, 'attachments' => 0, 'other' => 0];
            $complete = null !== $root && $this->measureDirectory($root.'/'.$id, '', $bytes);
            $rows[] = ['id' => $id, 'total' => array_sum($bytes), ...$bytes, 'status' => $complete ? 'complete' : 'incomplete'];
        }
        usort($rows, static fn (array $a, array $b): int => [$b['total'], $b['id']] <=> [$a['total'], $a['id']]);

        return \array_slice($rows, $offset, $limit);
    }

    /** @return list<array{sessionId: string, displayTitle: string}> */
    public function listCompletionSessions(string $prefix, int $limit): array
    {
        $rows = [];
        foreach ($this->getRepository()->findForCompletion($prefix, $limit) as $session) {
            $rows[] = [
                'sessionId' => $session['session_id'],
                'displayTitle' => $this->resolveDisplayTitle($session['session_id'], $session['name'], $this->resolvePromptPreview($session['prompt'])),
            ];
        }

        return $rows;
    }

    /** Absolute path to the canonical event log, without opening it. */
    public function resolveSessionEventsPath(string $sessionId): string
    {
        return $this->getSessionDir($sessionId).'/events.jsonl';
    }

    /**
     * Resolve the sessions base path from Hatfield config.
     *
     * Uses sessions.path from the fully resolved config (after defaults,
     * home, and project layer overlay). Falls back to
     * <cwd>/.hatfield/sessions when no explicit path is configured.
     */
    public function resolveSessionsBasePath(): string
    {
        return $this->getSessionsDir();
    }

    /**
     * Model scratch directory of a session, under the system temp directory.
     *
     * Session IDs are only unique within one project store, so the name also
     * carries a hash of the store's real path: two projects or worktrees never
     * share a directory. Only the path is derived here; SessionScratchDirectory
     * creates and checks it.
     */
    public function resolveScratchDirectory(string $sessionId): string
    {
        $store = $this->getSessionsDir();
        $real = realpath($store);

        return rtrim(sys_get_temp_dir(), '/').'/hatfield-scratch-'.substr(hash('sha256', false === $real ? $store : $real), 0, 16).'-'.$sessionId;
    }

    /**
     * Ensure the session attachments directory exists and return its absolute path.
     *
     * Pasted images from the TUI are stored here for replay/resume (issue #119).
     */
    public function ensureSessionAttachmentsDirectory(string $sessionId): string
    {
        $sessionDir = $this->getSessionDir($sessionId);
        $attachments = $sessionDir.'/attachments';
        if (!is_dir($attachments)) {
            if (!@mkdir($attachments, 0o700, true) && !is_dir($attachments)) {
                throw new \RuntimeException(\sprintf('Failed to create session attachments directory for session "%s".', $sessionId));
            }
        }
        @chmod($attachments, 0o700);

        return $attachments;
    }

    /** @param array<string, int> $bytes */
    private function measureDirectory(string $directory, string $prefix, array &$bytes): bool
    {
        // File metadata may disappear during a scan. Report partial totals, not
        // filesystem warnings containing private names. lstat never follows the leaf link.
        if ('dir' !== @filetype($directory) || false === ($names = @scandir($directory, \SCANDIR_SORT_NONE))) {
            return false;
        }
        $complete = true;
        $hasEvents = false;
        foreach ($names as $name) {
            if ('.' === $name || '..' === $name) {
                continue;
            }
            $path = $directory.'/'.$name;
            $relative = $prefix.$name;
            $stat = @lstat($path);
            $type = false === $stat ? 0 : $stat['mode'] & 0170000;
            if (0040000 === $type) {
                if (!$this->measureDirectory($path, $relative.'/', $bytes)) {
                    $complete = false;
                }
                continue;
            }
            if (0100000 !== $type || false === $stat) {
                $complete = false;
                continue;
            }
            $hasEvents = $hasEvents || 'events.jsonl' === $relative;
            $bytes[$this->storageCategory($relative)] += $stat['size'];
        }

        return $complete && ('' !== $prefix || $hasEvents);
    }

    private function storageCategory(string $relative): string
    {
        $queue = SessionSqliteQueuePaths::DATABASE_BASENAME;

        return match (true) {
            'events.jsonl' === $relative => 'parent',
            1 === preg_match('#^artifacts/agents/[^/]+/events\.jsonl$#D', $relative) => 'children',
            \in_array($relative, [$queue, $queue.'-wal', $queue.'-shm', $queue.'-journal'], true) => 'queue',
            1 === preg_match('#^(?:artifacts/agents/[^/]+/)?runtime/tool-attachments/#', $relative) => 'attachments',
            default => 'other',
        };
    }

    private function withStorageLock(string $sessionId, callable $write, bool $allowMissing = false): mixed
    {
        $sessionId = (string) ($this->parsePositiveSessionId($sessionId) ?? $sessionId);
        if (isset($this->storageLocks[$sessionId])) {
            if (!$this->storageLocks[$sessionId]) {
                if ($allowMissing) {
                    return null;
                }
                throw new \RuntimeException(\sprintf('Session "%s" not found.', $sessionId));
            }

            return $write();
        }
        $lock = $this->lockFactory->createLock('hatfield-tool-storage-'.hash('sha256', $this->getSessionDir($sessionId)));
        $lock->acquire(true);
        try {
            if (!$this->exists($sessionId)) {
                if ($allowMissing) {
                    return null;
                }
                throw new \RuntimeException(\sprintf('Session "%s" not found.', $sessionId));
            }
            $this->storageLocks[$sessionId] = true;

            return $write();
        } finally {
            unset($this->storageLocks[$sessionId]);
            $lock->release();
        }
    }

    private function deleteStoredSession(string $sessionId, bool $draftOnly = false, bool $allowMissing = false): void
    {
        $notFoundTolerated = $draftOnly || $allowMissing;
        $id = $this->parsePositiveSessionId($sessionId);
        if (null === $id || !$this->getRepository()->existsById($id)) {
            if ($notFoundTolerated) {
                return;
            }
            throw new \RuntimeException(\sprintf('Session "%s" not found.', $sessionId));
        }

        $entity = $this->entityManager->find(HatfieldSession::class, $id);
        if (null === $entity) {
            if ($notFoundTolerated) {
                return;
            }
            throw new \RuntimeException(\sprintf('Session "%s" not found.', $sessionId));
        }

        // Scope deletion to the DB-issued identity, including numeric aliases.
        $sessionId = (string) $id;
        $sessionDir = $this->getSessionDir($sessionId);
        $shutdown = new ControllerSessionShutdownEvent($sessionId, permanentDeletion: true);

        $connection = $this->entityManager->getConnection();
        $deleted = $connection->transactional(function () use ($shutdown, $entity, $sessionId, $sessionDir, $draftOnly): SessionDeletedEvent|false|null {
            // Another process may have updated the identity-map copy's row.
            // Capture committed identity inside deletion's transaction while it
            // still exists; post-delete consumers cannot reread this metadata.
            $this->entityManager->refresh($entity);
            if ($draftOnly && !$entity->draft) {
                return null;
            }
            // No extension is told of an isolated session, its deletion included: the flag is read here, while
            // the row still exists. The shutdown below is core cleanup and is dispatched for every session.
            $deleted = $entity->clientSystemPromptOverride ? false : new SessionDeletedEvent($sessionId, $entity->cwd, $entity->parentId);

            // Permanent-deletion listeners remove pending SQL work before other
            // shutdown listeners dispose child ownership evidence. Ordinary shutdown retains it.
            $this->dispatcher->dispatch($shutdown);
            // A temporary session must not outlive its deletion, so its files go
            // before the row: a failed removal then keeps the row, and with it
            // the retention candidate, instead of an orphan directory that startup
            // recovery would rebuild as a kept session. The dispatch above still
            // needs the directory: it owns the child registry that tells the
            // permanent-deletion listeners which runs to clean up.
            if ($entity->temporary) {
                (new Filesystem())->remove($sessionDir);
            }
            $this->entityManager->remove($entity);
            $this->entityManager->flush();

            return $deleted;
        });

        if (null === $deleted) {
            return;
        }

        // A reentrant deletion invalidates the held publication scope only
        // after SQL commits. Failed deletion must leave its authority intact.
        $this->storageLocks[$sessionId] = false;
        if ($entity->temporary) {
            $this->removeScratchDirectory($sessionId);
        }
        (new Filesystem())->remove(array_unique([$sessionDir, ...$shutdown->payloadDirectories]));
        // Unlike shutdown listeners, extension notifications run only after both
        // local persistence and filesystem deletion have succeeded.
        if (!$draftOnly && false !== $deleted) {
            $this->dispatcher->dispatch($deleted);
        }
    }

    /**
     * Remove a deleted temporary session's scratch directory.
     *
     * Subagents are runs inside the session and share this directory; ordinary
     * sessions keep theirs until the system clears its temp directory. The
     * model owns the contents, so a failure here is logged and never undoes
     * the session's deletion. A path SessionScratchDirectory refused (symlink,
     * another user's) was never this session's to remove.
     */
    private function removeScratchDirectory(string $sessionId): void
    {
        $scratch = $this->resolveScratchDirectory($sessionId);
        if (is_link($scratch) || !is_dir($scratch) || fileowner($scratch) !== posix_geteuid()) {
            return;
        }
        try {
            // Read-only directories the model left would block removal. Only
            // real directories are made writable; links are never followed.
            $directories = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($scratch, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST, \RecursiveIteratorIterator::CATCH_GET_CHILD);
            @chmod($scratch, 0700);
            foreach ($directories as $path => $entry) {
                if ($entry instanceof \SplFileInfo && $entry->isDir() && !$entry->isLink()) {
                    @chmod((string) $path, 0700);
                }
            }
            (new Filesystem())->remove($scratch);
        } catch (IOException|\UnexpectedValueException $exception) {
            // Intentional local degradation: the session is already deleted, and
            // the system's temp cleanup removes what is left.
            $this->logger->warning('scratch_directory.remove_failed', [
                'component' => 'session.scratch',
                'event_type' => 'scratch_directory.remove_failed',
                'run_id' => $sessionId,
                'session_id' => $sessionId,
                'exception' => $exception,
            ]);
        }
    }

    /**
     * Compute the user-visible display title without mutating the DB.
     *
     * Accepts an already-computed prompt preview so the caller avoids
     * duplicate truncation when also storing the preview.
     *
     * Fallback order: name → prompt preview → "Session <id>".
     * The name branch is always taken in normal operation (name is
     * guaranteed non-empty by createSession and updateMetadata); the
     * other branches are defensive only.
     */
    private function resolveDisplayTitle(string $sessionId, string $name, ?string $promptPreview): string
    {
        if ('' !== $name) {
            return $name;
        }

        if (null !== $promptPreview) {
            return $promptPreview;
        }

        return "Session {$sessionId}";
    }

    /**
     * Build a graphene-safe truncated prompt preview via Symfony String.
     *
     * Returns null when the prompt is empty or null.
     */
    private function resolvePromptPreview(?string $prompt): ?string
    {
        if (null === $prompt || '' === $prompt) {
            return null;
        }

        return u($prompt)->truncate(60, '...')->toString();
    }

    /**
     * Generate the initial session name from the first user message.
     *
     * Trims leading/trailing whitespace, collapses internal whitespace/
     * newlines to single spaces, and truncates to 200 characters
     * (grapheme-safe via Symfony String).  Empty/whitespace-only prompts
     * receive the deterministic fallback "Session".
     */
    private function resolveDefaultName(?string $prompt): string
    {
        if (null === $prompt || '' === trim($prompt)) {
            return 'Session';
        }

        $name = u($prompt)
            ->trim()
            ->replaceMatches('/\s+/u', ' ')
            ->truncate(200, '');

        $nameStr = $name->toString();

        if ('' === $nameStr) {
            return 'Session';
        }

        return $nameStr;
    }

    /**
     * Create the session directory exclusively and write an empty canonical event file.
     *
     * Session metadata is the DB row; no metadata.yaml is written.
     * Uses a non-recursive atomic mkdir on the leaf path so an existing
     * orphan directory/file/symlink (or concurrent create winner) fails closed
     * before the events.jsonl write can truncate content.
     */
    private function writeSessionFiles(string $sessionId, string $prompt): void
    {
        unset($prompt);

        $sessionPath = $this->getSessionDir($sessionId);
        $parent = \dirname($sessionPath);

        if (!is_dir($parent) && !@mkdir($parent, 0777, true) && !is_dir($parent)) {
            throw new \RuntimeException(\sprintf('Failed to create sessions parent directory for session "%s" at "%s".', $sessionId, $parent));
        }

        // Atomic exclusive create of the leaf session directory itself.
        if (!@mkdir($sessionPath, 0777)) {
            throw new \RuntimeException(\sprintf('Refusing to create session "%s": path already exists at "%s".', $sessionId, $sessionPath));
        }

        $eventsPath = $this->resolveSessionEventsPath($sessionId);
        file_put_contents($eventsPath, '');

        chmod($eventsPath, 0644);
    }

    /**
     * Fetch a HatfieldSession entity by its string session ID.
     *
     * Only pure-digit hatfield_session ids are valid. Never cast UUID prefixes
     * or other non-numeric labels into the auto-increment primary key.
     */
    private function fetchEntityOrNull(string $sessionId): ?HatfieldSession
    {
        $id = $this->parsePositiveSessionId($sessionId);
        if (null === $id) {
            return null;
        }

        $entity = $this->entityManager->find(HatfieldSession::class, $id);
        if (null === $entity) {
            return null;
        }

        // Mutable session metadata (model/reasoning/name) can change
        // in another process while this EM still holds the identity-map copy.
        // Refresh before returning or mutating so Doctrine dirty-checks against
        // the committed row. Existence/delete use COUNT instead of this helper.
        // If another process deletes the row between find() and refresh(),
        // Doctrine returns the managed entity unchanged.
        $this->entityManager->refresh($entity);

        return $entity;
    }

    /**
     * Parse a public session id into a positive hatfield_session primary key.
     *
     * ctype_digit rejects UUID prefixes like "3d451..." that PHP would
     * otherwise coerce with (int) into an unrelated session primary key.
     */
    private function parsePositiveSessionId(string $sessionId): ?int
    {
        if ('' === $sessionId || !ctype_digit($sessionId)) {
            return null;
        }

        $id = (int) $sessionId;

        return $id > 0 ? $id : null;
    }

    /**
     * Build the base sessions directory path from resolved config.
     *
     * Reads the typed SessionsConfig from AppConfig. In production
     * the path is absolute (resolved by AppConfigLoader). For tests
     * that construct AppConfig directly with a relative path, we resolve
     * against the active project directory.
     */
    private function getSessionsDir(): string
    {
        $path = $this->appConfig->sessions->path;
        $cwd = $this->appConfig->cwd;

        if ('' === $path) {
            $path = $cwd.'/.hatfield/sessions';
        }

        if (!str_starts_with($path, '/')) {
            $path = $cwd.'/'.$path;
        }

        return $path;
    }

    /**
     * Get the full path to a session directory.
     */
    private function getSessionDir(string $sessionId): string
    {
        return $this->getSessionsDir().'/'.$sessionId;
    }

    /**
     * Retrieve the HatfieldSessionRepository from the EntityManager.
     *
     * Lazy accessor avoids a constructor dependency that would force
     * test callers to provide a mockable (non-final) repository.
     */
    private function getRepository(): HatfieldSessionRepository
    {
        $repo = $this->entityManager->getRepository(HatfieldSession::class);
        \assert($repo instanceof HatfieldSessionRepository);

        return $repo;
    }
}
