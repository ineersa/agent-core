<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tool;

use Ineersa\AgentCore\Contract\Tool\ChildLaunchToolName;
use Ineersa\AgentCore\Domain\Message\MessageContentText;
use Ineersa\CodingAgent\Agent\Tool\AgentResumeToolHandler;
use Ineersa\CodingAgent\Agent\Tool\AgentRetrieveTool;
use Ineersa\CodingAgent\Config\OutputCapConfig;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;

use function Amp\delay;
use function Symfony\Component\String\u;

/**
 * Reusable output capping and persistence for text-producing tools.
 *
 * Oversized output is ephemeral runtime material. It is persisted only below
 * the explicit owning run's hashed scope, never in canonical session history.
 */
final class OutputCap
{
    /** Internal allocation guard, independent of the grapheme-based display caps. */
    public const int STREAM_BYTE_LIMIT = 1048576;

    /** File extensions whose dense, document-like output receives the higher cap. */
    private const DOC_EXTENSIONS = ['md', 'txt', 'toon'];

    /**
     * Conventional tool argument keys that identify a filesystem path for cap selection.
     * The first non-empty string wins because tools may expose more than one alias.
     *
     * @var list<string>
     */
    private const array PATH_ARGUMENT_KEYS = ['path', 'file_path', 'file'];

    /**
     * Successful results from these tools are handoff/report documents even without a
     * filesystem path, so they use a synthetic doc-like path for cap selection only.
     *
     * @var list<string>
     */
    private const array DOCUMENT_REPORT_TOOL_NAMES = [ChildLaunchToolName::FORK, ChildLaunchToolName::SUBAGENT, AgentResumeToolHandler::NAME, AgentRetrieveTool::NAME, CodeModeTool::NAME];

    private bool $cleanedUp = false;

    public function __construct(
        private readonly OutputCapConfig $config,
        private readonly LockFactory $lockFactory,
        private readonly LoggerInterface $logger,
        private readonly ToolRuntime $toolRuntime,
    ) {
    }

    /**
     * Returns null when text fits the applicable cap; otherwise persists the full text
     * in the owning run scope and returns the model-facing replacement notice.
     *
     * The optional path chooses the document/default cap. A run ID is required only
     * when persistence is needed, so uncapped output remains side-effect free.
     *
     * @return OutputCapResult|null structured result when capped
     */
    public function capIfNeeded(string $text, ?string $runId, ?string $path = null, ?callable $persist = null): ?OutputCapResult
    {
        $this->maybeCleanup();

        $cap = $this->resolveCap($path);
        $charCount = $this->oversizedCharacterCount($text, $cap);
        if (null === $charCount) {
            return null;
        }

        if (null === $runId || '' === trim($runId)) {
            throw new \LogicException('OutputCap requires a run ID when persisting oversized output.');
        }

        $savedPath = null === $persist ? $this->persist($text, $runId) : $persist(static function ($handle) use ($text): void {
            if (\strlen($text) !== fwrite($handle, $text)) {
                throw new \RuntimeException('Failed to persist capped output.');
            }
        });

        return new OutputCapResult(
            savedPath: $savedPath,
            cap: $cap,
            charCount: $charCount,
            tokenEstimate: (int) ceil($charCount / 4),
            noticeText: $this->buildCappedNotice($text, $cap, $savedPath),
        );
    }

    public function fitsDefaultOutput(string $text): bool
    {
        return $this->fits($text, null);
    }

    /** Whether text fits the cap that applies to the optional path. */
    public function fits(string $text, ?string $path): bool
    {
        return null === $this->oversizedCharacterCount($text, $this->resolveCap($path));
    }

    /** Default-cap notice for output a producer has already retained at the given path. */
    public function cappedNotice(string $fullText, string $savedPath): string
    {
        return $this->buildCappedNotice($fullText, $this->resolveCap(null), $savedPath);
    }

    public function defaultOutputTail(string $text): string
    {
        $cap = $this->resolveCap(null);

        return $cap > 0 ? u($text)->slice(-$cap)->toString() : '';
    }

