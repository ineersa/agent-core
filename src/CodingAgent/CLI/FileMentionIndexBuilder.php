<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\CLI;

use Ineersa\CodingAgent\CLI\DTO\FileMentionIndexEntryDTO;
use Ineersa\CodingAgent\Config\AppConfig;
use Ineersa\Tui\Completion\FileMentionIndexReader;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Finder\SplFileInfo as FinderSplFileInfo;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\Process\Exception\ProcessStartFailedException;
use Symfony\Component\Process\Process;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

/**
 * Builds a JSONL index for `@` file-mention completion.
 *
 * This is intentionally NOT run in the TUI input hot path. Symfony
 * Scheduler calls {@see self::refreshScheduled()} every minute; operators
 * may rebuild immediately through {@see CompletionFileIndexRefreshCommand}.
 * Outside Git, scheduled refresh and TUI reads require explicit opt-in.
 * In eligible directories an existing readable index is used immediately by
 * {@see FileMentionIndexReader}; a missing first-ever index yields empty
 * `@` suggestions until a refresh succeeds (ponytail: no ad-hoc
 * background process).
 *
 * Every open controller runs its own scheduler, so several schedulers tick
 * on the same checkout. A scheduled refresh skips the scan when the index
 * was published less than {@see self::SCHEDULED_COALESCE_SECONDS} ago, so
 * near-simultaneous ticks share one rebuild. The window is far shorter
 * than the one-minute period: a scheduler's own regular tick is never skipped, and
 * a skip leaves the index untouched, so it never delays the next rebuild.
 * The check runs under the build lock, before any scan or temporary
 * output. After that window, unchanged bytes need no publication.
 * Manual builds always rebuild.
 *
 * Enumeration strategy:
 *   - Git worktrees that are not themselves ignored by a parent repo:
 *     stream `git ls-files --cached --others --exclude-standard -z`
 *     (argv Process, no shell). Nested `.gitignore`, `.git/info/exclude`,
 *     and global excludes are honored by Git itself. Parent directories are
 *     inferred from file paths. Git runtime failures fail the atomic
 *     build cleanly so the previous index is preserved.
 *   - Non-Git roots, missing Git, or a CWD ignored by a parent repository:
 *     bounded Symfony Finder with explicit pre-prune of noisy trees.
 *     `ignoreVCSIgnored(true)` is best-effort output filtering only and
 *     is never relied on for directory pruning.
 *
 * Explicit noisy filters (applied to Git results too, because `--cached`
 * can still surface tracked files under those names):
 *   - path components named `.git`, `vendor`, `node_modules`, `var`
 *   - `.hatfield/sessions`, `.hatfield/tmp`, `.hatfield/cache`,
 *     and `.hatfield/cache-*` trees at any nesting
 *
 * Locking uses Symfony Lock (injected {@see LockFactory}) with a
 * named lock keyed by the index path hash. Non-blocking acquire
 * prevents concurrent builds without hand-rolled lock files.
 *
 * Atomic-write strategy:
 *   1. Acquire a non-blocking named lock via LockFactory.
 *   2. Compare scheduled output as it streams. Only on a difference,
 *      copy the matching prefix and write the remaining entries to a sibling.
 *   3. fflush and close.
 *   4. rename(tmp, target) — atomic on the same filesystem.
 *   5. Release lock.
 *
 * The temp file + rename is written by hand on purpose. Do not replace it
 * with Symfony Filesystem::dumpFile() or PHP tempnam(): both pick the temp
 * location themselves and silently fall back to the system temp directory
 * when the temp file cannot be created beside the index (directory not
 * writable, disk full, out of inodes). If that directory is on another
 * filesystem, rename() degrades to copy-then-unlink over the live index,
 * which is not atomic and can leave readers a truncated index. dumpFile()
 * also writes through a symlinked index path instead of replacing the link.
 * Keeping the temp file beside the index means a build that cannot create
 * it fails and leaves the previous index untouched.
 *
 * Caps the output to prevent pathological repos from producing
 * unusably large index files. MAX_ENTRIES counts files and inferred
 * directories and bounds dedupe memory for parent directories.
 */
#[AsPeriodicTask(frequency: 60, schedule: 'default', method: 'refreshScheduled')]
final class FileMentionIndexBuilder
{
    private const int MAX_ENTRIES = 50_000;

