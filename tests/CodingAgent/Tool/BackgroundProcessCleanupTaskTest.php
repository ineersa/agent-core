<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Tool;

use Amp\ByteStream\BufferedReader;
use Amp\Process\Process;
use Amp\TimeoutCancellation;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\CodingAgent\Config\BackgroundProcessConfig;
use Ineersa\CodingAgent\Kernel;
use Ineersa\CodingAgent\Tests\Support\CountingLockStore;
use Ineersa\CodingAgent\Tests\Support\SqlLoggingKernel;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\CodingAgent\Tests\Support\TestProcessRuntime;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use Ineersa\CodingAgent\Tool\BackgroundProcess\ProcessLifecycle;
use Ineersa\CodingAgent\Tool\BackgroundProcess\ProcessStore;
use Ineersa\CodingAgent\Tool\BackgroundProcessCleanupTask;
use Ineersa\CodingAgent\Tool\BackgroundProcessManager;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

use function Amp\ByteStream\buffer;

final class BackgroundProcessCleanupTaskTest extends IsolatedKernelTestCase
{
    private string $directory;
    private ProcessStore $store;
    private Connection $connection;
    private BackgroundProcessManager $manager;
    private BackgroundProcessCleanupTask $task;
    private LockFactory $locks;
    private CountingLockStore $lockStore;
    private ClockInterface $previousClock;
    private TestLogger $logger;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousClock = Clock::get();
        Clock::set(new MockClock('2026-12-03 12:00:00'));
        $this->directory = TestDirectoryIsolation::createProjectTempDir('background-retention');
        $this->assertSame($this->directory, realpath($this->directory));
        $this->store = self::getContainer()->get(ProcessStore::class);
        $this->connection = self::getContainer()->get(Connection::class);
        $this->lockStore = new CountingLockStore(new FlockStore($this->directory));
        $this->locks = new LockFactory($this->lockStore);
        $this->logger = new TestLogger();
        $config = new BackgroundProcessConfig(storageDir: $this->directory);
        $lifecycle = new ProcessLifecycle($config, new NullLogger(), $this->locks, TestProcessRuntime::source());
        $this->manager = new BackgroundProcessManager($this->store, $lifecycle, $config, $this->logger);
        $this->task = new BackgroundProcessCleanupTask($this->store, $this->manager, $this->logger);
    }

    protected function tearDown(): void
    {
        Clock::set($this->previousClock);
        TestDirectoryIsolation::removeDirectory($this->directory);
        parent::tearDown();
    }

    public function testEmptyPassReportsStableZeroCounts(): void
    {
        ($this->task)();
        $this->assertSame([
            'component' => 'tool.background_process', 'event_type' => 'background_process.retention_completed',
            'run_id' => null, 'session_id' => null, 'candidate_count' => 0,
        ] + $this->outcomes([]), $this->completed());
    }

    public function testRetentionKeepsEvidenceReferencedByAnotherRow(): void
    {
        $id = $this->job();
        $record = $this->store->snapshot($id);
        $this->store->insertRecord(['session_id' => 'other-owner', 'log_path' => $this->directory.'/./'.basename($record->logPath)]);
        ($this->task)();
        $this->assertSame(['candidate_count' => 1] + $this->outcomes(['ambiguous_reference_count' => 1]), $this->counts());
        $this->assertNotNull($this->store->snapshot($id));
        $this->assertFileExists($record->logPath);
    }

    public function testAliasedLaunchLockMustProtectNewNativeWriterBeforeRegistration(): void
    {
        // The native launch/registration boundary requires a real wrapper and
        // shared locks. Socket events synchronize it; timeouts only cap failure.
        $id = $this->job(files: false);
        $record = $this->store->snapshot($id);
        $alias = $this->directory.'/./'.basename($record->statusPath, '.status');
        $lifecycle = new ProcessLifecycle(new BackgroundProcessConfig(storageDir: $this->directory), new NullLogger(), $this->locks, TestProcessRuntime::source());
        $lifecycle->withSidecarLock($alias.'.status', function () use ($alias, $record, $lifecycle): void {
            $server = stream_socket_server('tcp://127.0.0.1:0');
            $address = 'tcp://'.stream_socket_get_name($server, false);
            $command = escapeshellarg(\PHP_BINARY).' -r '.escapeshellarg('$s=stream_socket_client($argv[1]); stream_set_timeout($s,5); fwrite($s,"ready\n"); if("release\n"!==fgets($s)){exit(73);} echo "post-recovery\n"; fclose($s);').' '.escapeshellarg($address);
            $afterExit = escapeshellarg(\PHP_BINARY).' -r '.escapeshellarg('$s=stream_socket_client($argv[1]); fwrite($s,"drained\n"); fclose($s);').' '.escapeshellarg($address);
            $writer = null;
            try {
                $lifecycle->launchProcess($command, $alias.'.pid', $alias.'.log', $alias.'.status', $afterExit, boundBashOutput: true);
                $writer = stream_socket_accept($server, 5);
                $this->assertIsResource($writer);
                stream_set_timeout($writer, 5);
                $this->assertSame("ready\n", fgets($writer));
                // An aliased start has launched, but has not registered its new row.
                ($this->task)();
                $this->assertSame(['candidate_count' => 1] + $this->outcomes(['lock_unavailable_count' => 1]), $this->counts());
                $this->assertFileExists($record->logPath, 'An in-progress aliased launch must exclude canonical retention.');
            } finally {
                if (\is_resource($writer)) {
                    fwrite($writer, "release\n");
                    fclose($writer);
                    $ended = stream_socket_accept($server, 5);
                    $this->assertIsResource($ended);
                    stream_set_timeout($ended, 5);
                    $this->assertSame("drained\n", fgets($ended));
                    fclose($ended);
                }
                fclose($server);
            }
        });
    }

    public function testAgeTerminalClassificationAndConsumedReceiptAreRequired(): void
    {
        $expired = [$this->job(), $this->job(['status' => 'stopped']), $this->job(['status' => 'finished (unclean)'])];
        $kept = [
            $this->job(['finished_at' => '2026-12-02 12:00:00']),
            $this->job(['finished_at' => null, 'status' => 'running']),
            $this->job(['finished_at' => null, 'status' => 'stopped']),
            $this->job(['status' => 'running']),
            $this->job(['status' => 'unknown']),
            // Rows the removed code-mode runtime left are the recovery task's to retire.
            $this->job(['code_mode_id' => 'fenced-code-mode']),
            $this->job(['code_mode_id' => 'running-code-mode', 'status' => 'running', 'finished_at' => null]),
        ];
        foreach ([null, 'pending', 'forwarding', 'consumed'] as $disposition) {
            $id = $this->job(['backgrounded_at' => '2026-12-01 00:00:00', 'completion_notified_at' => '2026-12-01 01:00:00']);
            if (null !== $disposition) {
                $this->connection->insert('background_completion_receipt', [
                    'identity' => 'background-process-'.$id, 'source_run_id' => 'retention-owner',
                    'accepted_destination_run_id' => 'retention-owner', 'destination_run_id' => 'retention-owner',
                    'root_run_id' => 'retention-owner', 'text' => '', 'forwarded_text' => '',
                    'disposition' => $disposition, 'origin' => '[]',
                ]);
            }
            if ('consumed' === $disposition) {
                $expired[] = $id;
            } else {
                $kept[] = $id;
            }
        }
        $before = $this->connection->fetchAllAssociative('SELECT * FROM background_process WHERE id IN (?) ORDER BY id', [$kept], [ArrayParameterType::INTEGER]);
        $orphan = $this->directory.'/'.hash('sha256', 'orphan').'.log';
        file_put_contents($orphan, 'orphan');
        for ($i = 0; $i < 3; ++$i) {
            ($this->task)();
        }
        foreach ($expired as $id) {
            $this->assertNull($this->store->snapshot($id));
            $this->assertSidecars($id, false);
        }
        foreach ($kept as $id) {
            $this->assertSidecars($id, true);
        }
        $this->assertSame($before, $this->connection->fetchAllAssociative('SELECT * FROM background_process WHERE id IN (?) ORDER BY id', [$kept], [ArrayParameterType::INTEGER]));
        $this->assertSame('orphan', file_get_contents($orphan));
    }

    public function testLocksUnsafePathsAndPartialDeletionAreConservative(): void
    {
        $locked = $this->job();
        $lock = $this->locks->createLock('bash.sidecars.'.hash('sha256', $this->prefix($locked).'.status'));
        $this->assertTrue($lock->acquire());
        $unsafe = [];
        foreach (['symlink', 'directory', 'fifo', 'wrong-name', 'outside'] as $type) {
            $id = $this->job();
            $unsafe[] = $id;
            $path = $this->prefix($id).'.log';
            unlink($path);
            if ('symlink' === $type) {
                symlink($this->prefix($locked).'.log', $path);
            } elseif ('directory' === $type) {
                mkdir($path);
            } elseif ('fifo' === $type) {
                $this->assertTrue(posix_mkfifo($path, 0600));
            } else {
                if ('outside' === $type) {
                    mkdir($this->directory.'/outside');
                    $path = $this->directory.'/outside/'.basename($path);
                    file_put_contents($path, 'outside');
                } else {
                    $path = $this->directory.'/unrelated.log';
                }
                $this->connection->update('background_process', ['log_path' => $path, 'status_path' => substr($path, 0, -4).'.status'], ['id' => $id]);
            }
        }
        $partial = $this->job();
        unlink($this->prefix($partial).'.pid');
        try {
            $this->manager->start('', 'retention-owner', 'call', invocationKey: (string) $partial);
            $this->fail('Partial cleanup must refuse replay, never relaunch.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Bash execution has incomplete native identity; workload outcome is unknown.', $exception->getMessage());
        }
        ($this->task)();
        $this->assertSame(['candidate_count' => 7] + $this->outcomes(['removed_count' => 1, 'lock_unavailable_count' => 1, 'sidecar_refused_count' => 5]), $this->counts());
        $this->assertSidecars($locked, true);
        foreach ($unsafe as $id) {
            $this->assertNotNull($this->store->snapshot($id));
            $this->assertFileExists($this->prefix($id).'.pid', 'Validate the whole set before removing even the PID.');
        }
        $this->assertNull($this->store->snapshot($partial));
        $this->assertSidecars($partial, false);
        $lock->release();
        ($this->task)();
        $this->assertSame(['candidate_count' => 6] + $this->outcomes(['removed_count' => 1, 'sidecar_refused_count' => 5]), $this->counts());
        $this->assertNull($this->store->snapshot($locked));
    }

    #[TestWith(['file'])]
    #[TestWith(['unsearchable'])]
    #[TestWith(['symlink'])]
    public function testUncertainStorageRootIsKeptWithoutChangingOwnerValidation(string $kind): void
    {
        $root = $this->directory.'/storage';
        $target = $this->directory.'/target';
        if ('file' === $kind) {
            file_put_contents($root, 'not a directory');
        } elseif ('symlink' === $kind) {
            mkdir($target);
            symlink($target, $root);
        } else {
            mkdir($root);
        }
        $id = $this->job(files: false);
        $prefix = $root.'/'.basename($this->prefix($id));
        $this->connection->update('background_process', ['log_path' => $prefix.'.log', 'status_path' => $prefix.'.status'], ['id' => $id]);
        if ('file' !== $kind) {
            // Fixture writes use the verified real target, never the symlink.
            $destination = 'symlink' === $kind ? $target : $root;
            $this->assertSame($destination, realpath($destination));
            foreach (['pid', 'status', 'log'] as $extension) {
                file_put_contents($destination.'/'.basename($prefix).'.'.$extension, 'evidence');
            }
        }
        $config = new BackgroundProcessConfig(storageDir: $root);
        $lifecycle = new ProcessLifecycle($config, new NullLogger(), $this->locks, TestProcessRuntime::source());
        $manager = new BackgroundProcessManager($this->store, $lifecycle, $config, new NullLogger());
        if ('unsearchable' === $kind) {
            chmod($root, 0600);
        }
        try {
            $this->assertFalse($manager->cleanupFinishedRecord($id, 'retention-owner', Clock::get()->now()->modify('-1 day')));
            $this->assertNotNull($this->store->snapshot($id));
            if ('symlink' === $kind) {
                $this->assertTrue($lifecycle->ownsSidecarPaths($prefix.'.log', $prefix.'.status'), 'Existing live owners retain symlink-root validation.');
            }
        } finally {
            if ('unsearchable' === $kind) {
                chmod($root, 0700);
            }
        }
        if ('file' !== $kind) {
            foreach (['pid', 'status', 'log'] as $extension) {
                $this->assertSame('evidence', file_get_contents($prefix.'.'.$extension));
            }
        }
    }

    public function testCandidateBoundAndCursorPassAnInvalidPrefix(): void
    {
        for ($i = 0; $i < BackgroundProcessCleanupTask::BATCH_SIZE; ++$i) {
            $this->job(['log_path' => $this->directory.'/invalid.log', 'status_path' => $this->directory.'/invalid.status'], files: false);
        }
        $later = $this->job();
        ($this->task)();
        // One shared status path is ambiguous evidence in every lock chunk.
        $this->assertSame(['candidate_count' => 500] + $this->outcomes(['ambiguous_reference_count' => 500]), $this->counts());
        $this->assertNotNull($this->store->snapshot($later));
        ($this->task)();
        $this->assertSame(['candidate_count' => 1] + $this->outcomes(['removed_count' => 1]), $this->counts());
        $this->assertNull($this->store->snapshot($later));
        $this->assertSame(500, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM background_process'));
        $attribute = (new \ReflectionClass(BackgroundProcessCleanupTask::class))->getAttributes(AsPeriodicTask::class)[0]->getArguments();
        $this->assertSame(300, $attribute['frequency']);
        $this->assertSame('default', $attribute['schedule']);
        $this->assertInstanceOf(BackgroundProcessCleanupTask::class, self::getContainer()->get(BackgroundProcessCleanupTask::class));
    }

    public function testEligibilityIsRecheckedAndPermanentDeletionStillWorks(): void
    {
        $id = $this->job();
        $cutoff = Clock::get()->now()->modify('-1 day');
        $this->assertCount(1, $this->store->expiredSnapshots($cutoff, null, 0, 500));
        $this->connection->update('background_process', ['finished_at' => null, 'status' => 'running'], ['id' => $id]);
        $this->assertFalse($this->manager->cleanupFinishedRecord($id, 'retention-owner', $cutoff));
        $this->assertSidecars($id, true);
        $this->connection->update('background_process', ['finished_at' => '2026-12-03 12:00:00', 'status' => 'finished'], ['id' => $id]);
        $this->assertFalse($this->manager->cleanupFinishedRecord($id, 'retention-owner', $cutoff));
        $this->assertTrue($this->manager->cleanupFinishedRecord($id, 'retention-owner'));
        $this->assertNull($this->store->snapshot($id));
        $this->assertSidecars($id, false);
    }

    public function testMixedChunksCountEveryCandidateOnceWithoutExtraReads(): void
    {
        $cutoff = Clock::get()->now()->modify('-1 day');
        $ids = [];
        for ($i = 0; $i < ProcessLifecycle::LOCK_BATCH_SIZE + 6; ++$i) {
            $ids[] = $this->job();
        }
        [$invalid, $locked, $absent, $ineligible, $changed, $ambiguous, $refused] = $ids;
        $failed = $ids[ProcessLifecycle::LOCK_BATCH_SIZE];
        $retained = $ids[ProcessLifecycle::LOCK_BATCH_SIZE + 1];
        $this->connection->update('background_process', ['status_path' => $this->directory.'/missing/invalid.status'], ['id' => $invalid]);
        // The pass works from this selection; later row changes model concurrent writers.
        $records = $this->store->expiredSnapshots($cutoff, null, 0, BackgroundProcessCleanupTask::BATCH_SIZE);
        $this->assertSame($ids, array_column($records, 'id'));
        $lock = $this->locks->createLock('bash.sidecars.'.hash('sha256', $this->prefix($locked).'.status'));
        $this->assertTrue($lock->acquire());
        $this->connection->delete('background_process', ['id' => $absent]);
        $this->connection->update('background_process', ['finished_at' => null, 'status' => 'running'], ['id' => $ineligible]);
        $this->connection->update('background_process', ['log_path' => $this->directory.'/./'.basename($this->prefix($changed)).'.log'], ['id' => $changed]);
        $this->store->insertRecord(['session_id' => 'other-owner', 'log_path' => $this->prefix($ambiguous).'.log']);
        unlink($this->prefix($refused).'.log');
        mkdir($this->prefix($refused).'.log');
        // A corrupt persisted path makes the filesystem layer throw while validating sidecars.
        $corrupt = $this->directory."/\0/".basename($this->prefix($failed)).'.log';
        $this->connection->update('background_process', ['log_path' => $corrupt], ['id' => $failed]);
        $records[ProcessLifecycle::LOCK_BATCH_SIZE] = $this->store->snapshot($failed);
        $this->assertSame($corrupt, $records[ProcessLifecycle::LOCK_BATCH_SIZE]->logPath);
        // A row that stops being eligible after its sidecars were removed survives the guarded delete.
        $this->connection->executeStatement("CREATE TEMP TRIGGER retention_row_retained BEFORE DELETE ON background_process WHEN OLD.id = {$retained} BEGIN SELECT RAISE(IGNORE); END");
        $sql = self::getContainer()->get('test.sql_logger');
        $sql->records = [];
        try {
            $outcomes = $this->manager->cleanupExpiredRecords($records, $cutoff);
            $queries = array_column(array_column($sql->records, 'context'), 'sql');
        } finally {
            $lock->release();
            $this->connection->executeStatement('DROP TRIGGER retention_row_retained');
        }
        $this->assertCount(6, $queries, 'Three statements for each of two locked chunks.');
        $removed = \count($ids) - 9;
        $this->assertSame($this->outcomes([
            'removed_count' => $removed, 'invalid_path_count' => 1, 'lock_unavailable_count' => 1,
            'changed_or_ineligible_count' => 3, 'ambiguous_reference_count' => 1,
            'sidecar_refused_count' => 1, 'sidecar_failed_count' => 1, 'row_retained_count' => 1,
        ]), $outcomes);
        $this->assertSame(\count($records), array_sum($outcomes));
        $warnings = array_values(array_filter($this->logger->records, static fn (array $record): bool => 'background_process.retention_failed' === $record['message']));
        $this->assertCount(1, $warnings);
        $this->assertSame($failed, $warnings[0]['context']['record_id']);
        $this->assertInstanceOf(\ValueError::class, $warnings[0]['context']['exception']);
        foreach ([$invalid, $locked, $ineligible, $changed, $ambiguous, $refused, $failed] as $id) {
            $this->assertNotNull($this->store->snapshot($id));
            $this->assertFileExists($this->prefix($id).'.pid');
            $this->assertFileExists($this->prefix($id).'.status');
        }
        $this->assertNotNull($this->store->snapshot($retained));
        $this->assertSidecars($retained, false);
        $this->assertNull($this->store->snapshot($absent));
        foreach (\array_slice($ids, 7, ProcessLifecycle::LOCK_BATCH_SIZE - 7) as $id) {
            $this->assertNull($this->store->snapshot($id));
            $this->assertSidecars($id, false);
        }
        $this->assertSame($removed, \count(array_filter(\array_slice($ids, 7), fn (int $id): bool => null === $this->store->snapshot($id))));
    }

    public function testLargeBacklogDeletesOnlyOneBoundedBatch(): void
    {
        $first = $this->job(files: false);
        $prefix = $this->directory.'/'.hash('sha256', 'retention-owner').'-';
        $this->connection->executeStatement(<<<'SQL'
            WITH RECURSIVE n(x) AS (SELECT 1 UNION ALL SELECT x + 1 FROM n WHERE x < 1000)
            INSERT INTO background_process (session_id, command, log_path, status_path, status, finished_at, stopped_by_user, background_requested, created_at, updated_at)
            SELECT 'retention-owner', '', ? || printf('%064x', x) || '.log', ? || printf('%064x', x) || '.status', 'finished', '2026-12-01 12:00:00', 0, 0, '2026-12-01 12:00:00', '2026-12-01 12:00:00' FROM n
            SQL, [$prefix, $prefix]);
        ($this->task)();
        $this->assertNull($this->store->snapshot($first));
        $this->assertSame(501, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM background_process'));
        ($this->task)();
        $this->assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM background_process'));
    }

    public function testLargeCatalogUsesBoundedLockChunksForFileBearingRetention(): void
    {
        // Real SQLite statement count is the scaling contract; elapsed time is
        // reported for inspection, never used as a timing-dependent assertion.
        $this->job(files: false);
        $prefix = $this->directory.'/'.hash('sha256', 'retention-owner').'-';
        $this->connection->executeStatement(<<<'SQL'
            WITH RECURSIVE n(x) AS (SELECT 1 UNION ALL SELECT x + 1 FROM n WHERE x < 33999)
            INSERT INTO background_process (session_id, command, log_path, status_path, status, finished_at, stopped_by_user, background_requested, created_at, updated_at)
            SELECT 'retention-owner', '', ? || printf('%064x', x) || '.log', ? || printf('%064x', x) || '.status', 'finished', '2026-12-01 12:00:00', 0, 0, '2026-12-01 12:00:00', '2026-12-01 12:00:00' FROM n
            SQL, [$prefix, $prefix]);
        foreach ($this->connection->fetchAllAssociative('SELECT log_path, status_path FROM background_process ORDER BY finished_at, id LIMIT 500') as $row) {
            foreach ([$row['log_path'], $row['status_path'], substr($row['status_path'], 0, -7).'.pid'] as $path) {
                file_put_contents($path, "0 0\n");
                touch($path, (new \DateTimeImmutable('2026-12-01 12:00:00'))->getTimestamp());
            }
        }
        $sql = self::getContainer()->get('test.sql_logger');
        $sql->records = [];
        $start = hrtime(true);
        ($this->task)();
        $elapsed = (hrtime(true) - $start) / 1_000_000;
        $queries = array_column(array_column($sql->records, 'context'), 'sql');
        fwrite(\STDERR, \sprintf("retention_fixture rows=34000 candidates=500 queries=%d elapsed_ms=%.3f\n", \count($queries), $elapsed));
        $this->assertSame(64, $this->lockStore->peak);
        $this->assertSame(0, $this->lockStore->held);
        $this->assertCount(25, $queries, 'One selection and three statements for each of eight locked chunks.');
        $this->assertSame(33500, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM background_process'));

        $status = $prefix.\sprintf('%064x', 33999).'.status';
        $expected = (int) $this->connection->fetchOne('SELECT id FROM background_process WHERE status_path = ?', [$status]);
        $plan = $this->connection->fetchFirstColumn("SELECT name FROM pragma_index_info('idx_bg_process_session_id')");
        $this->assertSame(['session_id'], $plan);
        $details = $this->connection->fetchAllAssociative('EXPLAIN QUERY PLAN SELECT id, status_path FROM background_process WHERE session_id = ? AND substr(status_path, ?) = ?', ['retention-owner', -\strlen(basename($status)), basename($status)]);
        $this->assertStringContainsString('idx_bg_process_session_id', $details[0]['detail']);
        $sql->records = [];
        $start = hrtime(true);
        $id = $this->store->recordIdForStatusPath($status, 'retention-owner');
        $elapsed = (hrtime(true) - $start) / 1_000_000;
        $queries = array_column(array_column($sql->records, 'context'), 'sql');
        fwrite(\STDERR, \sprintf("status_lookup_fixture session_rows=33500 queries=%d elapsed_ms=%.3f plan=%s\n", \count($queries), $elapsed, $details[0]['detail']));
        $this->assertSame($expected, $id);
        $this->assertCount(1, $queries);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testLiveForeignBashAndPhpWritersSurvive(bool $pidNamespace): void
    {
        $namespace = [];
        if ($pidNamespace) {
            $unshare = (new ExecutableFinder())->find('unshare');
            if (null === $unshare) {
                $this->markTestSkipped('PID namespace proof requires unshare.');
            }
            $namespace = [$unshare, '--user', '--map-root-user', '--pid', '--fork', '--mount-proc'];
            $probe = Process::start([...$namespace, 'true']);
            if (0 !== $probe->join(new TimeoutCancellation(3))) {
                $this->markTestSkipped('PID namespace unavailable: '.buffer($probe->getStderr()));
            }
        }
        // Real writers and PID namespaces prove the no-signal contract, including
        // PID reuse; an in-memory fixture cannot prove OS process survival.
        // Pipe readiness/release is the barrier. Three-second timeouts are only
        // safety caps, never synchronization or a required elapsed-time window.
        $id = $this->job(['finished_at' => null, 'status' => 'running']);
        $log = $this->prefix($id).'.log';
        $process = Process::start([...$namespace, 'bash', '-c', 'printf "%s\\n" "$$"; IFS= read -r release; printf alive > "$1"', 'writer', $log]);
        try {
            $line = (new BufferedReader($process->getStdout()))->readUntil("\n", new TimeoutCancellation(3));
            $this->assertMatchesRegularExpression('/^[0-9]+$/D', $line);
            $this->connection->update('background_process', ['pid' => (int) $line], ['id' => $id]);
            // A finished job may have the same numeric PID as this live job.
            // Retention must remove its evidence without probing/signalling it.
            $reusedPid = $this->job(['pid' => (int) $line]);
            for ($i = 0; $i < 3; ++$i) {
                ($this->task)();
                $this->assertNull($this->store->snapshot($reusedPid));
                $this->assertSidecars($reusedPid, false);
                $this->assertSidecars($id, true);
                $this->assertSame('running', $this->store->snapshot($id)?->status->value);
                $this->assertSame('evidence', file_get_contents($log));
            }
            $process->getStdin()->write("release\n");
        } finally {
            // EOF releases even a failing assertion; no signal-based teardown.
            $process->getStdin()->close();
            $exit = $process->join(new TimeoutCancellation(3));
        }
        $this->assertSame(0, $exit);
        $this->assertSame('alive', file_get_contents($log));
    }

    /** @param array<string, mixed> $options */
    protected static function createKernel(array $options = []): Kernel
    {
        return new SqlLoggingKernel('test', false);
    }

    /** @return array<string, mixed> the last retention_completed context */
    private function completed(): array
    {
        $completed = array_values(array_filter($this->logger->records, static fn (array $record): bool => 'background_process.retention_completed' === $record['message']));
        $this->assertNotSame([], $completed);
        $this->assertSame('info', end($completed)['level']);

        return end($completed)['context'];
    }

    /** @return array<string, int> the last pass's candidate and outcome counts */
    private function counts(): array
    {
        $context = $this->completed();
        $this->assertSame($context['candidate_count'], array_sum(array_intersect_key($context, $this->outcomes([]))));

        return array_intersect_key($context, ['candidate_count' => 0] + $this->outcomes([]));
    }

    /**
     * @param array<string, int> $counts
     *
     * @return array<string, int>
     */
    private function outcomes(array $counts): array
    {
        return array_replace([
            'removed_count' => 0, 'invalid_path_count' => 0, 'lock_unavailable_count' => 0,
            'changed_or_ineligible_count' => 0, 'ambiguous_reference_count' => 0,
            'sidecar_refused_count' => 0, 'sidecar_failed_count' => 0, 'row_retained_count' => 0,
        ], $counts);
    }

    /** @param array<string, mixed> $changes */
    private function job(array $changes = [], bool $files = true): int
    {
        $id = $this->store->insertRecord(['session_id' => 'retention-owner', 'tool_call_id' => 'call', 'pid' => 2147483647]);
        $this->connection->update('background_process', $changes + [
            'finished_at' => '2026-12-01 12:00:00', 'status' => 'finished',
            'log_path' => $this->prefix($id).'.log', 'status_path' => $this->prefix($id).'.status',
        ], ['id' => $id]);
        if ($files) {
            foreach (['pid', 'status', 'log'] as $extension) {
                file_put_contents($this->prefix($id).'.'.$extension, 'evidence');
            }
        }

        return $id;
    }

    private function prefix(int $id): string
    {
        return $this->directory.'/'.hash('sha256', 'retention-owner').'-'.hash('sha256', (string) $id);
    }

    private function assertSidecars(int $id, bool $exist): void
    {
        foreach (['pid', 'status', 'log'] as $extension) {
            $this->assertSame($exist, file_exists($this->prefix($id).'.'.$extension));
        }
    }
}