    /**
     * Whether a native Bash result carries its closed outcome envelope with
     * command output already within the default budget. Bash bounds its text
     * and outcome together, so that outcome does not count toward retention.
     */
    public function isBoundedBashOutcome(mixed $map, bool $isError): bool
    {
        $outcome = $this->bashOutcome($map, $isError);

        return null !== $outcome && ('backgrounded' === $outcome['state'] || $this->fitsDefaultOutput($outcome['output']));
    }

    /**
     * Apply the default budget to the command output of a recognized native Bash
     * result without model-facing text, as recorded by earlier versions.
     * Anything outside the closed, bounded envelope uses the generic result budget.
     *
     * @return array<string, mixed>|null
     */
    public function capBashOutcome(mixed $map, bool $isError, ?string $runId): ?array
    {
        $map = $this->bashOutcome($map, $isError);
        if (null === $map || 'backgrounded' === $map['state']) {
            return $map;
        }
        $output = $map['output'];
        if ($this->fitsDefaultOutput($output)) {
            return $map;
        }
        $path = $map['output_path'];
        if (!$map['output_truncated']) {
            $path = $this->capIfNeeded($output, $runId)?->savedPath;
        }

        return [...$map, 'output' => $this->defaultOutputTail($output), 'output_truncated' => true, 'output_path' => $path];
    }

    /**
     * Retain an already captured stream directly, without staging a second copy.
     *
     * @param resource                                          $stream
     * @param (callable(callable(resource): void): string)|null $persist
     */
    public function retainStream(string $runId, $stream, int $limit, ?callable $persist = null): string
    {
        $write = static function ($handle) use ($stream, $limit): void {
            if ($limit !== stream_copy_to_stream($stream, $handle, $limit)) {
                throw new \RuntimeException('Failed to retain output stream bytes.');
            }
        };

        return null === $persist ? $this->persistUsing($runId, $write) : $persist($write);
    }

    /** @param array<string, mixed> $map */
    public function fitsDocumentMap(array $map, int $ceiling): bool
    {
        return u(MessageContentText::structuredJson($map))->length() <= min($this->config->docCap, $ceiling);
    }

    public function isBoundedChildOmission(mixed $map): bool
    {
        if (!\is_array($map) || true !== ($map['handoff_omitted'] ?? false)
            || !\array_key_exists('handoff', $map) || null !== $map['handoff']
            || !\in_array($map['status'] ?? null, ['completed', 'failed', 'cancelled', 'needs_clarification'], true)
            || [] !== array_diff(array_keys($map), ['artifact_id', 'agent_run_id', 'status', 'handoff', 'handoff_omitted', 'message', 'mode', 'handoff_id', 'retrieval_hint'])) {
            return false;
        }
        foreach (['artifact_id', 'agent_run_id'] as $field) {
            if (!\is_string($map[$field] ?? null) || 1 !== preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $map[$field])) {
                return false;
            }
        }
        foreach (['message', 'retrieval_hint'] as $field) {
            if (\array_key_exists($field, $map) && (!\is_string($map[$field]) || \strlen($map[$field]) > 2048)) {
                return false;
            }
        }
        $id = $map['handoff_id'] ?? null;
        if (null === $id ? 'handoff' !== ($map['mode'] ?? null) :
            ('handoff_history' !== ($map['mode'] ?? null) || !\is_string($id) || 1 !== preg_match('/^[a-f0-9-]{36}$/Di', $id))) {
            return false;
        }