    /** Seconds after a publication during which scheduled refreshes reuse it. */
    private const int SCHEDULED_COALESCE_SECONDS = 5;

    private const int STDERR_DIAGNOSTIC_LIMIT = 512;

    /** @var list<string> */
    private const array NOISY_BASENAME_DIRS = [
        '.git',
        'vendor',
        'node_modules',
        'var',
    ];

    /** @var list<string>|null */
    private readonly ?array $excludeDirs;

    /**
     * @param string            $cwd         Project root to scan
     * @param string            $indexPath   Target JSONL path
     * @param LoggerInterface   $logger      Logger for diagnostic events (autowired by DI)
     * @param LockFactory       $lockFactory Lock factory for build exclusion (autowired by DI)
     * @param list<string>|null $excludeDirs Directories to exclude (replaces built-in defaults when provided)
     * @param ClockInterface    $clock       Wall clock compared with the index modification time
     */
    public function __construct(
        private readonly string $cwd,
        private readonly string $indexPath,
        private readonly LoggerInterface $logger,
        private readonly LockFactory $lockFactory,
        ?array $excludeDirs = null,
        private readonly ClockInterface $clock = new Clock(),
        private readonly bool $indexNonGit = false,
    ) {
        $this->excludeDirs = $excludeDirs;
    }

    public static function fromAppConfig(AppConfig $config, string $indexPath, LoggerInterface $logger, LockFactory $lockFactory): self
    {
        return new self($config->cwd, $indexPath, $logger, $lockFactory, indexNonGit: $config->fileMentions->indexNonGit);
    }

    public function isAutomaticIndexEnabled(): bool
    {
        return $this->indexNonGit || $this->isInsideGitWorkTree();
    }

    /**
     * Scheduler entry point: refresh unless another scheduler just published.
     *
     * @throws \RuntimeException the original build failure, after logging it,
     *                           so the Scheduler records the failed run
     */
    public function refreshScheduled(): void
    {
        $this->refresh(scheduled: true);
    }

    /**
     * Build the index and log the outcome.
     *
     * @param bool $scheduled reuse a publication from the coalescing window
     *                        and rethrow build failures after logging them
     *
     * @return bool false when the scan or atomic write failed
     *
     * @throws \RuntimeException the original build failure when $scheduled
     */
    public function refresh(bool $scheduled = false): bool
    {
        try {
            $count = $this->build($scheduled);
        } catch (FileMentionIndexLockHeldException $e) {
            // Lock held by another instance — no-op, not an error.
            $this->logger->info(
                'File mention index: refresh skipped, lock held by concurrent builder.',
                [
                    'component' => 'file_mention_index',
                    'event_type' => 'file_mention_index.refresh_lock_held',
                    'message' => $e->getMessage(),
                ],
            );

            return true;
        } catch (\RuntimeException $e) {
            $this->logger->error(
                'File mention index refresh failed: {message}',
                [
                    'component' => 'file_mention_index',
                    'event_type' => 'file_mention_index.refresh_failed',
                    'message' => $e->getMessage(),
                ],
            );

            if ($scheduled) {
                throw $e;
            }

            return false;
        }

        if (null === $count) {
            return true;
        }

        $this->logger->info(
            'File mention index refreshed: {entry_count} entries written.',
            [
                'component' => 'file_mention_index',
                'event_type' => 'file_mention_index.refresh_completed',
                'entry_count' => $count,
            ],
        );

        return true;
    }

    /**
     * Build (or refresh) the file mention index atomically.
     *
     * @return int|null number of entries written, or null when a scheduled
     *                  refresh was disabled or reused the current index
     *
     * @throws \RuntimeException when the scan or atomic write fails
     *                           after the lock is acquired — caller should log and
     *                           retry later
     */
    public function build(bool $scheduled = false): ?int
    {
        $insideGit = $this->isInsideGitWorkTree();
        if ($scheduled && !$insideGit && !$this->indexNonGit) {
            return null;
        }

        $lock = $this->acquireLock();

        if (null === $lock) {
            throw new FileMentionIndexLockHeldException();
        }

        try {
            // Checked under the lock so a build that just finished elsewhere
            // is visible, and before any scan or temporary output.
            if ($scheduled && $this->wasPublishedRecently()) {
                $this->logger->info(
                    'File mention index: scheduled refresh skipped, index was published within {window_seconds} seconds.',
                    [
                        'component' => 'file_mention_index',
                        'event_type' => 'file_mention_index.refresh_coalesced',
                        'window_seconds' => self::SCHEDULED_COALESCE_SECONDS,
                    ],
                );

                return null;
            }

            return $this->scanAndWrite($scheduled, $this->indexLines($insideGit));
        } catch (\RuntimeException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new \RuntimeException("File mention index build failed: {$e->getMessage()}", previous: $e);
        } finally {
            $lock->release();
        }
    }

