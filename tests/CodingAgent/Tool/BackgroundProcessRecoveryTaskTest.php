<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Tool;

use Amp\ByteStream\BufferedReader;
use Amp\Process\Process;
use Amp\TimeoutCancellation;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ineersa\AgentCore\Contract\Tool\DeferredToolCompletionStatusEnum;
use Ineersa\CodingAgent\Config\BackgroundProcessConfig;
use Ineersa\CodingAgent\Entity\DeferredToolCompletion;
use Ineersa\CodingAgent\Kernel;
use Ineersa\CodingAgent\Tests\Support\CountingLockStore;
use Ineersa\CodingAgent\Tests\Support\SqlLoggingKernel;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\CodingAgent\Tests\Support\TestProcessRuntime;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use Ineersa\CodingAgent\Tool\BackgroundProcess\ProcessLifecycle;
use Ineersa\CodingAgent\Tool\BackgroundProcess\ProcessStore;
use Ineersa\CodingAgent\Tool\BackgroundProcessRecoveryTask;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\Process\ExecutableFinder;

use function Amp\ByteStream\buffer;

final class BackgroundProcessRecoveryTaskTest extends IsolatedKernelTestCase
{
    private string $directory;
    private Connection $connection;
    private ProcessStore $store;
    private ProcessLifecycle $lifecycle;
    private BackgroundProcessRecoveryTask $task;
    private LockFactory $locks;
    private CountingLockStore $lockStore;
    private ClockInterface $previousClock;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousClock = Clock::get();
        Clock::set(new MockClock('2026-12-03 12:00:00 UTC'));
        $this->directory = TestDirectoryIsolation::createProjectTempDir('background-recovery');
        $this->assertSame($this->directory, realpath($this->directory));
        mkdir($this->directory.'/locks');
        $this->lockStore = new CountingLockStore(new FlockStore($this->directory.'/locks'));
        $this->locks = new LockFactory($this->lockStore);
        $config = new BackgroundProcessConfig(storageDir: $this->directory);
        $this->lifecycle = new ProcessLifecycle($config, new NullLogger(), $this->locks, TestProcessRuntime::source());
        $this->connection = self::getContainer()->get(Connection::class);
        $this->store = self::getContainer()->get(ProcessStore::class);
        $this->task = new BackgroundProcessRecoveryTask($this->store, $this->lifecycle, $config, new NullLogger());
    }

    protected function tearDown(): void
    {
        Clock::set($this->previousClock);
        TestDirectoryIsolation::removeDirectory($this->directory);
        parent::tearDown();
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testCompletedCodeModeRemainsEvenAfterReceiptConsumption(bool $background): void
    {
        [$id, $prefix, $invocation] = $this->job(true);
        $this->deferred($invocation, 'completed', $background);
        if ($background) {
            $this->connection->insert('background_completion_receipt', [
                'identity' => $invocation, 'source_run_id' => 'owner', 'accepted_destination_run_id' => 'owner',
                'destination_run_id' => 'owner', 'root_run_id' => 'owner', 'text' => '', 'forwarded_text' => '',
                'disposition' => 'consumed', 'origin' => '[]',
            ]);
        }
        mkdir($this->directory.'/workspace');
        file_put_contents($this->directory.'/workspace/keep', 'workspace');
        $this->connection->update('background_process', ['code_mode_launch' => json_encode(['workspace' => $this->directory.'/workspace'])], ['id' => $id]);
        ($this->task)();
        $this->assertNotNull($this->store->snapshot($id));
        $this->assertFileExists($prefix.'.status');
        $this->assertSame('workspace', file_get_contents($this->directory.'/workspace/keep'));
    }

    #[TestWith(['0 0\n', 'finished', 0])]
    #[TestWith(['9 1\n', 'finished (unclean)', 9])]
    #[TestWith(['0\n', null, null])]
    #[TestWith(['-1 0\n', null, null])]
    #[TestWith(['256 0\n', null, null])]
    #[TestWith(['0 0 trailing', null, null])]
    #[TestWith(["\0 0 0\n\0", null, null])]
    #[TestWith(["000 000\n", null, null])]
    #[TestWith(["0 0\r\n", null, null])]
    #[TestWith(['0 0', null, null])]
    public function testStaleBashRequiresDrainedWriterEvidence(string $marker, ?string $status, ?int $exit): void
    {
        [$id, $prefix] = $this->job(false, str_replace('\\n', "\n", $marker));
        ($this->task)();
        $row = $this->store->snapshot($id);
        $this->assertSame($status ?? 'running', $row->status->value);
        $this->assertSame($exit, $row->exitCode);
        $this->assertSame(null === $status ? null : '2026-12-01 12:00:00', $row->finishedAt?->format('Y-m-d H:i:s'));
        $this->assertFileExists($prefix.'.log', 'Recovery terminalizes Bash; existing retention owns deletion.');
    }

    public function testStoppedCauseAndStandaloneFenceArePreserved(): void
    {
        [$bash] = $this->job(false);
        $this->connection->update('background_process', ['status' => 'stopped'], ['id' => $bash]);
        [$standalone, $prefix] = $this->job(true);
        $this->connection->update('background_process', ['finished_at' => '2026-12-01 12:00:00', 'code_mode_launch' => '{"standaloneTurn":1}'], ['id' => $standalone]);
        ($this->task)();
        $this->assertSame('stopped', $this->store->snapshot($bash)->status->value);
        $this->assertNotNull($this->store->snapshot($bash)->finishedAt);
        $this->assertNotNull($this->store->snapshot($standalone));
        $this->assertFileExists($prefix.'.status');
    }

    public function testOrphansNeedExactOldExitEvidenceAndNoReferencingRow(): void
    {
        $removed = [];
        foreach (['bash', 'status-only'] as $name) {
            $prefix = $this->directory.'/'.hash('sha256', $name);
            $this->sidecars($prefix, "0 0\n", 'status-only' !== $name);
            $removed[] = $prefix;
        }
        $kept = [];
        $codeModeOrphan = $this->directory.'/code-mode-'.hash('sha256', 'orphan').'-'.hash('sha256', 'invocation');
        $this->sidecars($codeModeOrphan, "0 0\n");
        $kept[] = $codeModeOrphan;
        foreach (['missing-status', 'one-field', 'synthetic', 'recent', 'symlink', 'wrong-name'] as $name) {
            $prefix = $this->directory.'/'.('wrong-name' === $name ? $name : hash('sha256', $name));
            $this->sidecars($prefix, 'one-field' === $name ? "0\n" : ('synthetic' === $name ? "-1 0\n" : "0 0\n"));
            if ('missing-status' === $name) {
                unlink($prefix.'.status');
            } elseif ('recent' === $name) {
                touch($prefix.'.log', Clock::get()->now()->getTimestamp());
            } elseif ('symlink' === $name) {
                unlink($prefix.'.log');
                symlink($removed[0].'.log', $prefix.'.log');
            }
            $kept[] = $prefix;
        }
        [$row, $owned] = $this->job(false, "0\n");
        ($this->task)();
        foreach ($removed as $prefix) {
            $this->assertFileDoesNotExist($prefix.'.status');
        }
        foreach ($kept as $prefix) {
            $this->assertFileExists($prefix.'.pid');
        }
        $this->assertNotNull($this->store->snapshot($row));
        $this->assertFileExists($owned.'.status');
    }

    #[TestWith(['log_path', 'log', false])]
    #[TestWith(['log_path', 'pid', false])]
    #[TestWith(['status_path', 'pid', false])]
    #[TestWith(['log_path', 'log', true])]
    #[TestWith(['status_path', 'status', true])]
    public function testAnySiblingReferenceIncludingAliasedPathsKeepsOrphans(string $column, string $extension, bool $alias): void
    {
        $prefix = $this->directory.'/'.hash('sha256', 'orphan-reference');
        $this->sidecars($prefix, "0 0\n");
        $reference = $this->directory.'/'.($alias ? './' : '').basename($prefix).'.'.$extension;
        $this->store->insertRecord(['session_id' => 'other-owner', $column => $reference]);
        ($this->task)();
        foreach (['log', 'status', 'pid'] as $sibling) {
            $this->assertFileExists($prefix.'.'.$sibling);
        }
    }

    public function testTrackedRecoveryKeepsConflictingSiblingReferences(): void
    {
        [$id, $prefix] = $this->job(false);
        $this->store->insertRecord(['session_id' => 'other-owner', 'log_path' => $this->directory.'/./'.basename($prefix).'.log']);
        ($this->task)();
        $this->assertNull($this->store->snapshot($id)->finishedAt);
        $this->assertFileExists($prefix.'.log');
    }

    public function testAliasedRecordPathsRecoverThroughTheCanonicalLocation(): void
    {
        [$id, $prefix] = $this->job(false);
        $alias = $this->directory.'/./'.basename($prefix);
        $this->connection->update('background_process', ['log_path' => $alias.'.log', 'status_path' => $alias.'.status'], ['id' => $id]);
        ($this->task)();
        $this->assertNotNull($this->store->snapshot($id)->finishedAt);
        $this->assertFileExists($prefix.'.status');
    }

    public function testMismatchedSessionHashDoesNotAuthorizeRecovery(): void
    {
        [$id, $prefix] = $this->job(false);
        $this->connection->update('background_process', ['session_id' => 'different-owner'], ['id' => $id]);
        ($this->task)();
        $this->assertNull($this->store->snapshot($id)->finishedAt);
        $this->assertFileExists($prefix.'.status');
    }

    public function testRecoveredTimestampPreservesTheInstantInTheApplicationTimezone(): void
    {
        [$id, $prefix] = $this->job(false);
        $timezone = date_default_timezone_get();
        date_default_timezone_set('America/New_York');
        Clock::set(new MockClock('2026-12-03 07:00:00 America/New_York'));
        try {
            ($this->task)();
            $this->assertSame(filemtime($prefix.'.status'), $this->store->snapshot($id)->finishedAt?->getTimestamp());
        } finally {
            date_default_timezone_set($timezone);
        }
    }

    public function testLaunchLockAndNewRegistrationPreventOrphanRemoval(): void
    {
        [$free] = $this->job(false);
        $prefix = $this->directory.'/'.hash('sha256', 'owner').'-'.hash('sha256', 'launch');
        $this->sidecars($prefix, "0 0\n");
        $lock = $this->locks->createLock('bash.sidecars.'.hash('sha256', $prefix.'.status'));
        $this->assertTrue($lock->acquire());
        try {
            ($this->task)();
            $this->assertFileExists($prefix.'.status');
            $this->assertNotNull($this->store->snapshot($free)->finishedAt, 'A busy orphan must not block a free metadata candidate.');
            $id = $this->store->insertRecord(['session_id' => 'owner', 'log_path' => $prefix.'.log', 'status_path' => $prefix.'.status']);
            // Registration changed while the launch lock was held. Incomplete
            // writer evidence then keeps this active record in every later phase.
            file_put_contents($prefix.'.status', "0\n");
        } finally {
            $lock->release();
        }
        ($this->task)();
        $this->assertSame('running', $this->store->snapshot($id)->status->value);
        $this->assertFileExists($prefix.'.log');
    }

    #[TestWith(['root-symlink'])]
    #[TestWith(['outside'])]
    #[TestWith(['directory'])]
    #[TestWith(['fifo'])]
    #[TestWith(['status-symlink'])]
    #[TestWith(['age-boundary'])]
    public function testUncertainFilesystemEvidenceIsKept(string $case): void
    {
        [$id, $prefix] = $this->job(false);
        if ('root-symlink' === $case) {
            symlink($this->directory, $this->directory.'/alias');
            $config = new BackgroundProcessConfig(storageDir: $this->directory.'/alias');
            $lifecycle = new ProcessLifecycle($config, new NullLogger(), $this->locks, TestProcessRuntime::source());
            $this->task = new BackgroundProcessRecoveryTask($this->store, $lifecycle, $config, new NullLogger());
        } elseif ('outside' === $case) {
            mkdir($this->directory.'/nested');
            $nested = $this->directory.'/nested/'.basename($prefix);
            foreach (['pid', 'log', 'status'] as $extension) {
                rename($prefix.'.'.$extension, $nested.'.'.$extension);
            }
            $prefix = $nested;
            $this->connection->update('background_process', ['log_path' => $prefix.'.log', 'status_path' => $prefix.'.status'], ['id' => $id]);
        } elseif ('status-symlink' === $case) {
            rename($prefix.'.status', $this->directory.'/marker');
            symlink($this->directory.'/marker', $prefix.'.status');
        } elseif ('age-boundary' === $case) {
            touch($prefix.'.status', Clock::get()->now()->getTimestamp() - 86400);
        } else {
            unlink($prefix.'.log');
            if ('directory' === $case) {
                mkdir($prefix.'.log');
            } else {
                posix_mkfifo($prefix.'.log', 0600);
            }
        }
        ($this->task)();
        $this->assertNull($this->store->snapshot($id)->finishedAt);
        $this->assertFileExists($prefix.'.pid');
        $this->assertTrue(file_exists($prefix.'.status'));
    }

    public function testManyOrphansProgressThroughBoundedLockChunks(): void
    {
        for ($i = 0; $i < 129; ++$i) {
            $this->sidecars($this->directory.'/'.hash('sha256', 'batch-orphan-'.$i), "0 0\n", false);
        }
        $sql = self::getContainer()->get('test.sql_logger');
        $sql->records = [];
        ($this->task)();
        $queries = array_column(array_column($sql->records, 'context'), 'sql');
        $this->assertSame(64, $this->lockStore->peak);
        $this->assertSame(0, $this->lockStore->held);
        $this->assertCount(4, $queries, 'One candidate selection and one snapshot per locked chunk.');
        $this->assertSame([], glob($this->directory.'/*.status'));
    }

    public function testSmallCatalogReferenceSnapshotCost(): void
    {
        $sql = self::getContainer()->get('test.sql_logger');
        $sql->records = [];
        ($this->task)();
        $this->assertCount(1, array_column(array_column($sql->records, 'context'), 'sql'), 'An empty recovery pass does not scan references.');

        $paths = [];
        $expected = [];
        for ($i = 0; $i < 100; ++$i) {
            [$id, $prefix] = $this->job(false, files: false);
            if ($i < 64) {
                $paths[] = $prefix.'.status';
                $expected[$prefix.'.status'] = [$id];
            }
        }
        $locks = $this->lifecycle->trySidecarLocks($paths);
        try {
            $this->assertCount(64, $locks);
            $sql->records = [];
            $start = hrtime(true);
            $references = $this->store->sidecarReferences(array_keys($locks));
            $elapsed = (hrtime(true) - $start) / 1_000_000;
            $queries = array_column(array_column($sql->records, 'context'), 'sql');
            fwrite(\STDERR, \sprintf("reference_fixture rows=100 keys=64 queries=%d elapsed_ms=%.3f\n", \count($queries), $elapsed));
            $this->assertEquals($expected, $references);
            $this->assertCount(1, $queries);
        } finally {
            foreach ($locks as $lock) {
                $lock->release();
            }
        }

        $sql->records = [];
        ($this->task)();
        $this->assertCount(5, array_column(array_column($sql->records, 'context'), 'sql'), 'Markerless rows still take one eligibility recheck and reference scan per chunk, but no UPDATE.');
    }

    public function testMetadataAndDirectoryWorkAreBoundedWithoutDependingOnEntryOrder(): void
    {
        for ($i = 0; $i < 501; ++$i) {
            $this->job(false, "0 0\n", files: false);
        }
        [$last] = $this->job(false);
        ($this->task)();
        $this->assertNull($this->store->snapshot($last)->finishedAt);
        ($this->task)();
        $this->assertNotNull($this->store->snapshot($last)->finishedAt);
        $paths = [];
        for ($i = 0; $i < 1001; ++$i) {
            $prefix = $this->directory.'/'.hash('sha256', 'orphan-'.$i);
            $this->sidecars($prefix, "0 0\n", false);
            $paths[] = $prefix.'.status';
        }
        ($this->task)();
        $this->assertGreaterThanOrEqual(501, \count(array_filter($paths, is_file(...))));
        for ($pass = 0; $pass < 6; ++$pass) {
            ($this->task)();
        }
        $this->assertSame([], array_values(array_filter($paths, is_file(...))));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testForeignLiveRowlessAndTrackedWritersSurvive(bool $namespace): void
    {
        // Only real processes/namespace boundaries can prove writer survival;
        // pipe readiness/release is synchronization, three seconds only a safety cap.
        $commandPrefix = [];
        if ($namespace) {
            $unshare = (new ExecutableFinder())->find('unshare');
            if (null === $unshare) {
                $this->markTestSkipped('unshare unavailable');
            }
            $commandPrefix = [$unshare, '--user', '--map-root-user', '--pid', '--fork', '--mount-proc'];
            $probe = Process::start([...$commandPrefix, 'true']);
            if (0 !== $probe->join(new TimeoutCancellation(3))) {
                $this->markTestSkipped(buffer($probe->getStderr()));
            }
        }
        foreach ([false, true] as $codeMode) {
            [$id, $prefix, $invocation] = $this->job($codeMode);
            if ($codeMode) {
                $this->deferred($invocation, 'completed', false);
            }
            unlink($prefix.'.status');
            $orphan = $this->directory.'/'.hash('sha256', 'live-orphan');
            $this->sidecars($orphan, "0 0\n");
            unlink($orphan.'.status');
            $command = $codeMode
                ? [\PHP_BINARY, '-r', 'echo "ready\n"; fgets(STDIN); file_put_contents($argv[1], "alive");', $prefix.'.log']
                : ['bash', '-c', 'printf "ready\\n"; IFS= read -r release; printf alive > "$1"', 'writer', $orphan.'.log'];
            $process = Process::start([...$commandPrefix, ...$command]);
            try {
                $this->assertSame('ready', (new BufferedReader($process->getStdout()))->readUntil("\n", new TimeoutCancellation(3)));
                for ($pass = 0; $pass < 3; ++$pass) {
                    ($this->task)();
                    $this->assertSame('running', $this->store->snapshot($id)->status->value);
                    $this->assertSame('evidence', file_get_contents($prefix.'.log'));
                    $this->assertSame('evidence', file_get_contents($orphan.'.log'));
                }
                $process->getStdin()->write("release\n");
            } finally {
                $process->getStdin()->close();
                $exit = $process->join(new TimeoutCancellation(3));
            }
            $this->assertSame(0, $exit);
            $this->assertSame('alive', file_get_contents(($codeMode ? $prefix : $orphan).'.log'));
        }
    }

    public function testNativeCodeModeExitMarkerMustNotRemoveAnInheritedLiveLogWriter(): void
    {
        // The native direct-redirection contract cannot be proved with fixture
        // markers: an exited script can leave a descendant holding its stdout.
        // Socket barriers establish readiness/exit; timeouts only bound failure.
        [$id, $prefix, $invocation] = $this->job(true, files: false);
        $this->deferred($invocation, 'completed', false);
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $address = 'tcp://'.stream_socket_get_name($server, false);
        $script = $this->directory.'/descendant.php';
        $body = <<<'PHP'
<?php
if (pcntl_fork() !== 0) { exit(0); }
$socket = stream_socket_client($argv[1]);
stream_set_timeout($socket, 5);
fwrite($socket, "writer\n");
if ("release\n" !== fgets($socket)) { fclose($socket); exit(73); }
fwrite(STDOUT, "still writing\n");
fflush(STDOUT);
fwrite($socket, "done\n");
fclose($socket);
PHP;
        file_put_contents($script, $body);
        $afterExit = escapeshellarg(\PHP_BINARY).' -r '.escapeshellarg('$s=stream_socket_client($argv[1]); fwrite($s,"exit\n"); fclose($s);').' '.escapeshellarg($address);
        $writer = null;
        try {
            $this->lifecycle->launchProcess(escapeshellarg(\PHP_BINARY).' '.escapeshellarg($script).' '.escapeshellarg($address), $prefix.'.pid', $prefix.'.log', $prefix.'.status', $afterExit);
            $seen = [];
            for ($i = 0; $i < 2; ++$i) {
                $socket = stream_socket_accept($server, 5);
                $this->assertIsResource($socket);
                stream_set_timeout($socket, 5);
                $role = trim(fgets($socket));
                $seen[] = $role;
                if ('writer' === $role) {
                    $writer = $socket;
                } else {
                    fclose($socket);
                }
            }
            sort($seen);
            $this->assertSame(['exit', 'writer'], $seen);
            $this->assertSame("0\n", file_get_contents($prefix.'.status'));
            foreach (['pid', 'log', 'status'] as $extension) {
                touch($prefix.'.'.$extension, (new \DateTimeImmutable('2026-12-01 12:00:00 UTC'))->getTimestamp());
            }
            ($this->task)();
            $this->assertFileExists($prefix.'.log', 'Native script exit did not drain this live inherited writer.');
            $this->assertNotNull($this->store->snapshot($id));
        } finally {
            if (\is_resource($writer)) {
                fwrite($writer, "release\n");
                $this->assertSame("done\n", fgets($writer));
                fclose($writer);
            }
            fclose($server);
        }
        $this->assertStringContainsString("still writing\n", file_get_contents($prefix.'.log'));
    }

    /** @param array<string, mixed> $options */
    protected static function createKernel(array $options = []): Kernel
    {
        return new SqlLoggingKernel('test', false);
    }

    /** @return array{int, string, string} */
    private function job(bool $codeMode, ?string $marker = null, bool $files = true): array
    {
        $invocation = bin2hex(random_bytes(16));
        $prefix = $this->directory.'/'.($codeMode ? 'code-mode-' : '').hash('sha256', 'owner').'-'.hash('sha256', $invocation);
        $id = $this->store->insertRecord(['session_id' => 'owner', 'code_mode_id' => $codeMode ? $invocation : null, 'code_mode_launch' => '{}', 'log_path' => $prefix.'.log', 'status_path' => $prefix.'.status']);
        if ($files) {
            $this->sidecars($prefix, $marker ?? ($codeMode ? "0\n" : "0 0\n"));
        }

        return [$id, $prefix, $invocation];
    }

    private function sidecars(string $prefix, string $marker, bool $all = true): void
    {
        foreach ($all ? ['pid', 'log', 'status'] : ['status'] as $extension) {
            file_put_contents($prefix.'.'.$extension, 'status' === $extension ? $marker : 'evidence');
            touch($prefix.'.'.$extension, (new \DateTimeImmutable('2026-12-01 12:00:00 UTC'))->getTimestamp());
        }
    }

    private function deferred(string $invocation, string $status, bool $background): void
    {
        $record = new DeferredToolCompletion();
        $record->deferredId = $invocation;
        $record->runId = 'owner';
        $record->toolCallId = $invocation;
        $record->toolName = 'code_mode';
        $record->status = DeferredToolCompletionStatusEnum::from($status);
        $record->backgroundedAt = $background ? new \DateTimeImmutable('2026-12-01') : null;
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $manager->persist($record);
        $manager->flush();
    }
}
