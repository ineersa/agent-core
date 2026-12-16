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
 *   2. The SQLite test database (per worker).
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
use Symfony\Component\Filesystem\Filesystem;

// PHPUnit subprocesses inherit TEST_TOKEN, but cannot share the parent's
// active DAMA transaction. Namespace the paired DBs and cache by process too.
$token = (getenv('TEST_TOKEN') ?: '0').'-P'.getmypid();
$qaRunId = getenv('HATFIELD_QA_RUN_ID') ?: '';
$lane = getenv('HATFIELD_QA_LANE') ?: '';

$root = dirname(__DIR__);

// ── Per-worker (+ per-lane) DB path ──
$dbPath = ParaTestWorkerIsolation::appDatabaseFilename($qaRunId, $lane, $token);
// Register before creating even the migration lock. Concurrent lanes share the list.
$allocations = $root.'/var/tmp/'.$qaRunId.'/.sqlite-databases';
if ('' !== $qaRunId && is_file($allocations) && realpath($allocations) === $allocations) {
    (new Filesystem())->appendToFile($allocations, $dbPath."\n", lock: true);
}
putenv("HATFIELD_TEST_DATABASE_PATH={$dbPath}");
$_ENV['HATFIELD_TEST_DATABASE_PATH'] = $dbPath;

// ── Isolated HOME for Symfony kernel (never use developer ~/.hatfield) ──
$qaTestHome = ParaTestWorkerIsolation::createHome(getenv('HATFIELD_QA_TEST_HOME') ?: '');
foreach (['HOME', 'HATFIELD_QA_TEST_HOME'] as $name) {
    putenv($name.'='.$qaTestHome);
    $_ENV[$name] = $qaTestHome;
    $_SERVER[$name] = $qaTestHome;
}

// ── Per-process container cache ──
// Must be absolute: Kernel resolves a relative cache root against the runtime
// cwd, so every isolated test cwd would compile its own container again.
// Inside the disposable HOME it is also removed with the QA run.
$cacheDir = $qaTestHome.'/'.ParaTestWorkerIsolation::cacheDirectory($qaRunId, $lane, $token);
putenv("HATFIELD_CACHE_DIR={$cacheDir}");
$_ENV['HATFIELD_CACHE_DIR'] = $cacheDir;

$homeShell = 'HOME='.escapeshellarg($qaTestHome).' HATFIELD_QA_TEST_HOME='.escapeshellarg($qaTestHome);

// ── Ensure per-worker DB schema ──
// Run the Doctrine migration so this worker's DB is ready before
// any test boots the Symfony kernel.  Failures here are fatal: a
// worker with a missing schema will produce confusing errors.
$phpBin = \PHP_BINARY;
@mkdir($root.'/var/test', 0755, true);
$cmd = sprintf(
    '%s APP_ENV=test HATFIELD_TEST_DATABASE_PATH=%s HATFIELD_CACHE_DIR=%s %s %s/bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration 2>&1',
    $homeShell,
    escapeshellarg($dbPath),
    escapeshellarg($cacheDir),
    $phpBin,
    escapeshellarg($root),
);

$lockPath = $root.'/var/test/.bootstrap-migrate-'.hash('sha256', $dbPath).'.lock';
$lock = fopen($lockPath, 'c+b');
if (false === $lock) {
    fwrite(\STDERR, "ParaTest bootstrap (token={$token}): unable to open migrate lock\n");
    exit(1);
}

// Bound lock wait and migrate subprocess independently of the outer 180s runner.
// flock(LOCK_NB) + poll avoids indefinite wait if another worker dies mid-migrate.
$lockDeadline = microtime(true) + 60.0;
$gotLock = false;
while (microtime(true) < $lockDeadline) {
    if (flock($lock, \LOCK_EX | \LOCK_NB)) {
        $gotLock = true;
        break;
    }
    usleep(50_000);
}
if (!$gotLock) {
    fclose($lock);
    fwrite(\STDERR, "ParaTest bootstrap (token={$token}): migrate lock acquire timed out after 60s\n");
    exit(1);
}

// Coreutils timeout bounds the migrate child independently of the test runner.
$boundedCmd = 'timeout --kill-after=5s 60s sh -lc '.escapeshellarg($cmd);
$output = [];
$exitCode = 1;
exec($boundedCmd, $output, $exitCode);
flock($lock, \LOCK_UN);
fclose($lock);

if (0 !== $exitCode) {
    $detail = implode("\n", $output);
    if (124 === $exitCode) {
        $detail = ('' !== $detail ? $detail."\n" : '').'migration timed out after 60s';
    }
    fwrite(\STDERR, "ParaTest bootstrap (token={$token}): migration FAILED\n{$detail}\n");
    exit($exitCode);
}