    // ─── Internal ──────────────────────────────────────────────────

    /**
     * True when the index was replaced less than the coalescing window ago.
     * A modification time in the future does not count, so a skewed or
     * tampered timestamp cannot suppress refreshes indefinitely.
     */
    private function wasPublishedRecently(): bool
    {
        // Another scheduler process replaces the index; drop this
        // long-lived process's cached stat before reading it.
        clearstatcache(true, $this->indexPath);
        if (is_link($this->indexPath)) {
            return false;
        }
        $publishedAt = @filemtime($this->indexPath);
        if (false === $publishedAt) {
            return false;
        }

        $age = $this->clock->now()->getTimestamp() - $publishedAt;

        return $age >= 0 && $age < self::SCHEDULED_COALESCE_SECONDS;
    }

    /** @param \Generator<int, string, void, int> $lines */
    private function scanAndWrite(bool $scheduled, \Generator $lines): ?int
    {
        // Compare against a regular file only. A link must be replaced, never followed.
        // An index that cannot be opened is not compared: this scan replaces it.
        $current = $scheduled && !is_link($this->indexPath) && is_file($this->indexPath)
            ? @fopen($this->indexPath, 'rb') : false;
        $matched = 0;
        try {
            if (false !== $current) {
                while ($lines->valid()) {
                    $line = $lines->current();
                    if (fread($current, \strlen($line)) !== $line) {
                        break;
                    }
                    $matched += \strlen($line);
                    $lines->next();
                }
                if (!$lines->valid() && $matched === (fstat($current)['size'] ?? null)) {
                    $this->logger->debug('File mention index unchanged.', [
                        'component' => 'file_mention_index',
                        'event_type' => 'file_mention_index.refresh_unchanged',
                    ]);

                    return null;
                }
            }

            // Continue the same scan at the first differing line. A shorter
            // candidate may consist entirely of the already matched prefix.
            $this->publish($lines, $current, $matched);

            return $lines->getReturn();
        } finally {
            if (false !== $current) {
                fclose($current);
            }
        }
    }

    /**
     * @param \Generator<int, string, void, int> $lines
     * @param resource|false                     $current
     */
    private function publish(\Generator $lines, $current, int $matched): void
    {
        $tmpPath = $this->indexPath.'.tmp.'.getmypid().'.'.hrtime(true);
        (new Filesystem())->mkdir(\dirname($tmpPath), 0755);
        error_clear_last();
        $handle = @fopen($tmpPath, 'xb');
        if (false === $handle) {
            throw new \RuntimeException(rtrim(\sprintf('Cannot open temp index file "%s" for writing: %s', $tmpPath, error_get_last()['message'] ?? ''), ': '));
        }

        try {
            try {
                if (false !== $current && $matched > 0 && (!rewind($current) || stream_copy_to_stream($current, $handle, $matched) !== $matched)) {
                    throw new \RuntimeException("Failed to copy matched index prefix to '{$tmpPath}'.");
                }
                while ($lines->valid()) {
                    $line = $lines->current();
                    if (fwrite($handle, $line) !== \strlen($line)) {
                        throw new \RuntimeException("Failed to write temp index file '{$tmpPath}'.");
                    }
                    $lines->next();
                }
                if (!fflush($handle)) {
                    throw new \RuntimeException('Failed to flush buffered writes for file mention index.');
                }
            } finally {
                fclose($handle);
            }

            error_clear_last();
            if (!@rename($tmpPath, $this->indexPath)) {
                throw new \RuntimeException(rtrim(\sprintf('Failed to atomically move file mention index from "%s" to "%s": %s', $tmpPath, $this->indexPath, error_get_last()['message'] ?? ''), ': '));
            }
        } catch (\Throwable $e) {
            @unlink($tmpPath);

            throw $e;
        }
    }