        // Preserve the small retrieval envelope even when the document budget
        // is smaller than the selector itself. Never exempt body or extra fields.
        return \strlen(MessageContentText::structuredJson($map)) <= 4096;
    }

    /**
     * Cap-selection precedence: a real path argument, then synthetic paths for
     * document-report tools (including code_mode success and error text), otherwise
     * the default cap. Other tools' errors intentionally stay at the default cap
     * because they are status envelopes rather than documents.
     * Synthetic paths affect cap selection only and are never persisted or exposed.
     *
     * @param array<string, mixed> $arguments
     */
    public function resolveCapPath(?string $toolName, array $arguments, bool $isError = false): ?string
    {
        $path = $this->extractPathFromArguments($arguments);
        if (null !== $path) {
            return $path;
        }

        if ($isError && CodeModeTool::NAME !== $toolName) {
            return null;
        }

        if ('hatfield_docs' === $toolName) {
            return ('read' === ($arguments['operation'] ?? null)) ? 'hatfield-docs-read.md' : null;
        }

        return null !== $toolName && \in_array($toolName, self::DOCUMENT_REPORT_TOOL_NAMES, true)
            ? 'handoff-report.md'
            : null;
    }

    /**
     * Read follow-ups target the original file, not the rendered saved artifact, so
     * offset/limit and grep remain meaningful without duplicating rendered output.
     * Without an original path, fall back to the generic saved-artifact guidance.
     *
     * @param array<string, mixed> $arguments
     */
    public function buildContextualNotice(?string $toolName, array $arguments, OutputCapResult $capResult): string
    {
        if ('read' !== $toolName || null === ($originalPath = $this->extractPathFromArguments($arguments))) {
            return $capResult->noticeText;
        }

        $originalOffset = $arguments['offset'] ?? null;
        $offset = (\is_int($originalOffset) && $originalOffset > 0) ? $originalOffset : 1;
        $escapedGrepPath = escapeshellarg($originalPath);

        $heading = null === $capResult->byteCount
            ? "[Output capped: {$capResult->charCount} chars (~{$capResult->tokenEstimate} tokens) > {$capResult->cap}-char cap]"
            : "[Output capped: {$capResult->byteCount} bytes > ".self::STREAM_BYTE_LIMIT.'-byte safety limit]';

        return <<<STRING
{$heading}
Saved full output: {$capResult->savedPath}

Next: use a focused follow-up, e.g.
- read(path: "{$originalPath}", offset: {$offset}, limit: 200)
- bash(command: "grep -n -- 'PATTERN' {$escapedGrepPath} | head -50")
Do not repeat the original full read or read the saved output with read.
STRING;
    }

    /**
     * Persist full text unconditionally in the hashed scope owned by the run.
     *
     * The first-use stale fallback runs before persistence, while lifecycle hooks own
     * normal cleanup. Throws when safe scope creation or writing fails.
     *
     * @return string absolute path to the saved file
     */
    public function persist(string $text, string $runId): string
    {
        return $this->persistUsing($runId, static function ($handle) use ($text): void {
            if (\strlen($text) !== fwrite($handle, $text)) {
                throw new \RuntimeException('Failed to write output cap file.');
            }
        });
    }

    /**
     * Capture bounded producer chunks without materializing oversized output.
     * Small output follows the ordinary character-cap processor unchanged.
     * The compact envelope travels through the normal tool-result path; the
     * artifact bytes never enter the executor, serializer or canonical history.
     *
     * @param iterable<string> $chunks
     *
     * @return string|array{output_cap: array{saved_path: string, byte_count: int}}
     */
    public function capture(iterable $chunks, ?string $runId, ?callable $persist = null): string|array
    {
        $stream = fopen('php://temp/maxmemory:'.self::STREAM_BYTE_LIMIT, 'w+b');
        if (false === $stream) {
            throw new \RuntimeException('Failed to open output capture stream.');
        }
        try {
            $bytes = 0;
            foreach ($chunks as $chunk) {
                if (\strlen($chunk) !== fwrite($stream, $chunk)) {
                    throw new \RuntimeException('Failed to capture tool output.');
                }
                $bytes += \strlen($chunk);
            }
            rewind($stream);
            if ($bytes <= self::STREAM_BYTE_LIMIT) {
                $text = stream_get_contents($stream);
                if (false === $text) {
                    throw new \RuntimeException('Failed to read captured tool output.');
                }

                return $text;
            }
            if (null === $runId || '' === trim($runId)) {
                throw new \LogicException('OutputCap requires a run ID when persisting oversized output.');
            }
            $savedPath = $this->retainStream($runId, $stream, $bytes, $persist);

            return ['output_cap' => ['saved_path' => $savedPath, 'byte_count' => $bytes]];
        } finally {
            fclose($stream);
        }
    }

    /**
     * First-use crash/orphan fallback. It only considers exact legacy files and
     * exact hashed run scopes, never unknown root entries or symlinks.
     */
    public function cleanup(): void
    {
        $root = realpath($this->config->storageDir);
        if (false === $root || !is_dir($root)) {
            return;
        }

        $cutoff = time() - $this->config->retentionSeconds;
        try {
            foreach (new \DirectoryIterator($root) as $entry) {
                if ($entry->isDot() || $entry->isLink() || $entry->getMTime() >= $cutoff) {
                    continue;
                }

                $name = $entry->getFilename();
                if ($entry->isFile() && 1 === preg_match('/^\d{8}-[a-f0-9]{16}\.txt$/', $name)) {
                    if (!@unlink($entry->getPathname())) {
                        $this->logCleanupFailure('stale_fallback', new \RuntimeException('Failed to remove stale legacy output cap artifact.'));
                    }

                    continue;
                }

                if (!$entry->isDir() || 1 !== preg_match('/^run-[a-f0-9]{64}$/', $name)) {
                    continue;
                }

                $lock = $this->scopeLock($root, $name);
                if (!$lock->acquire(false)) {
                    continue;
                }

                try {
                    $this->removeOwnedScope($entry->getPathname());
                } catch (\Throwable $exception) {
                    $this->logCleanupFailure('stale_fallback', $exception);
                } finally {
                    $lock->release();
                }
            }
        } catch (\Throwable $exception) {
            $this->logCleanupFailure('stale_fallback', $exception);
        }
    }

    /**
     * Idempotently remove the exact scope owned by one run. Failures are
     * intentionally contained and logged so controller shutdown can release
     * ownership while a future start retries the artifact cleanup.
     */
    public function cleanupRun(string $runId, string $phase): void
    {
        $canonicalRoot = $this->canonicalStorageRoot();
        if (null === $canonicalRoot) {
            $this->logCleanupCompleted($phase, 0, 0);

            return;
        }

        $scopeName = $this->scopeName($runId);
        $lock = $this->scopeLock($canonicalRoot, $scopeName);

        try {
            // Session cleanup must finish even if the ambient tool is cancelled.
            while (!$lock->acquire(false)) {
                delay(0.02);
            }
            [$files, $bytes] = $this->removeOwnedScope($canonicalRoot.'/'.$scopeName);
            $this->logCleanupCompleted($phase, $files, $bytes);
        } catch (\Throwable $exception) {
            $this->logCleanupFailure($phase, $exception);
        } finally {
            $lock->release();
        }
    }

    /**
     * The map when it is a closed native Bash outcome envelope.
     *
     * @return array{state: 'backgrounded', pid: int}|array{state: 'completed', output: string, exit_code: int, pid: int, output_truncated: bool, output_path: string|null}|null
     */
    private function bashOutcome(mixed $map, bool $isError): ?array
    {
        if (!\is_array($map)) {
            return null;
        }
        $pid = $map['pid'] ?? null;
        if (!\is_int($pid) || $pid < 1 || $pid > 2147483647) {
            return null;
        }
        if ('backgrounded' === ($map['state'] ?? null)) {
            return !$isError && 2 === \count($map) ? ['state' => 'backgrounded', 'pid' => $pid] : null;
        }
        $output = $map['output'] ?? null;
        $exit = $map['exit_code'] ?? null;
        $truncated = $map['output_truncated'] ?? null;
        if ('completed' !== ($map['state'] ?? null) || 6 !== \count($map)
            || !\array_key_exists('output_path', $map) || !\is_string($output)
            || !\is_int($exit) || $exit < 0 || $exit > 255 || $isError !== (0 !== $exit) || !\is_bool($truncated)) {
            return null;
        }
        $path = $map['output_path'];
        if ($truncated ? !\is_string($path) || \strlen($path) > 4096 || !str_starts_with($path, '/') || 0 !== preg_match('/[\x00-\x1f\x7f]/u', $path) : null !== $path) {
            return null;
        }

        return ['state' => 'completed', 'output' => $output, 'exit_code' => $exit, 'pid' => $pid, 'output_truncated' => $truncated, 'output_path' => $path];
    }

    private function oversizedCharacterCount(string $text, int $cap): ?int
    {
        // Bytes bound grapheme count from above. Malformed short output must
        // still follow UnicodeString's refusal path.
        if (\strlen($text) <= $cap && mb_check_encoding($text, 'UTF-8')) {
            return null;
        }
        $count = u($text)->length();

        return $count > $cap ? $count : null;
    }

    /** @param callable(resource): void $write */
    private function persistUsing(string $runId, callable $write): string
    {
        $this->maybeCleanup();
        $canonicalRoot = $this->ensureStorageDirectory();
        $scopeName = $this->scopeName($runId);
        $lock = $this->scopeLock($canonicalRoot, $scopeName);

        try {
            // Completed handler results survive late cancellation when persistence
            // is immediately available. Only a contended wait is cancellable.
            $waited = false;
            while (!$lock->acquire(false)) {
                $waited = true;
                $this->toolRuntime->checkpoint();
                delay(0.02);
                $this->toolRuntime->checkpoint();
            }
            if ($waited) {
                $this->toolRuntime->checkpoint();
            }
            $canonicalScope = $this->ensureScopeDirectory($canonicalRoot, $scopeName);
            $filePath = $canonicalScope.'/'.bin2hex(random_bytes(16)).'.txt';
            $handle = @fopen($filePath, 'xb');
            if (false === $handle) {
                throw new \RuntimeException('Failed to write output cap file.');
            }
            try {
                $write($handle);
            } finally {
                fclose($handle);
            }

            return $filePath;
        } finally {
            $lock->release();
        }
    }

    /** @param array<string, mixed> $arguments */
    private function extractPathFromArguments(array $arguments): ?string
    {
        foreach (self::PATH_ARGUMENT_KEYS as $key) {
            $value = $arguments[$key] ?? null;
            if (\is_string($value) && '' !== $value) {
                return $value;
            }
        }

        return null;
    }

    /**
     * Run the 24-hour stale fallback once on first use rather than during container
     * construction, because cleanup performs filesystem I/O.
     */
    private function maybeCleanup(): void
    {
        if ($this->cleanedUp) {
            return;
        }

        $this->cleanedUp = true;
        $this->cleanup();
    }

    private function scopeName(string $runId): string
    {
        return 'run-'.hash('sha256', $runId);
    }

    private function scopeLock(string $canonicalRoot, string $scopeName): LockInterface
    {
        return $this->lockFactory->createLock('output-cap:'.hash('sha256', $canonicalRoot.'/'.$scopeName));
    }

    private function ensureStorageDirectory(): string
    {
        $root = $this->config->storageDir;
        if (!is_dir($root) && !@mkdir($root, 0750, true) && !is_dir($root)) {
            throw new \RuntimeException('Failed to create output cap storage directory.');
        }

        $canonicalRoot = $this->canonicalStorageRoot();
        if (null === $canonicalRoot) {
            throw new \RuntimeException('Refusing unsafe output cap storage directory.');
        }

        return $canonicalRoot;
    }

    private function canonicalStorageRoot(): ?string
    {
        $canonicalRoot = realpath($this->config->storageDir);

        return false !== $canonicalRoot && is_dir($canonicalRoot) ? $canonicalRoot : null;
    }

    /** @return string canonical scope directory */
    private function ensureScopeDirectory(string $canonicalRoot, string $scopeName): string
    {
        $scope = $canonicalRoot.'/'.$scopeName;
        if (is_link($scope)) {
            throw new \RuntimeException('Refusing unsafe output cap scope.');
        }
        if (file_exists($scope) && !is_dir($scope)) {
            throw new \RuntimeException('Refusing non-directory output cap scope.');
        }
        if (!is_dir($scope) && !@mkdir($scope, 0750) && !is_dir($scope)) {
            throw new \RuntimeException('Failed to create output cap run scope.');
        }

        $canonicalScope = realpath($scope);
        if (false === $canonicalScope || \dirname($canonicalScope) !== $canonicalRoot) {
            throw new \RuntimeException('Refusing output cap scope outside configured root.');
        }

        return $canonicalScope;
    }

    /** @return array{0: int, 1: int} removed file count and bytes */
    private function removeOwnedScope(string $scope): array
    {
        if (!file_exists($scope) && !is_link($scope)) {
            return [0, 0];
        }
        if (is_link($scope)) {
            if (!@unlink($scope)) {
                throw new \RuntimeException('Failed to remove output cap scope symlink.');
            }

            return [1, 0];
        }
        if (!is_dir($scope)) {
            throw new \RuntimeException('Refusing non-directory output cap cleanup scope.');
        }

        $canonicalRoot = realpath($this->config->storageDir);
        $canonicalScope = realpath($scope);
        if (false === $canonicalRoot || false === $canonicalScope || \dirname($canonicalScope) !== $canonicalRoot) {
            throw new \RuntimeException('Refusing unsafe output cap cleanup scope.');
        }

        $files = 0;
        $bytes = 0;
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($canonicalScope, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $entry) {
            $path = $entry->getPathname();
            if ($entry->isLink()) {
                if (!@unlink($path)) {
                    throw new \RuntimeException('Failed to remove output cap symlink occupant.');
                }
                ++$files;

                continue;
            }
            if ($entry->isFile()) {
                $bytes += $entry->getSize();
                if (!@unlink($path)) {
                    throw new \RuntimeException('Failed to remove output cap artifact.');
                }
                ++$files;

                continue;
            }
            if ($entry->isDir() && !@rmdir($path)) {
                throw new \RuntimeException('Failed to remove output cap nested directory.');
            }
        }

        if (!@rmdir($canonicalScope)) {
            throw new \RuntimeException('Failed to remove output cap scope directory.');
        }

        return [$files, $bytes];
    }

    private function resolveCap(?string $path): int
    {
        if (null === $path) {
            return $this->config->defaultCap;
        }

        $lowerPath = strtolower($path);
        foreach (self::DOC_EXTENSIONS as $ext) {
            if (str_ends_with($lowerPath, '.'.$ext)) {
                return $this->config->docCap;
            }
        }

        return $this->config->defaultCap;
    }

    private function logCleanupCompleted(string $phase, int $files, int $bytes): void
    {
        $this->logger->info('output_cap.session_cleanup_completed', [
            'component' => 'tool.output_cap',
            'event_type' => 'output_cap.session_cleanup_completed',
            'lifecycle_phase' => $phase,
            'removed_file_count' => $files,
            'removed_bytes' => $bytes,
        ]);
    }

    private function logCleanupFailure(string $phase, \Throwable $exception): void
    {
        $this->logger->warning('output_cap.session_cleanup_failed', [
            'component' => 'tool.output_cap',
            'event_type' => 'output_cap.session_cleanup_failed',
            'lifecycle_phase' => $phase,
            'failure_kind' => 'operation_exception',
            'exception_class' => $exception::class,
        ]);
    }

    /**
     * Generic guidance for non-read tools. Read callers use buildContextualNotice()
     * to direct follow-ups to their original file instead of this saved artifact.
     */
    private function buildCappedNotice(string $fullText, int $cap, string $savedPath): string
    {
        $charCount = u($fullText)->length();
        $tokenEstimate = (int) ceil($charCount / 4);
        $escapedGrepPath = escapeshellarg($savedPath);
        $jsonPath = json_encode($savedPath, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR);

        return \sprintf(
            "[Output capped: %d chars (~%d tokens) > %d-char cap]\n".
            "Saved full output: %s\n\n".
            "Next: inspect the saved output, e.g.\n".
            "- read(path: %s, offset: 1, limit: 200)\n".
            "- bash(command: \"grep -n -- 'PATTERN' %s | head -50\")\n".
            'Do not rerun the original command or read the saved output without offset+limit.',
            $charCount, $tokenEstimate, $cap, $savedPath, $jsonPath, $escapedGrepPath,
        );
    }
}
