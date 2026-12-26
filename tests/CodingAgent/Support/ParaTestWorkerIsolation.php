<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Support;

use Symfony\Component\Filesystem\Filesystem;

/**
 * Names SQLite / cache resources for ParaTest workers.
 *
 * castor check runs multiple ParaTest pools in parallel (unit and TUI).
 * Each pool reuses TEST_TOKEN values starting at 1, so paths must include the
 * lane as well as the QA run id and worker token. Otherwise unit T1 and TUI T1
 * share one app_test-*-T1.sqlite and contend on SQLite writes.
 */
final class ParaTestWorkerIsolation
{
    public static function sanitizeSegment(string $value): string
    {
        $sanitized = preg_replace('/[^a-zA-Z0-9._-]/', '', $value) ?? '';

        return '' !== $sanitized ? $sanitized : 'unknown';
    }

    public static function appDatabaseFilename(string $qaRunId, string $lane, string $token): string
    {
        return 'app_test-'.self::resourceStem($qaRunId, $lane, $token).'.sqlite';
    }

    public static function cacheDirectory(string $qaRunId, string $lane, string $token): string
    {
        $stem = self::resourceStem($qaRunId, $lane, $token);

        return '' !== $qaRunId || '' !== $lane
            ? '.hatfield/cache-'.$stem
            : '.hatfield/cache-paraT'.self::sanitizeSegment($token);
    }

    /** Each process owns its mutable HOME, including built-in skill extraction. */
    public static function createHome(string $templateHome, string $prefix = 'qa-worker-home'): string
    {
        $home = TestDirectoryIsolation::createProjectTempDir($prefix);
        $temporaryRoot = realpath(sys_get_temp_dir());
        $resolvedHome = realpath($home);
        if (false === $temporaryRoot || false === $resolvedHome || !str_starts_with($resolvedHome, $temporaryRoot.'/')) {
            throw new \RuntimeException('Worker HOME must resolve inside the disposable system temporary directory.');
        }
        TestDirectoryIsolation::createHatfieldTree($resolvedHome);
        $template = $templateHome.'/.hatfield/settings.yaml';
        if ('' !== $templateHome && is_file($template) && !copy($template, $resolvedHome.'/.hatfield/settings.yaml')) {
            throw new \RuntimeException('Unable to copy isolated QA settings into worker HOME.');
        }

        return $resolvedHome;
    }

    /**
     * Create the HOME of a process that no QA run cleans up after, and remove it when the process ends.
     *
     * A killed process cannot do that, and PHPUnit's own shutdown handler skips it when a test exits early.
     * The name therefore records the owner, and the next such process reclaims what dead owners left.
     *
     * A process started by another one inherits its HOME as the template. PHPUnit turns any stderr output of
     * an isolated test process into a test error, so only the first process reclaims and reports failures.
     */
    public static function createSelfRemovingHome(string $templateHome): string
    {
        $pid = getmypid();
        $namespace = self::pidNamespace();
        $inherited = '' !== $templateHome;
        if (null !== $namespace && !$inherited) {
            self::reclaimAbandonedHomes(sys_get_temp_dir(), $namespace);
        }
        $home = self::createHome($templateHome, 'qa-worker-home'.(null !== $namespace ? '-'.$namespace.'-'.$pid : ''));
        $remove = static function () use ($home, $pid, $inherited): void {
            // Forked children inherit shutdown functions, but the HOME is still their parent's.
            if (getmypid() !== $pid) {
                return;
            }
            try {
                TestDirectoryIsolation::removeDirectory($home);
            } catch (\Throwable $e) {
                // An inherited process leaves the HOME to the next first process, which retries and reports.
                if (!$inherited) {
                    fwrite(\STDERR, 'Worker HOME cleanup failed: '.$e->getMessage()."\n");
                }
            }
        };
        // Registering again during shutdown runs it after the handlers that tests registered meanwhile.
        register_shutdown_function(static function () use ($remove): void {
            register_shutdown_function($remove);
        });

        return $home;
    }

    /** Process ids mean nothing in another pid namespace, such as a sandbox that shares the temporary directory. */
    public static function pidNamespace(): ?string
    {
        $link = @readlink('/proc/self/ns/pid');

        return false !== $link && 1 === preg_match('/^pid:\[(\d+)\]$/D', $link, $match) ? $match[1] : null;
    }

    /** Remove the HOMEs directly inside $temporaryRoot whose owner is provably dead; anything uncertain stays. */
    public static function reclaimAbandonedHomes(string $temporaryRoot, string $namespace): void
    {
        $resolvedRoot = realpath($temporaryRoot);
        $temporaryRoot = false === $resolvedRoot ? $temporaryRoot : $resolvedRoot;
        foreach (scandir($temporaryRoot) ?: [] as $name) {
            if (1 !== preg_match('/^qa-worker-home-(\d+)-(\d+)-[a-f0-9]{16}$/D', $name, $match) || $match[1] !== $namespace) {
                continue;
            }
            $path = $temporaryRoot.'/'.$name;
            if (!self::isAbandonedHome($path, $match[2])) {
                continue;
            }
            // Workers start together. The one that locks the directory removes it; the others skip it.
            $handle = @fopen($path, 'rb');
            if (false === $handle) {
                continue;
            }
            try {
                if (flock($handle, \LOCK_EX | \LOCK_NB) && self::isAbandonedHome($path, $match[2])) {
                    // Filesystem::remove() renames a directory away first; emptied in place, an interrupted removal can be resumed.
                    (new Filesystem())->remove(new \FilesystemIterator($path, \FilesystemIterator::CURRENT_AS_PATHNAME | \FilesystemIterator::SKIP_DOTS));
                    (new Filesystem())->remove($path);
                }
            } catch (\Throwable $e) {
                fwrite(\STDERR, 'Abandoned worker HOME cleanup failed: '.$e->getMessage()."\n");
            } finally {
                fclose($handle);
            }
        }
    }

    private static function isAbandonedHome(string $path, string $ownerPid): bool
    {
        clearstatcache(true);
        $entry = @lstat($path);
        if (false === $entry || 0o040000 !== ($entry['mode'] & 0o170000) || $entry['uid'] !== posix_geteuid() || file_exists('/proc/'.$ownerPid)) {
            return false;
        }
        // Processes started by the dead owner may outlive it and still use its HOME, database or cache.
        foreach (glob('/proc/[0-9]*/environ') ?: [] as $environ) {
            // An unreadable one counts as unrelated, as in process_environ_has_qa_run_id(): systemd, ssh-agent and
            // setuid programs always exist. Remaining risk: such a process, started by a test, loses a dead run's HOME.
            if (str_contains((string) @file_get_contents($environ), $path)) {
                return false;
            }
        }

        return true;
    }

    private static function resourceStem(string $qaRunId, string $lane, string $token): string
    {
        $parts = [];
        if ('' !== $qaRunId) {
            $parts[] = self::sanitizeSegment($qaRunId);
        }
        if ('' !== $lane) {
            $parts[] = self::sanitizeSegment($lane);
        }
        $parts[] = 'T'.self::sanitizeSegment('' !== $token ? $token : '0');

        return implode('-', $parts);
    }
}