    /** @return \Generator<int, string, void, int> */
    private function indexLines(bool $insideGit): \Generator
    {
        $count = 0;
        foreach ($this->scanEntries($insideGit) as $entry) {
            if ($count >= self::MAX_ENTRIES) {
                break;
            }
            $line = json_encode([
                'path' => $entry->path,
                'dir' => $entry->isDirectory,
            ], \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);
            if (false !== $line) {
                ++$count;
                yield $line."\n";
            }
        }

        return $count;
    }

    /**
     * @return \Generator<FileMentionIndexEntryDTO>
     */
    private function scanEntries(bool $insideGit): \Generator
    {
        // Parent-ignored scratch CWDs (e.g. var/tmp/test-*) must use Finder
        // so their own files are indexed; Git would otherwise report empty.
        if ($insideGit && !$this->isCwdVcsIgnored()) {
            yield from $this->scanGitEntries();

            return;
        }

        yield from $this->scanFinderEntries($insideGit);
    }

    /**
     * Stream Git's non-ignored tracked + untracked files and infer directories.
     *
     * @return \Generator<FileMentionIndexEntryDTO>
     */
    private function scanGitEntries(): \Generator
    {
        $process = new Process([
            'git',
            '-C',
            $this->cwd,
            'ls-files',
            '--cached',
            '--others',
            '--exclude-standard',
            '-z',
        ]);

        try {
            $process->start();
        } catch (ProcessStartFailedException $e) {
            throw new \RuntimeException(\sprintf('Failed to start git ls-files for file mention index (cwd=%s).', $this->cwd), 0, $e);
        }

        $emittedDirs = [];
        $count = 0;
        $carry = '';
        $capturedStderr = '';

        try {
            foreach ($process->getIterator() as $type => $buffer) {
                if ('' === $buffer) {
                    continue;
                }

                if (Process::ERR === $type) {
                    $this->appendBoundedDiagnostic($capturedStderr, $buffer);

                    continue;
                }

                if (Process::OUT !== $type) {
                    continue;
                }

                $carry .= $buffer;
                while (false !== ($nulPos = strpos($carry, "\0"))) {
                    $path = substr($carry, 0, $nulPos);
                    $carry = substr($carry, $nulPos + 1);

                    if ('' === $path) {
                        continue;
                    }

                    $path = str_replace('\\', '/', $path);
                    if (str_starts_with($path, './')) {
                        $path = substr($path, 2);
                    }

                    if ($this->isNoisyRelativePath($path)) {
                        continue;
                    }

                    foreach ($this->parentDirectoryPaths($path) as $dirPath) {
                        if (isset($emittedDirs[$dirPath])) {
                            continue;
                        }

                        if ($this->isNoisyRelativePath($dirPath)) {
                            continue;
                        }

                        if ($count >= self::MAX_ENTRIES) {
                            return;
                        }

                        $emittedDirs[$dirPath] = true;
                        yield new FileMentionIndexEntryDTO(
                            path: $dirPath,
                            isDirectory: true,
                        );
                        ++$count;
                    }

                    if ($count >= self::MAX_ENTRIES) {
                        return;
                    }

                    yield new FileMentionIndexEntryDTO(
                        path: $path,
                        isDirectory: false,
                    );
                    ++$count;
                }
            }

            $exitCode = $process->getExitCode();
            if (0 !== $exitCode) {
                throw new \RuntimeException(\sprintf('git ls-files failed while building file mention index (cwd=%s, exit_code=%d, error_output=%s).', $this->cwd, $exitCode ?? -1, trim($capturedStderr)));
            }
        } finally {
            if ($process->isRunning()) {
                $process->stop(0);
            }
        }
    }

