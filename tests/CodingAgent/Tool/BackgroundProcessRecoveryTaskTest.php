<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Tool;

use Amp\ByteStream\BufferedReader;
use Amp\Process\Process;
use Amp\TimeoutCancellation;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DbalException;
use Doctrine\ORM\EntityManagerInterface;
use Ineersa\AgentCore\Contract\Tool\DeferredToolCompletionStatusEnum;
use Ineersa\CodingAgent\Config\BackgroundProcessConfig;
use Ineersa\CodingAgent\Entity\BackgroundProcessRepository;
use Ineersa\CodingAgent\Entity\DeferredToolCompletion;
use Ineersa\CodingAgent\Kernel;
use Ineersa\CodingAgent\Runtime\InProcess\InMemoryRuntimeEventSink;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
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
        $this->task = new BackgroundProcessRecoveryTask($this->store, self::getContainer()->get(BackgroundProcessRepository::class), $this->lifecycle, $config, new NullLogger());
    }

    protected function tearDown(): void
    {
        Clock::set($this->previousClock);
        TestDirectoryIsolation::removeDirectory($this->directory);
        parent::tearDown();
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testCompletedCodeModeRetiresAfterSevenDaysAndReceiptConsumption(bool $background): void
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
        $cutoff = Clock::get()->now()->modify('-7 days')->getTimestamp();
        touch($prefix.'.status', $cutoff + 1);
        ($this->task)();
        $this->assertSame($background ? 'running' : 'finished', $this->store->snapshot($id)->status->value);
        $this->assertFileExists($prefix.'.status');
        touch($prefix.'.status', $cutoff);
        ($this->task)();
        $this->assertSame($background ? 'running' : 'finished', $this->store->snapshot($id)->status->value);
        $this->assertFileExists($prefix.'.status');
        touch($prefix.'.status', $cutoff - 1);
        touch($prefix.'.log', $cutoff + 1);
        ($this->task)();
        $this->assertNull($this->store->snapshot($id));
        foreach (['pid', 'status', 'log'] as $suffix) {
            $this->assertFileDoesNotExist($prefix.'.'.$suffix);
        }
        $this->assertSame('completed', $this->connection->fetchOne('SELECT status FROM tool_deferred_completion WHERE deferred_id = ?', [$invocation]));
        if ($background) {
            $this->assertSame('consumed', $this->connection->fetchOne('SELECT disposition FROM background_completion_receipt WHERE identity = ?', [$invocation]));
        }
        $this->assertSame('workspace', file_get_contents($this->directory.'/workspace/keep'));
    }

    #[TestWith(["-1\n"])]
    #[TestWith(["128\n"])]
    #[TestWith(["255\n"])]
    #[TestWith(["00\n"])]
    #[TestWith(["0 0\n"])]
    #[TestWith(["0\r\n"])]
    #[TestWith(['0'])]
    public function testAmbiguousCodeModeMarkersAreNotClassifiedOrRemoved(string $marker): void
    {
        [$id, $prefix, $invocation] = $this->job(true, $marker);
        $this->deferred($invocation, 'completed', false);
        touch($prefix.'.status', Clock::get()->now()->modify('-8 days')->getTimestamp());
        ($this->task)();
        $this->assertSame('running', $this->store->snapshot($id)->status->value);
        $this->assertFileExists($prefix.'.status');
    }

    #[TestWith(['missing', false, false, false])]
    #[TestWith(['pending', false, false, false])]
    #[TestWith(['completed', true, false, false])]
    #[TestWith(['missing', false, true, false])]
    #[TestWith(['missing', false, true, true])]
    #[TestWith(['completed', false, true, false])]
    #[TestWith(['completed', false, true, true])]
    public function testCodeModeClassificationDoesNotDependOnRetirementGates(string $deferred, bool $background, bool $standalone, bool $fenced): void
    {
        [$id, $prefix, $invocation] = $this->job(true, "127\n");
        if ('missing' !== $deferred) {
            $this->deferred($invocation, $deferred, $background);
        }
        $fence = $fenced ? '2026-12-03 12:00:00' : null;
        $this->connection->update('background_process', [
            'code_mode_launch' => json_encode(['standaloneTurn' => $standalone ? 0 : null]),
            'finished_at' => $fence,
        ], ['id' => $id]);
        touch($prefix.'.status', Clock::get()->now()->modify('-8 days')->getTimestamp());
        ($this->task)();
        if ($fenced && 'missing' === $deferred) {
            $this->assertNull($this->store->snapshot($id));
            $this->assertFileDoesNotExist($prefix.'.status');

            return;
        }
        $this->assertSame($background ? 'running' : 'finished', $this->store->snapshot($id)->status->value);
        $this->assertNull($this->connection->fetchOne('SELECT started_at FROM background_process WHERE id = ?', [$id]));
        $this->assertFileExists($prefix.'.status');
    }

    public function testRecoveryDoesNotPublishOrConsumeAnotherOwnersBackgroundClaim(): void
    {
        $run = self::getContainer()->get(HatfieldSessionStore::class)->createSession('code-mode maintenance observation');
        [$id, $prefix, $invocation] = $this->job(true, run: $run);
        $this->deferred($invocation, 'completed', true, $run);
        touch($prefix.'.status', Clock::get()->now()->modify('-8 days')->getTimestamp());
        $this->connection->insert('background_completion_receipt', [
            'identity' => $invocation, 'source_run_id' => $run, 'accepted_destination_run_id' => $run,
            'destination_run_id' => $run, 'root_run_id' => $run, 'text' => '', 'forwarded_text' => '',
            'disposition' => 'forwarding', 'origin' => '[]',
        ]);
        $other = self::getContainer()->get(HatfieldSessionStore::class)->createSession('other maintenance owner');
        [$foreground] = $this->job(true, run: $other);
        $sink = self::getContainer()->get(InMemoryRuntimeEventSink::class);
        $stdout = getenv('HATFIELD_CONSUMER_STDOUT_EVENTS');
        putenv('HATFIELD_CONSUMER_STDOUT_EVENTS=0');
        try {
            $this->store->observeCodeModeBackgroundJob($run, $invocation, false);
            $this->assertSame(['background_job.started'], array_column(iterator_to_array($sink->drain($run)), 'type'));
            $claim = $this->connection->fetchOne('SELECT started_at FROM background_process WHERE id = ?', [$id]);
            $this->assertIsString($claim);
            ($this->task)();
            $this->assertSame('running', $this->store->snapshot($id)->status->value);
            $this->assertSame('finished', $this->store->snapshot($foreground)->status->value);
            $this->assertFileExists($prefix.'.status');
            $this->assertSame($claim, $this->connection->fetchOne('SELECT started_at FROM background_process WHERE id = ?', [$id]));
            $this->assertNull($this->store->snapshot($id)->finishedAt);
            $this->assertSame([], iterator_to_array($sink->drain($run)));
            $this->assertSame([], iterator_to_array($sink->drain($other)));
            $this->store->observeCodeModeBackgroundJob($run, $invocation, true);
            $this->assertSame(['background_job.ended'], array_column(iterator_to_array($sink->drain($run)), 'type'));
        } finally {
            putenv(false === $stdout ? 'HATFIELD_CONSUMER_STDOUT_EVENTS' : 'HATFIELD_CONSUMER_STDOUT_EVENTS='.$stdout);
        }
    }

    public function testCodeModeDeleteFailurePreservesMarkerForTrackedRetry(): void
    {
        [$id, $prefix, $invocation] = $this->job(true);
        $this->deferred($invocation, 'completed', false);
        touch($prefix.'.status', Clock::get()->now()->getTimestamp() - 8 * 86400);
        $this->connection->executeStatement("CREATE TEMP TRIGGER refuse_code_mode_delete BEFORE DELETE ON background_process BEGIN SELECT RAISE(ABORT, 'injected catalog refusal'); END");
        try {
            try {
                ($this->task)();
                $this->fail('Catalog failure must propagate.');
            } catch (DbalException $exception) {
                $this->assertStringContainsString('injected catalog refusal', $exception->getMessage());
            }
            $this->assertNotNull($this->store->snapshot($id));
            $this->assertFileDoesNotExist($prefix.'.pid');
            $this->assertFileDoesNotExist($prefix.'.log');
            $this->assertFileExists($prefix.'.status');
            $this->assertSame("0\n", file_get_contents($prefix.'.status'));
        } finally {
            $this->connection->executeStatement('DROP TRIGGER refuse_code_mode_delete');
        }
        $sql = self::getContainer()->get('test.sql_logger');
        $sql->records = [];
        ($this->task)();
        $this->assertNull($this->store->snapshot($id));
        $this->assertFileDoesNotExist($prefix.'.status');
        $queries = array_column(array_column($sql->records, 'context'), 'sql');
        $this->assertSame([], array_values(array_filter($queries, static fn (string $query): bool => str_starts_with($query, 'UPDATE background_process'))));
    }

    public function testYoungStatusKeepsCodeModeWithOldCatalogTimestampsAndWrongReceiptKeepsItWhenOld(): void
    {
        [$id, $prefix, $invocation] = $this->job(true);
        $this->deferred($invocation, 'completed', true);
        $old = '2026-11-01 00:00:00';
        $this->connection->update('background_process', [
            'created_at' => $old, 'started_at' => $old, 'updated_at' => $old, 'finished_at' => $old,
            'status' => 'finished',
        ], ['id' => $id]);
        $this->connection->insert('background_completion_receipt', [
            'identity' => 'other-'.$invocation, 'source_run_id' => 'owner', 'accepted_destination_run_id' => 'owner',
            'destination_run_id' => 'owner', 'root_run_id' => 'owner', 'text' => '', 'forwarded_text' => '',
            'disposition' => 'consumed', 'origin' => '[]',
        ]);
        touch($prefix.'.status', Clock::get()->now()->getTimestamp() - 8 * 86400);
        ($this->task)();
        $this->assertNotNull($this->store->snapshot($id));
        $this->assertFileExists($prefix.'.status');
        $this->connection->update('background_completion_receipt', ['identity' => $invocation], ['identity' => 'other-'.$invocation]);
        touch($prefix.'.status', Clock::get()->now()->getTimestamp());
        ($this->task)();
        $this->assertNotNull($this->store->snapshot($id));
        $this->assertFileExists($prefix.'.status');
    }

    public function testOldCodeModeOrphansNeedExactNamesAndNoSiblingReferences(): void
    {
        $stem = $this->directory.'/code-mode-'.hash('sha256', 'rowless').'-';
        $paths = [];
        foreach (['status-only', 'young', 'boundary', 'bad-marker', 'bad-name', 'referenced', 'symlink'] as $case) {
            $prefix = $stem.('bad-name' === $case ? 'bad' : hash('sha256', $case));
            $this->sidecars($prefix, 'bad-marker' === $case ? "0 0\n" : "0\n", 'status-only' !== $case);
            if ('young' !== $case) {
                touch($prefix.'.status', Clock::get()->now()->modify('boundary' === $case ? '-7 days' : '-8 days')->getTimestamp());
            }
            $paths[$case] = $prefix;
        }
        // Status-only is the on-disk state after catalog deletion but before marker cleanup.
        $this->assertFileExists($paths['status-only'].'.status');
        unlink($paths['symlink'].'.log');
        symlink($paths['status-only'].'.status', $paths['symlink'].'.log');
        $this->store->insertRecord(['session_id' => 'unrelated', 'log_path' => $this->directory.'/./'.basename($paths['referenced']).'.pid']);
        ($this->task)();
        $this->assertFileDoesNotExist($paths['status-only'].'.status');
        unset($paths['status-only']);
        foreach ($paths as $prefix) {
            $this->assertFileExists($prefix.'.status');
        }
    }

    public function testAmbiguousTrackedCodeModeIdentityIsUntouched(): void
    {
        [$conflicting, $exact, $invocation] = $this->job(true);
        $this->deferred($invocation, 'completed', false);
        $this->store->insertRecord(['session_id' => 'unrelated', 'status_path' => $this->directory.'/./'.basename($exact).'.pid']);
        [$mismatched, $wrong, $invocation] = $this->job(true);
        $this->deferred($invocation, 'completed', false);
        $this->connection->update('background_process', ['session_id' => 'different-owner'], ['id' => $mismatched]);
        foreach ([$exact, $wrong] as $prefix) {
            touch($prefix.'.status', Clock::get()->now()->modify('-8 days')->getTimestamp());
        }
        ($this->task)();
        foreach ([$conflicting => $exact, $mismatched => $wrong] as $id => $prefix) {
            $this->assertSame('running', $this->store->snapshot($id)->status->value);
            $this->assertFileExists($prefix.'.status');
        }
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
            $this->task = new BackgroundProcessRecoveryTask($this->store, self::getContainer()->get(BackgroundProcessRepository::class), $lifecycle, $config, new NullLogger());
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
            $hash = hash('sha256', 'batch-orphan-'.$i);
            $codeMode = 0 === $i % 2;
            $prefix = $this->directory.'/'.($codeMode ? 'code-mode-'.hash('sha256', 'owner').'-' : '').$hash;
            $this->sidecars($prefix, $codeMode ? "0\n" : "0 0\n", false);
            touch($prefix.'.status', Clock::get()->now()->modify('-8 days')->getTimestamp());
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
            $this->job(0 === $i % 2, files: false);
        }
        [$last] = $this->job(true);
        ($this->task)();
        $this->assertSame('running', $this->store->snapshot($last)->status->value);
        ($this->task)();
        $this->assertSame('finished', $this->store->snapshot($last)->status->value);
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

    public function testOldNativeCodeModeExitAllowsRetiringLogWithInheritedLiveWriter(): void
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
            $this->lifecycle->launchProcess('cd '.escapeshellarg($this->directory).' && exec '.escapeshellarg(\PHP_BINARY).' '.escapeshellarg($script).' '.escapeshellarg($address), $prefix.'.pid', $prefix.'.log', $prefix.'.status', $afterExit);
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
                touch($prefix.'.'.$extension, (new \DateTimeImmutable('2026-11-25 12:00:00 UTC'))->getTimestamp());
            }
            ($this->task)();
            $this->assertFileDoesNotExist($prefix.'.log');
            $this->assertNull($this->store->snapshot($id));
        } finally {
            if (\is_resource($writer)) {
                fwrite($writer, "release\n");
                $this->assertSame("done\n", fgets($writer));
                fclose($writer);
            }
            fclose($server);
        }
        $this->assertFileDoesNotExist($prefix.'.log');
    }

    /** @param array<string, mixed> $options */
    protected static function createKernel(array $options = []): Kernel
    {
        return new SqlLoggingKernel('test', false);
    }

    /** @return array{int, string, string} */
    private function job(bool $codeMode, ?string $marker = null, bool $files = true, string $run = 'owner'): array
    {
        $invocation = bin2hex(random_bytes(16));
        $prefix = $this->directory.'/'.($codeMode ? 'code-mode-' : '').hash('sha256', $run).'-'.hash('sha256', $invocation);
        $id = $this->store->insertRecord(['session_id' => $run, 'code_mode_id' => $codeMode ? $invocation : null, 'code_mode_launch' => '{}', 'log_path' => $prefix.'.log', 'status_path' => $prefix.'.status']);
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

    private function deferred(string $invocation, string $status, bool $background, string $run = 'owner'): void
    {
        $record = new DeferredToolCompletion();
        $record->deferredId = $invocation;
        $record->runId = $run;
        $record->toolCallId = $invocation;
        $record->toolName = 'code_mode';
        $record->status = DeferredToolCompletionStatusEnum::from($status);
        $record->backgroundedAt = $background ? new \DateTimeImmutable('2026-12-01') : null;
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $manager->persist($record);
        $manager->flush();
    }
}
