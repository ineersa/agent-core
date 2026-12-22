<?php

declare(strict_types=1);

/**
 * ParaTest per-worker bootstrap.
 *
 * ParaTest spawns N worker processes and assigns each a unique integer
 * TEST_TOKEN.  This bootstrap runs early in each worker — before
 * PHPUnit discovery / Symfony container compilation — and uses the
 * token to isolate:
 *
 *   1. The compiled Symfony cache directory (per worker).
 *   2. The SQLite test database (per process, inside its HOME).
 *   3. HOME, whose built-in skills are replaced during discovery (per process).
 *
 * WHY PER-WORKER DBs ARE REQUIRED (not just WAL + DAMA):
 *   Even though DAMA/DoctrineTestBundle wraps each test method in a
 *   transaction, multiple workers running KernelTestCase tests
 *   concurrently can issue schema statements (e.g. schema creation by
 *   the kernel boot) that acquire SQLite RESERVED locks.  Two workers
 *   trying to write to the same DB file simultaneously get
 *   "database is locked" because SQLite allows at most ONE writer.
 *   Per-worker DB files eliminate this contention entirely.
 *
 * ── Environment overrides ──
 *   TEST_TOKEN              — set by ParaTest (empty string for main)
 *   HATFIELD_QA_RUN_ID      — castor check run id (optional)
 *   HATFIELD_QA_LANE        — castor check / test lane id (unit|tui)
 *   HATFIELD_TEST_DATABASE_PATH — per-worker SQLite path
 *   HATFIELD_CACHE_DIR      — per-worker container cache
 *   HATFIELD_QA_TEST_HOME   — isolated HOME for bin/console migrations (from Castor parent)
 */
require_once dirname(__DIR__).'/vendor/autoload.php';
require_once __DIR__.'/CodingAgent/Support/ParaTestWorkerIsolation.php';

use Ineersa\CodingAgent\Tests\Support\ParaTestWorkerIsolation;

// PHPUnit subprocesses inherit TEST_TOKEN, but cannot share the parent's
// active DAMA transaction. Namespace the paired DBs and cache by process too.
$token = (getenv('TEST_TOKEN') ?: '0').'-P'.getmypid();
$qaRunId = getenv('HATFIELD_QA_RUN_ID') ?: '';
$lane = getenv('HATFIELD_QA_LANE') ?: '';

$root = dirname(__DIR__);

// ── Isolated HOME for Symfony kernel (never use developer ~/.hatfield) ──
$templateHome = getenv('HATFIELD_QA_TEST_HOME') ?: '';
// A QA run removes its whole directory; outside one, the process must clean up itself.
$qaTestHome = '' === $qaRunId
    ? ParaTestWorkerIsolation::createSelfRemovingHome($templateHome)
    : ParaTestWorkerIsolation::createHome($templateHome);
foreach (['HOME', 'HATFIELD_QA_TEST_HOME'] as $name) {
    putenv($name.'='.$qaTestHome);
    $_ENV[$name] = $qaTestHome;
    $_SERVER[$name] = $qaTestHome;
}

// ── Per-process DB path ──
// Absolute and inside the disposable HOME, so it is removed with it.
$dbPath = $qaTestHome.'/'.ParaTestWorkerIsolation::appDatabaseFilename($qaRunId, $lane, $token);
putenv("HATFIELD_TEST_DATABASE_PATH={$dbPath}");
$_ENV['HATFIELD_TEST_DATABASE_PATH'] = $dbPath;

// ── Per-process container cache ──
// Must be absolute: Kernel resolves a relative cache root against the runtime
// cwd, so every isolated test cwd would compile its own container again.
// Inside the disposable HOME it is also removed with it.
$cacheDir = $qaTestHome.'/'.ParaTestWorkerIsolation::cacheDirectory($qaRunId, $lane, $token);
putenv("HATFIELD_CACHE_DIR={$cacheDir}");
$_ENV['HATFIELD_CACHE_DIR'] = $cacheDir;

$homeShell = 'HOME='.escapeshellarg($qaTestHome).' HATFIELD_QA_TEST_HOME='.escapeshellarg($qaTestHome);

// ── Ensure per-worker DB schema ──
// Run the Doctrine migration so this worker's DB is ready before
// any test boots the Symfony kernel.  Failures here are fatal: a
// worker with a missing schema will produce confusing errors.
$phpBin = \PHP_BINARY;
$cmd = sprintf(
    '%s APP_ENV=test HATFIELD_TEST_DATABASE_PATH=%s HATFIELD_CACHE_DIR=%s env -C %s %s %s/bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration 2>&1',
    $homeShell,
    escapeshellarg($dbPath),
    escapeshellarg($cacheDir),
    // Booting in the checkout would write logs and locks to the developer's real .hatfield.
    escapeshellarg($qaTestHome),
    $phpBin,
    escapeshellarg($root),
);

// Coreutils timeout bounds the migrate child independently of the test runner.
$boundedCmd = 'timeout --kill-after=5s 60s sh -lc '.escapeshellarg($cmd);
$output = [];
$exitCode = 1;
exec($boundedCmd, $output, $exitCode);

if (0 !== $exitCode) {
    $detail = implode("\n", $output);
    if (124 === $exitCode) {
        $detail = ('' !== $detail ? $detail."\n" : '').'migration timed out after 60s';
    }
    fwrite(\STDERR, "ParaTest bootstrap (token={$token}): migration FAILED\n{$detail}\n");
    exit($exitCode);
}