    /**
     * Bounded Finder fallback for non-Git roots / parent-ignored CWDs.
     *
     * @return \Generator<FileMentionIndexEntryDTO>
     */
    private function scanFinderEntries(bool $insideGit): \Generator
    {
        $excludeDirs = $this->excludeDirs ?? self::defaultExcludeDirs();

        $finder = Finder::create()
            ->in($this->cwd)
            ->ignoreVCS(true)
            ->ignoreUnreadableDirs(true)
            ->ignoreDotFiles(false)
            ->exclude($excludeDirs)
            // Pre-prune noisy trees before RecursiveIteratorIterator descent.
            // ignoreVCSIgnored only filters after traversal and must not be
            // the sole protection against huge generated trees.
            ->filter(
                function (\SplFileInfo $info) use ($insideGit): bool {
                    $name = $info->getFilename();
                    if (!$insideGit && $info->isDir() && (str_starts_with($name, '.') || \in_array($name, ['__pycache__', 'coverage'], true))) {
                        return false;
                    }

                    $relative = $info instanceof FinderSplFileInfo
                        ? $info->getRelativePathname()
                        : $info->getFilename();
                    $relative = str_replace('\\', '/', $relative);

                    return !$this->isNoisyRelativePath($relative);
                },
                prune: true,
            )
        ;

        // ignoreVCSIgnored(true) is best-effort output filtering only.
        // When the CWD itself is VCS-ignored by a parent repository,
        // skip it so the entire tree is not empty.
        if (!$this->isCwdVcsIgnored()) {
            try {
                $finder->ignoreVCSIgnored(true);
            } catch (\Throwable $e) {
                // Intentional local degradation: .gitignore-aware filtering
                // failed — fall back to explicit excludes only.
                $this->logger->info(
                    'File mention index: ignoreVCSIgnored unavailable, falling back to explicit excludes.',
                    [
                        'component' => 'file_mention_index',
                        'event_type' => 'file_mention_index.vcs_ignored_unavailable',
                        'message' => $e->getMessage(),
                    ],
                );
            }
        } else {
            $this->logger->info(
                'File mention index: CWD is itself VCS-ignored, skipping ignoreVCSIgnored to avoid excluding all files; explicit excludes handle noisy dirs.',
                [
                    'component' => 'file_mention_index',
                    'event_type' => 'file_mention_index.cwd_vcs_ignored',
                    'cwd' => $this->cwd,
                ],
            );
        }

        foreach ($finder as $splFileInfo) {
            $realPath = $splFileInfo->getRealPath();

            if (false === $realPath) {
                continue;
            }

            $relativePath = $this->toRelativePath($realPath);

            if (null === $relativePath) {
                continue;
            }

            if ($this->isNoisyRelativePath($relativePath)) {
                continue;
            }

            yield new FileMentionIndexEntryDTO(
                path: $relativePath,
                isDirectory: $splFileInfo->isDir(),
            );
        }
    }

    /**
     * True when path should never appear in the mention index.
     *
     * Matches whole path components only — `src/vendorish.php` is kept;
     * `tools/phar/vendor/pkg/x.php` is dropped.
     */
    private function isNoisyRelativePath(string $relativePath): bool
    {
        $relativePath = str_replace('\\', '/', $relativePath);
        $relativePath = trim($relativePath, '/');
        if ('' === $relativePath) {
            return false;
        }

        $parts = explode('/', $relativePath);
        $count = \count($parts);

        for ($i = 0; $i < $count; ++$i) {
            $part = $parts[$i];
            if ('' === $part) {
                continue;
            }

            if (\in_array($part, self::NOISY_BASENAME_DIRS, true)) {
                return true;
            }

            if ('.hatfield' === $part && ($i + 1) < $count) {
                $next = $parts[$i + 1];
                if ('sessions' === $next || 'tmp' === $next || 'cache' === $next || str_starts_with($next, 'cache-')) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private function parentDirectoryPaths(string $filePath): array
    {
        $filePath = str_replace('\\', '/', $filePath);
        $parent = \dirname($filePath);
        if ('.' === $parent || '' === $parent) {
            return [];
        }

        $segments = explode('/', $parent);
        $dirs = [];
        $accum = '';
        foreach ($segments as $segment) {
            if ('' === $segment) {
                continue;
            }
            $accum = '' === $accum ? $segment : $accum.'/'.$segment;
            $dirs[] = $accum;
        }

        return $dirs;
    }

    /**
     * Convert an absolute filesystem path to a relative path from CWD.
     *
     * Returns null when the path is outside the CWD (symlink escape
     * or abnormal Finder behaviour).
     */
    private function toRelativePath(string $absolutePath): ?string
    {
        $cwd = rtrim($this->cwd, '/').'/';

        if (!str_starts_with($absolutePath, $cwd)) {
            return null;
        }

        $relative = substr($absolutePath, \strlen($cwd));

        // Normalise directory separators to forward slashes.
        return str_replace('\\', '/', $relative);
    }

    /**
     * Basename / relative excludes for Finder fallback only.
     * Git enumeration applies {@see isNoisyRelativePath()} instead.
     *
     * @return list<string>
     */
    private static function defaultExcludeDirs(): array
    {
        return [
            '.git',
            'vendor',
            'node_modules',
            'var',
            '.hatfield/sessions',
            '.hatfield/tmp',
            '.hatfield/cache',
        ];
    }

    /**
     * Acquire a named lock keyed by the index path.
     *
     * Uses non-blocking acquire (false) so a scheduler refresh
     * immediately returns null without waiting behind an in-progress
     * index build — it does not pile up blocked workers.
     *
     * @return LockInterface|null acquired lock, or null when already held
     */
    private function acquireLock(): ?LockInterface
    {
        // Hash the index path to create a stable, short resource name
        // that is safe for lock backends without character restrictions.
        $resourceKey = 'file_mention_index.'.hash('xxh32', $this->indexPath);

        $lock = $this->lockFactory->createLock($resourceKey, ttl: 300.0);

        if (!$lock->acquire(false)) {
            return null;
        }

        return $lock;
    }

    /**
     * True when cwd is inside a Git worktree (including linked worktrees
     * where `.git` is a file). False when Git is missing or cwd is not a worktree.
     */
    private function isInsideGitWorkTree(): bool
    {
        $process = new Process([
            'git',
            '-C',
            $this->cwd,
            'rev-parse',
            '--is-inside-work-tree',
        ]);

        try {
            $process->run();
        } catch (\Throwable $exception) {
            $this->logger->warning('File mention index: git worktree probe failed — assuming not inside a worktree.', [
                'component' => 'file_mention_index',
                'event_type' => 'file_mention_index.git_worktree_probe_failed',
                'cwd' => $this->cwd,
                'error_class' => $exception::class,
                'error_message' => $exception->getMessage(),
            ]);

            return false;
        }

        return 0 === $process->getExitCode()
            && 'true' === trim($process->getOutput());
    }

    /**
     * Check whether the CWD is itself ignored by a parent git repository's
     * .gitignore rules.
     *
     * When true, Git enumeration would yield nothing useful for the CWD,
     * and Finder's ignoreVCSIgnored would exclude every file. Callers fall
     * back to explicit-exclude Finder indexing of the CWD's own tree.
     *
     * Uses argv Process (`git -C <cwd> check-ignore .`) which exits 0 when
     * the path matches any gitignore rule.
     */
    private function isCwdVcsIgnored(): bool
    {
        $process = new Process([
            'git',
            '-C',
            $this->cwd,
            'check-ignore',
            '.',
        ]);

        try {
            $process->run();
        } catch (\Throwable $exception) {
            $this->logger->warning('File mention index: git check-ignore probe failed — assuming CWD is not VCS-ignored.', [
                'component' => 'file_mention_index',
                'event_type' => 'file_mention_index.git_check_ignore_failed',
                'cwd' => $this->cwd,
                'error_class' => $exception::class,
                'error_message' => $exception->getMessage(),
            ]);

            return false;
        }

        // git check-ignore exits 0 when the path IS ignored.
        return 0 === $process->getExitCode();
    }

    private function appendBoundedDiagnostic(string &$buffer, string $chunk): void
    {
        if ('' === $chunk) {
            return;
        }

        if (str_ends_with($buffer, '…')) {
            return;
        }

        $remaining = self::STDERR_DIAGNOSTIC_LIMIT - \strlen($buffer);
        if (\strlen($chunk) <= $remaining) {
            $buffer .= $chunk;

            return;
        }

        // Process chunks can split a code point. Cut the combined diagnostic.
        $buffer = mb_strcut($buffer.$chunk, 0, self::STDERR_DIAGNOSTIC_LIMIT, 'UTF-8').'…';
    }
}
