<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Migrations;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20260601152619;
use DoctrineMigrations\Version20260607000000;
use DoctrineMigrations\Version20260617141001;
use DoctrineMigrations\Version20260713120000;
use DoctrineMigrations\Version20260715120000;
use DoctrineMigrations\Version20261019185942;
use DoctrineMigrations\Version20261021034317;
use DoctrineMigrations\Version20261022235428;
use DoctrineMigrations\Version20261030155748;
use DoctrineMigrations\Version20261208230438;
use DoctrineMigrations\Version20261214014641;
use DoctrineMigrations\Version20261222002817;
use Ineersa\CodingAgent\Migrations\ApplicationMigrationExecutor;
use Ineersa\CodingAgent\Tests\Support\PreCodeModeCleanupSchema;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\NullLogger;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

/**
 * @psalm-suppress PropertyNotSetInConstructor
 */

/**
 * Regression: runtime startup uses ApplicationMigrationExecutor's explicit
 * explicit application migration list (not filesystem discovery). Messenger
 * migrations no longer create messenger_messages; queues use sqlite-queue.
 */
final class ApplicationMigrationExecutorTest extends IsolatedKernelTestCase
{
    private string $isolatedDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolatedDir = TestDirectoryIsolation::createProjectTempDir('migration-executor-test');
    }

    protected function tearDown(): void
    {
        TestDirectoryIsolation::removeDirectory($this->isolatedDir);
        parent::tearDown();
    }

    /** Startup applies only the listed migrations, in this order; an unlisted file never runs in a packaged build. */
    public function testEveryMigrationFileIsListedInVersionOrder(): void
    {
        $files = glob(\dirname(__DIR__, 3).'/migrations/application/*.php');
        $this->assertNotEmpty($files);

        $this->assertSame(
            array_map(static fn (string $file): string => 'DoctrineMigrations\\'.basename($file, '.php'), $files),
            (new \ReflectionClassConstant(ApplicationMigrationExecutor::class, 'KNOWN_MIGRATIONS'))->getValue(),
        );
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testBashRebuildPreservesRetiredRecordHighWater(bool $survivingRow): void
    {
        $connection = $this->createSqliteConnection($this->isolatedDir.'/bash-high-water.sqlite');
        (new ApplicationMigrationExecutor($connection, new NullLogger()))();
        PreCodeModeCleanupSchema::restore($connection);
        $row = ['pid' => 12345, 'session_id' => 'historical', 'command' => 'finished', 'log_path' => 'log', 'status_path' => 'status', 'started_at' => '2026-10-31 00:00:00', 'stopped_by_user' => 0, 'status' => 'finished', 'created_at' => '2026-10-31 00:00:00', 'updated_at' => '2026-10-31 00:00:00'];
        if ($survivingRow) {
            $connection->insert('background_process', ['id' => 41, ...$row]);
        }
        $connection->insert('background_process', ['id' => 900, ...$row]);
        $connection->delete('background_process', ['id' => 900]);
        foreach (['down', 'up'] as $direction) {
            $migration = new Version20261030155748($connection, new NullLogger());
            $migration->$direction(new Schema());
            foreach ($migration->getSql() as $query) {
                $connection->executeStatement($query->getStatement());
            }
            $this->assertSame(900, (int) $connection->fetchOne("SELECT seq FROM sqlite_sequence WHERE name = 'background_process'"));
            $this->assertSame($survivingRow ? [41] : [], array_map('intval', $connection->fetchFirstColumn('SELECT id FROM background_process')));
        }
        $connection->insert('background_process', $row);
        $this->assertSame(901, (int) $connection->lastInsertId(), 'A retained receipt for record 900 must never name a new job.');
    }

    public function testCodeModeCleanupPreservesOtherJobsReceiptsAndDeferredCalls(): void
    {
        $db = $this->createSqliteConnection($this->isolatedDir.'/before-cleanup.sqlite');
        (new ApplicationMigrationExecutor($db, new NullLogger()))();
        PreCodeModeCleanupSchema::restore($db);
        $timestamps = ['created_at' => '2026-12-10', 'updated_at' => '2026-12-10'];
        $process = $timestamps + ['session_id' => 'owner', 'command' => 'echo ok', 'log_path' => 'log', 'status_path' => 'status', 'stopped_by_user' => 0, 'status' => 'running'];
        $db->insert('background_process', ['id' => 41, 'pid' => 12345] + $process);
        $db->insert('background_process', ['id' => 87, 'code_mode_id' => 'old', 'code_mode_launch' => '{}'] + $process);
        $db->insert('background_process', ['id' => 900] + $process);
        $db->delete('background_process', ['id' => 900]);
        foreach (['code_mode', 'agent_steer'] as $tool) {
            $db->insert('tool_deferred_completion', $timestamps + [
                'deferred_id' => $tool, 'run_id' => 'owner', 'turn_no' => 1, 'step_id' => 'step',
                'attempt' => 1, 'idempotency_key' => $tool, 'tool_call_id' => $tool, 'tool_name' => $tool,
                'body_reference_json' => '{}', 'order_index' => 0, 'status' => 'pending',
                'continuation_required' => (int) ('code_mode' === $tool), 'ready_at' => '2026-12-10',
            ]);
        }
        foreach ([
            'old' => ['deferred_id' => 'code_mode'],
            'background-process-41' => [],
            'reused' => ['deferred_id' => 'code_mode', 'disposition' => 'consumed'],
            'code-mode-notice:019aa059-20b0-70b0-b826-61906b235a6e' => ['origin' => '{"tool_call_id":"host","retire_on_owner_cancel":true}'],
            'code-mode-notice:host:call' => ['origin' => '{"tool_call_id":"host","retire_on_owner_cancel":true}'],
            'code-mode-notice:other:call' => ['origin' => '{"interrupted":false,"retire_on_owner_cancel":true}'],
        ] as $identity => $fields) {
            $db->insert('background_completion_receipt', $fields + [
                'identity' => $identity, 'source_run_id' => 'child', 'accepted_destination_run_id' => 'owner',
                'destination_run_id' => 'owner', 'root_run_id' => 'owner', 'text' => 'body', 'forwarded_text' => 'forwarded',
                'disposition' => 'pending',
            ]);
            $db->insert('run_command', ['run_id' => 'owner', 'idempotency_key' => $identity, 'payload' => 'body', 'payload_hash' => 'hash']);
        }
        $db->insert('run_command', ['run_id' => 'other', 'idempotency_key' => 'old', 'payload' => 'body', 'payload_hash' => 'hash']);

        (new ApplicationMigrationExecutor($db, new NullLogger()))();

        $this->assertSame([41], $db->fetchFirstColumn('SELECT id FROM background_process'));
        $this->assertArrayNotHasKey('idx_deferred_active_tool', $db->createSchemaManager()->listTableIndexes('tool_deferred_completion'));
        $this->assertSame(['tool_name' => 'agent_steer', 'ready_at' => '2026-12-10'], $db->fetchAssociative('SELECT tool_name, ready_at FROM tool_deferred_completion'));
        $this->assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM tool_deferred_completion'));
        $this->assertSame(['background-process-41', 'code-mode-notice:other:call'], $db->fetchFirstColumn('SELECT identity FROM background_completion_receipt ORDER BY identity'));
        $this->assertSame(['background-process-41', 'reused', 'code-mode-notice:other:call', 'old'], $db->fetchFirstColumn('SELECT idempotency_key FROM run_command ORDER BY id'));
        $db->insert('background_process', $process);
        $this->assertSame(901, (int) $db->lastInsertId(), 'A retained receipt must never name a new job.');
        foreach ([
            'background_process' => ['code_mode_id', 'code_mode_launch'],
            'tool_deferred_completion' => ['backgrounded_at', 'interruption_reason', 'continuation_required', 'accepted_result_reference_json'],
            'background_completion_receipt' => ['deferred_id', 'invocation_reference_json'],
        ] as $table => $removed) {
            $this->assertSame([], array_intersect($removed, array_keys($db->createSchemaManager()->listTableColumns($table))));
        }
    }

    public function testDraftMigrationKeepsExistingRowsNonDraft(): void
    {
        $connection = $this->createSqliteConnection($this->isolatedDir.'/before-draft.sqlite');
        $executor = new ApplicationMigrationExecutor($connection, new NullLogger());
        $executor();
        // Recreate the exact pre-migration column shape on the executor-built schema.
        $connection->executeStatement('ALTER TABLE hatfield_session DROP COLUMN draft');
        $connection->delete('doctrine_migration_versions', ['version' => 'Version20261130001201']);
        $connection->insert('hatfield_session', ['id' => 42, 'cwd' => '/example', 'name' => 'existing', 'created_at' => '2026-11-30', 'updated_at' => '2026-11-30']);
        (new ApplicationMigrationExecutor($connection, new NullLogger()))();
        $this->assertSame(0, $connection->fetchOne('SELECT draft FROM hatfield_session WHERE id = 42'));
    }

    public function testTemporaryMigrationKeepsExistingRowsKept(): void
    {
        $connection = $this->createSqliteConnection($this->isolatedDir.'/before-temporary.sqlite');
        $executor = new ApplicationMigrationExecutor($connection, new NullLogger());
        $executor();
        // Recreate the exact pre-migration column shape on the executor-built schema.
        $connection->executeStatement('ALTER TABLE hatfield_session DROP COLUMN is_temporary');
        $connection->delete('doctrine_migration_versions', ['version' => 'Version20261205032113']);
        $connection->insert('hatfield_session', ['id' => 42, 'cwd' => '/example', 'name' => 'existing', 'created_at' => '2026-12-05', 'updated_at' => '2026-12-05']);
        (new ApplicationMigrationExecutor($connection, new NullLogger()))();
        $this->assertSame(0, $connection->fetchOne('SELECT is_temporary FROM hatfield_session WHERE id = 42'));
    }

    public function testGoalColumnsAreDroppedAndSessionsWithStoredGoalsAreKept(): void
    {
        $connection = $this->createSqliteConnection($this->isolatedDir.'/before-goal-removal.sqlite');
        $executor = new ApplicationMigrationExecutor($connection, new NullLogger());
        $executor();
        // Recreate the exact pre-migration column shape on the executor-built schema.
        foreach ([Version20261222002817::class, Version20261214014641::class, Version20261208230438::class] as $later) {
            PreCodeModeCleanupSchema::revert($connection, $later);
        }
        $connection->executeStatement('ALTER TABLE hatfield_session ADD COLUMN goal CLOB DEFAULT NULL');
        $connection->executeStatement('ALTER TABLE hatfield_session ADD COLUMN goal_paused BOOLEAN DEFAULT 0 NOT NULL');
        $connection->delete('doctrine_migration_versions', ['version' => 'Version20261208041945']);
        $connection->insert('hatfield_session', ['id' => 42, 'cwd' => '/example', 'name' => 'existing', 'goal' => 'Ship it', 'goal_paused' => 1, 'created_at' => '2026-12-07', 'updated_at' => '2026-12-07']);
        // A deleted higher id must stay retired across the table rebuild.
        $connection->insert('hatfield_session', ['id' => 43, 'cwd' => '/example', 'name' => 'deleted', 'created_at' => '2026-12-07', 'updated_at' => '2026-12-07']);
        $connection->delete('hatfield_session', ['id' => 43]);
        (new ApplicationMigrationExecutor($connection, new NullLogger()))();
        $columns = $connection->createSchemaManager()->listTableColumns('hatfield_session');
        $this->assertArrayNotHasKey('goal', $columns);
        $this->assertArrayNotHasKey('goal_paused', $columns);
        $this->assertSame('existing', $connection->fetchOne('SELECT name FROM hatfield_session WHERE id = 42'));
        $connection->insert('hatfield_session', ['cwd' => '/example', 'name' => 'next', 'created_at' => '2026-12-08', 'updated_at' => '2026-12-08']);
        $this->assertSame(44, (int) $connection->lastInsertId());
    }

    public function testClientSystemPromptMigrationKeepsExistingRowsAndARetiredId(): void
    {
        $connection = $this->createSqliteConnection($this->isolatedDir.'/before-client-system-prompt.sqlite');
        (new ApplicationMigrationExecutor($connection, new NullLogger()))();
        // Recreate the exact pre-migration column shape on the executor-built schema.
        $connection->executeStatement('ALTER TABLE hatfield_session DROP COLUMN client_system_prompt');
        $connection->delete('doctrine_migration_versions', ['version' => 'Version20261208230438']);
        $row = ['cwd' => '/example', 'created_at' => '2026-12-08', 'updated_at' => '2026-12-08'];
        $connection->insert('hatfield_session', ['id' => 42, 'name' => 'existing', ...$row]);
        // A deleted higher id must stay retired: the upgrade adds a column and does not rebuild the table.
        $connection->insert('hatfield_session', ['id' => 43, 'name' => 'deleted', ...$row]);
        $connection->delete('hatfield_session', ['id' => 43]);
        (new ApplicationMigrationExecutor($connection, new NullLogger()))();
        $this->assertArrayHasKey('client_system_prompt', $connection->createSchemaManager()->listTableColumns('hatfield_session'));
        $this->assertNull($connection->fetchOne('SELECT client_system_prompt FROM hatfield_session WHERE id = 42'));
        $this->assertSame('existing', $connection->fetchOne('SELECT name FROM hatfield_session WHERE id = 42'));
        $connection->insert('hatfield_session', ['name' => 'next', ...$row]);
        $this->assertSame(44, (int) $connection->lastInsertId());
    }

    public function testEmptySqliteDatabaseGetsAppSchemaAfterStartupExecutor(): void
    {
        $connection = $this->createSqliteConnection($this->isolatedDir.'/empty.sqlite');
        $executor = new ApplicationMigrationExecutor($connection, new NullLogger());

        $executor();

        $this->assertArrayHasKey('draft', $connection->createSchemaManager()->listTableColumns('hatfield_session'));
        $this->assertArrayHasKey('is_temporary', $connection->createSchemaManager()->listTableColumns('hatfield_session'));
        $this->assertArrayHasKey('client_system_prompt', $connection->createSchemaManager()->listTableColumns('hatfield_session'));
        $processColumns = $connection->createSchemaManager()->listTableColumns('background_process');
        $this->assertArrayHasKey('tool_call_id', $processColumns);
        $this->assertArrayHasKey('background_requested', $processColumns);
        $this->assertArrayHasKey('deadline_nanoseconds', $processColumns);
        $this->assertFalse($connection->createSchemaManager()->tablesExist(['tool_question']));
        $this->assertSame(1, (int) $connection->fetchOne(
            'SELECT COUNT(*) FROM doctrine_migration_versions WHERE version = ?',
            ['Version20261019185942'],
        ));

        $this->assertFalse(
            $connection->createSchemaManager()->tablesExist(['messenger_messages']),
            'messenger_messages must not be created on the default app connection (queues use sqlite-queue)',
        );

        // Verify the background_process index migration was applied.
        $recordedNew = $connection->fetchOne(
            'SELECT 1 FROM doctrine_migration_versions WHERE version = ?',
            ['Version20260628140000'],
        );
        $this->assertNotFalse(
            $recordedNew,
            'Version20260628140000 (background_process indexes) must be recorded in doctrine_migration_versions',
        );

        // Verify at least one of the new indexes exists via schema manager.
        $indexNames = array_keys($connection->createSchemaManager()->listTableIndexes('background_process'));
        $this->assertContains(
            'idx_bg_process_pid',
            $indexNames,
            'background_process must have the idx_bg_process_pid index after startup executor',
        );
        $this->assertContains(
            'idx_bg_process_session_id',
            $indexNames,
            'background_process must have the idx_bg_process_session_id index after startup executor',
        );
        $this->assertContains(
            'idx_bg_process_finished_at',
            $indexNames,
            'background_process must have the idx_bg_process_finished_at index after startup executor',
        );

        // SQLite concurrency hardening (#228): WAL journal mode and
        // busy_timeout must be applied/verified by the executor.
        $journalMode = $connection->executeQuery('PRAGMA journal_mode')->fetchOne();
        $this->assertSame(
            'wal',
            strtolower((string) $journalMode),
            'SQLite journal_mode must be WAL after executor startup (#228)',
        );

        // busy_timeout came from driverOptions (PDO::ATTR_TIMEOUT=5), so
        // it should be exactly 5000.  We assert >=5000 as the runtime
        // guard's minimum; the strict config proof is in SqliteConnectionConfigTest.

        $this->assertFalse(
            $connection->createSchemaManager()->tablesExist(['tool_batch_state']),
            'tool_batch_state must be dropped after Version20260710120000',
        );

        $recordedDrop = $connection->fetchOne(
            'SELECT 1 FROM doctrine_migration_versions WHERE version = ?',
            ['Version20260710120000'],
        );
        $this->assertNotFalse(
            $recordedDrop,
            'Version20260710120000 (drop tool_batch_state) must be recorded in doctrine_migration_versions',
        );

        $recordedDeferredTool = $connection->fetchOne(
            'SELECT 1 FROM doctrine_migration_versions WHERE version = ?',
            ['Version20260713130000'],
        );
        $this->assertNotFalse(
            $recordedDeferredTool,
            'Version20260713130000 (deferred_tool_completion) must be recorded in doctrine_migration_versions',
        );

        $recordedDeferredLaunch = $connection->fetchOne(
            'SELECT 1 FROM doctrine_migration_versions WHERE version = ?',
            ['Version20260713140000'],
        );
        $this->assertNotFalse(
            $recordedDeferredLaunch,
            'Version20260713140000 (deferred_single_subagent_launch) must be recorded in doctrine_migration_versions',
        );

        $schemaManager = $connection->createSchemaManager();
        $this->assertTrue(
            $schemaManager->tablesExist(['tool_batch', 'tool_batch_call', 'tool_batch_result', 'tool_deferred_completion']),
            'Startup must install the batch index and reference-backed deferred registration tables.',
        );
        $this->assertFalse($schemaManager->tablesExist(['deferred_tool_completion']));
        $this->assertFalse($schemaManager->tablesExist(['tool_batch_schedule']));
        $pendingIndex = $schemaManager->listTableIndexes('tool_deferred_completion')['idx_deferred_pending'];
        $this->assertSame(['run_id', 'status', 'turn_no', 'step_id'], $pendingIndex->getColumns());
        $this->assertArrayNotHasKey('idx_tool_batch_run', $schemaManager->listTableIndexes('tool_batch'));
        $this->assertArrayNotHasKey('idx_deferred_subagent_child_batch', $schemaManager->listTableIndexes('deferred_subagent_child'));
        $this->assertSame(1, (int) $connection->fetchOne('PRAGMA synchronous'));
        $this->assertNotFalse($connection->fetchOne(
            'SELECT 1 FROM doctrine_migration_versions WHERE version = ?',
            ['Version20261022235428'],
        ));

        $recordedDeferredBatch = $connection->fetchOne(
            'SELECT 1 FROM doctrine_migration_versions WHERE version = ?',
            ['Version20260713160000'],
        );
        $this->assertNotFalse(
            $recordedDeferredBatch,
            'Version20260713160000 (deferred_subagent_batch) must be recorded in doctrine_migration_versions',
        );

        $this->assertTrue(
            $schemaManager->tablesExist(['deferred_subagent_batch', 'deferred_subagent_child']),
            'deferred_subagent_batch and deferred_subagent_child must exist after startup executor (Piece 4A)',
        );

        $this->assertTrue($schemaManager->tablesExist(['run_operational_state']));
        $this->assertFalse($schemaManager->tablesExist(['run_operational_tool_call']));
        $this->assertFalse($schemaManager->tablesExist(['run_operational_human_input']));
        $recordedOperationalProjection = $connection->fetchOne(
            'SELECT 1 FROM doctrine_migration_versions WHERE version = ?',
            ['Version20260828223857'],
        );
        $this->assertNotFalse($recordedOperationalProjection);

        $recordedOperationColumnDrop = $connection->fetchOne(
            'SELECT 1 FROM doctrine_migration_versions WHERE version = ?',
            ['Version20260901015440'],
        );
        $this->assertNotFalse($recordedOperationColumnDrop);
        $recordedRetryColumnDrop = $connection->fetchOne(
            'SELECT 1 FROM doctrine_migration_versions WHERE version = ?',
            ['Version20260901163503'],
        );
        $this->assertNotFalse($recordedRetryColumnDrop);
        $operationalStateColumns = array_keys($schemaManager->listTableColumns('run_operational_state'));
        $this->assertSame(['run_id', 'parent_run_id', 'owner_session_id', 'status', 'last_event_sequence', 'created_at', 'updated_at'], $operationalStateColumns);

        $recordedDeferredSingleDrop = $connection->fetchOne(
            'SELECT 1 FROM doctrine_migration_versions WHERE version = ?',
            ['Version20260714140000'],
        );
        $this->assertNotFalse(
            $recordedDeferredSingleDrop,
            'Version20260714140000 (drop deferred_single_subagent_launch) must be recorded in doctrine_migration_versions',
        );

        $this->assertFalse(
            $schemaManager->tablesExist(['deferred_single_subagent_launch']),
            'deferred_single_subagent_launch must be dropped after Version20260714140000',
        );

        $busyTimeout = (int) $connection->executeQuery('PRAGMA busy_timeout')->fetchOne();
        $columns = $connection->createSchemaManager()->listTableColumns('hatfield_session');
        $this->assertArrayHasKey('provider_cache_key', $columns);
        $this->assertArrayNotHasKey(
            'reasoning_baseline',
            $columns,
            'Fresh startup schema must omit hatfield_session.reasoning_baseline',
        );
        $this->assertNotFalse(
            $connection->fetchOne(
                'SELECT 1 FROM doctrine_migration_versions WHERE version = ?',
                ['Version20261023000232'],
            ),
            'Version20261023000232 must be registered and applied by the default startup executor',
        );

        $recordedProviderKey = $connection->fetchOne(
            'SELECT 1 FROM doctrine_migration_versions WHERE version = ?',
            ['Version20260713120000'],
        );
        $this->assertNotFalse($recordedProviderKey);

        $recordedProviderKeyRepair = $connection->fetchOne(
            'SELECT 1 FROM doctrine_migration_versions WHERE version = ?',
            ['Version20260715120000'],
        );
        $this->assertNotFalse(
            $recordedProviderKeyRepair,
            'Version20260715120000 (provider_cache_key repair) must be recorded in doctrine_migration_versions',
        );

        $this->assertGreaterThanOrEqual(
            5000,
            $busyTimeout,
            'SQLite busy_timeout must be >= 5000ms after executor startup (#228)',
        );

        // Schema outcome for launch identity (not migration version bookkeeping).
        $childColumns = array_keys($schemaManager->listTableColumns('deferred_subagent_child'));
        $this->assertContains('launch_model', $childColumns);
        $this->assertContains('launch_reasoning', $childColumns);
        $this->assertNotContains('definition_model', $childColumns);
    }

    public function testRetryColumnDropPreservesChildProjectionRows(): void
    {
        $connection = $this->createSqliteConnection($this->isolatedDir.'/retry-column-drop.sqlite');
        $connection->executeStatement(
            'CREATE TABLE doctrine_migration_versions (
                version VARCHAR(191) NOT NULL PRIMARY KEY,
                executed_at DATETIME DEFAULT NULL,
                execution_time INTEGER DEFAULT NULL
            )'
        );
        // The later projection shrink stays recorded: it drops the child tables this drop must preserve.
        foreach (['Version20260901163503', 'Version20261222002817'] as $version) {
            $connection->insert('doctrine_migration_versions', [
                'version' => $version,
                'executed_at' => '2026-09-01 00:00:00',
                'execution_time' => 0,
            ]);
        }
        (new ApplicationMigrationExecutor($connection, new NullLogger()))();
        $connection->delete('doctrine_migration_versions', ['version' => 'Version20260901163503']);

        $now = '2026-09-01 00:00:00';
        $connection->insert('run_operational_state', [
            'run_id' => 'run-1',
            'parent_run_id' => null,
            'owner_session_id' => 'session-1',
            'status' => 'running',
            'turn_no' => 3,
            'active_step_id' => 'step-1',
            'last_applied_advance_key' => null,
            'last_applied_compaction_key' => null,
            'retryable_failure' => 0,
            'retry_attempts' => 0,
            'last_event_sequence' => 7,
            'transition_version' => 2,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $connection->insert('run_operational_tool_call', [
            'run_id' => 'run-1',
            'batch_id' => 'batch-1',
            'tool_call_id' => 'tool-1',
            'order_index' => 0,
            'status' => 'running',
            'attempt' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $connection->insert('run_operational_human_input', [
            'run_id' => 'run-1',
            'question_id' => 'question-1',
            'order_index' => 0,
            'continuation_kind' => 'resume',
            'tool_call_id' => 'tool-1',
            'status' => 'pending',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        (new ApplicationMigrationExecutor($connection, new NullLogger()))();

        $this->assertSame('run-1', $connection->fetchOne('SELECT run_id FROM run_operational_state'));
        $this->assertSame('tool-1', $connection->fetchOne('SELECT tool_call_id FROM run_operational_tool_call'));
        $this->assertSame('question-1', $connection->fetchOne('SELECT question_id FROM run_operational_human_input'));

        $columns = array_keys($connection->createSchemaManager()->listTableColumns('run_operational_state'));
        $this->assertNotContains('retryable_failure', $columns);
        $this->assertNotContains('retry_attempts', $columns);
        $this->assertNotContains('operation_turn_no', $columns);
        $this->assertNotContains('operation_step_id', $columns);
        $this->assertNotContains('operation_attempt', $columns);
        $this->assertNotContains('operation_key', $columns);
    }

    public function testLaunchIdentityMigrationFailsClosedWhenDeferredChildrenExist(): void
    {
        $connection = $this->createSqliteConnection($this->isolatedDir.'/launch-identity-fail-closed.sqlite');
        $connection->executeStatement(<<<'SQL'
CREATE TABLE deferred_subagent_child (
    id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL,
    batch_lifecycle_id VARCHAR(36) NOT NULL,
    batch_index INTEGER NOT NULL,
    child_run_id VARCHAR(36) NOT NULL,
    artifact_id VARCHAR(64) NOT NULL,
    agent_name VARCHAR(255) NOT NULL,
    task CLOB NOT NULL,
    definition_model VARCHAR(255) DEFAULT NULL,
    launch_status VARCHAR(32) NOT NULL,
    child_event_cursor INTEGER NOT NULL,
    child_lifecycle_projection CLOB DEFAULT NULL,
    projection_version INTEGER NOT NULL,
    started_at DATETIME DEFAULT NULL,
    terminal_completed_at DATETIME DEFAULT NULL,
    terminal_status VARCHAR(32) DEFAULT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL
)
SQL);
        $now = '2026-08-12 00:00:00';
        $connection->insert('deferred_subagent_child', [
            'batch_lifecycle_id' => 'batch-1',
            'batch_index' => 1,
            'child_run_id' => 'child-1',
            'artifact_id' => 'agent_1',
            'agent_name' => 'scout',
            'task' => 'inspect',
            'definition_model' => 'deepseek/deepseek-v4-flash',
            'launch_status' => 'reserved',
            'child_event_cursor' => 0,
            'projection_version' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->recordAppliedMigrationsThrough($connection, 'Version20260723230000');

        $executor = new ApplicationMigrationExecutor($connection, new NullLogger());

        // Generated SQLite rebuild inserts without backfilling launch_* columns;
        // existing rows fail naturally on NOT NULL launch_model/launch_reasoning.
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/NOT NULL constraint failed: deferred_subagent_child\.launch_model/');

        $executor();
    }

    public function testIsAppliedAcceptsFqcnVersionRowsRecordedByConsoleMigrate(): void
    {
        $connection = $this->createSqliteConnection($this->isolatedDir.'/fqcn.sqlite');
        $executor = new ApplicationMigrationExecutor($connection, new NullLogger());
        $executor();

        $connection->executeStatement(
            "UPDATE doctrine_migration_versions
             SET version = 'DoctrineMigrations\' || version
             WHERE version NOT LIKE 'DoctrineMigrations\%'"
        );

        $executor = new ApplicationMigrationExecutor($connection, new NullLogger());
        $executor();

        $this->assertTrue(
            $connection->createSchemaManager()->tablesExist(['hatfield_session']),
            'Second startup pass must remain idempotent after FQCN version normalization by console migrate',
        );
    }

    public function testStartupExecutorIsIdempotentPerProcess(): void
    {
        $connection = $this->createSqliteConnection($this->isolatedDir.'/idempotent.sqlite');
        $executor = new ApplicationMigrationExecutor($connection, new NullLogger());

        $executor();
        $executor();

        $count = (int) $connection->fetchOne(
            'SELECT COUNT(*) FROM doctrine_migration_versions WHERE version = ?',
            ['Version20260628140000'],
        );
        $this->assertSame(1, $count);

        // The new background_process index migration must also be idempotent.
        $countNew = (int) $connection->fetchOne(
            'SELECT COUNT(*) FROM doctrine_migration_versions WHERE version = ?',
            ['Version20260628140000'],
        );
        $this->assertSame(1, $countNew);
    }

    public function testExistingCacheItemsTableWithRowsRecordsVersionWithoutLosingData(): void
    {
        $connection = $this->createSqliteConnection($this->isolatedDir.'/preexisting-cache.sqlite');
        $connection->executeStatement(
            'CREATE TABLE cache_items (
                item_id TEXT NOT NULL PRIMARY KEY,
                item_data BLOB NOT NULL,
                item_lifetime INTEGER DEFAULT NULL,
                item_time INTEGER NOT NULL
            )'
        );
        $connection->insert('cache_items', [
            'item_id' => 'keep-me',
            'item_data' => 'payload',
            'item_lifetime' => null,
            'item_time' => 1_725_000_000,
        ]);

        $migration = Version20260617141001::class;
        $executor = new ApplicationMigrationExecutor($connection, new NullLogger(), [$migration]);
        $executor();

        $this->assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM cache_items'));
        $this->assertSame('keep-me', $connection->fetchOne('SELECT item_id FROM cache_items'));
        $this->assertSame('payload', $connection->fetchOne('SELECT item_data FROM cache_items'));
        $this->assertNotFalse($connection->fetchOne(
            'SELECT 1 FROM doctrine_migration_versions WHERE version = ?',
            ['Version20260617141001'],
        ));

        (new ApplicationMigrationExecutor($connection, new NullLogger(), [$migration]))();

        $this->assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM cache_items'));
        $this->assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM doctrine_migration_versions'));
    }

    public function testStartupExecutorBindsParametersForProviderCacheKeyBackfill(): void
    {
        $connection = $this->createSqliteConnection($this->isolatedDir.'/provider-key-backfill.sqlite');
        $connection->executeStatement(<<<'SQL'
CREATE TABLE hatfield_session (
    id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL,
    cwd VARCHAR(255) NOT NULL,
    prompt VARCHAR(255) DEFAULT NULL,
    parent_id VARCHAR(255) DEFAULT NULL,
    root_id VARCHAR(255) DEFAULT NULL,
    model VARCHAR(255) DEFAULT NULL,
    model_provider VARCHAR(255) DEFAULT NULL,
    model_name VARCHAR(255) DEFAULT NULL,
    reasoning VARCHAR(255) DEFAULT NULL,
    name VARCHAR(200) DEFAULT '' NOT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL
)
SQL);
        $now = '2026-07-13 00:00:00';
        $connection->insert('hatfield_session', ['cwd' => '/a', 'name' => 'one', 'created_at' => $now, 'updated_at' => $now]);
        $connection->insert('hatfield_session', ['cwd' => '/b', 'name' => 'two', 'created_at' => $now, 'updated_at' => $now]);

        $this->recordAppliedMigrationsThrough($connection, 'Version20260710120000');

        $executor = new ApplicationMigrationExecutor(
            $connection,
            new NullLogger(),
            [Version20260713120000::class],
        );
        $executor();

        $recorded = $connection->fetchOne(
            'SELECT 1 FROM doctrine_migration_versions WHERE version = ?',
            ['Version20260713120000'],
        );
        $this->assertNotFalse($recorded, 'Version20260713120000 must be recorded after startup executor');

        $keys = $connection->fetchFirstColumn('SELECT provider_cache_key FROM hatfield_session ORDER BY id');
        $this->assertCount(2, $keys);
        $this->assertNotSame($keys[0], $keys[1]);
        foreach ($keys as $key) {
            $this->assertIsString($key);
            $this->assertNotSame('', $key);
            $this->assertTrue(Uuid::isValid($key));
            $this->assertInstanceOf(UuidV7::class, Uuid::fromString($key));
        }
    }

    public function testStartupExecutorRepairsNullAndEmptyProviderCacheKeyRows(): void
    {
        $connection = $this->createSqliteConnection($this->isolatedDir.'/provider-key-repair.sqlite');
        $now = '2026-07-15 00:00:00';
        $connection->executeStatement(<<<'SQL'
CREATE TABLE hatfield_session (
    id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL,
    cwd VARCHAR(255) NOT NULL,
    prompt VARCHAR(255) DEFAULT NULL,
    parent_id VARCHAR(255) DEFAULT NULL,
    root_id VARCHAR(255) DEFAULT NULL,
    model VARCHAR(255) DEFAULT NULL,
    model_provider VARCHAR(255) DEFAULT NULL,
    model_name VARCHAR(255) DEFAULT NULL,
    reasoning VARCHAR(255) DEFAULT NULL,
    name VARCHAR(200) DEFAULT '' NOT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    provider_cache_key VARCHAR(36) DEFAULT NULL
)
SQL);
        $connection->executeStatement('CREATE UNIQUE INDEX uniq_hatfield_session_provider_cache_key ON hatfield_session (provider_cache_key)');
        $connection->insert('hatfield_session', ['cwd' => '/a', 'name' => 'null', 'created_at' => $now, 'updated_at' => $now, 'provider_cache_key' => null]);
        $connection->insert('hatfield_session', ['cwd' => '/b', 'name' => 'empty', 'created_at' => $now, 'updated_at' => $now, 'provider_cache_key' => '']);
        $validKey = UuidV7::v7()->toRfc4122();
        $connection->insert('hatfield_session', ['cwd' => '/c', 'name' => 'valid', 'created_at' => $now, 'updated_at' => $now, 'provider_cache_key' => $validKey]);

        $this->recordAppliedMigrationsThrough($connection, 'Version20260714140000');

        $executor = new ApplicationMigrationExecutor(
            $connection,
            new NullLogger(),
            [Version20260715120000::class],
        );
        $executor();

        $recordedRepair = $connection->fetchOne(
            'SELECT 1 FROM doctrine_migration_versions WHERE version = ?',
            ['Version20260715120000'],
        );
        $this->assertNotFalse($recordedRepair);

        $keys = $connection->fetchFirstColumn('SELECT provider_cache_key FROM hatfield_session ORDER BY id');
        $this->assertCount(3, $keys);
        $this->assertSame($validKey, $keys[2]);
        $this->assertNotSame($keys[0], $keys[1]);
        foreach ($keys as $key) {
            $this->assertIsString($key);
            $this->assertNotSame('', $key);
            $this->assertTrue(Uuid::isValid($key));
            $this->assertInstanceOf(UuidV7::class, Uuid::fromString($key));
        }

        $executorAgain = new ApplicationMigrationExecutor(
            $connection,
            new NullLogger(),
            [Version20260715120000::class],
        );
        $executorAgain();
        $keysAfterSecondPass = $connection->fetchFirstColumn('SELECT provider_cache_key FROM hatfield_session ORDER BY id');
        $this->assertSame($keys, $keysAfterSecondPass);
    }

    public function testDefaultStartupExecutorDropsLegacyReasoningBaselineWhilePreservingSessionIdentity(): void
    {
        $connection = $this->createSqliteConnection($this->isolatedDir.'/legacy-reasoning-baseline.sqlite');
        // The recorded baseline includes these tables, even though this fixture
        // otherwise needs only the legacy session schema.
        foreach ([
            new Version20260601152619($connection, new NullLogger()),
            new Version20260607000000($connection, new NullLogger()),
            new Version20261019185942($connection, new NullLogger()),
            new Version20261021034317($connection, new NullLogger()),
            new Version20261022235428($connection, new NullLogger()),
        ] as $migration) {
            $migration->up(new Schema());
            foreach ($migration->getSql() as $query) {
                $sql = $query->getStatement();
                if (str_starts_with($sql, 'CREATE TABLE background_completion_receipt ') || str_starts_with($sql, 'CREATE TABLE tool_deferred_completion ') || str_starts_with($sql, 'CREATE TABLE background_process ') || str_starts_with($sql, 'ALTER TABLE background_process ADD COLUMN ')) {
                    $connection->executeStatement($sql);
                }
            }
        }
        $now = '2026-10-22 00:00:00';
        $providerCacheKey = UuidV7::v7()->toRfc4122();
        $connection->executeStatement(<<<'SQL'
CREATE TABLE hatfield_session (
    id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL,
    cwd VARCHAR(255) NOT NULL,
    prompt VARCHAR(255) DEFAULT NULL,
    parent_id VARCHAR(255) DEFAULT NULL,
    root_id VARCHAR(255) DEFAULT NULL,
    model VARCHAR(255) DEFAULT NULL,
    model_provider VARCHAR(255) DEFAULT NULL,
    model_name VARCHAR(255) DEFAULT NULL,
    reasoning VARCHAR(255) DEFAULT NULL,
    reasoning_baseline CLOB DEFAULT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    name VARCHAR(200) DEFAULT '' NOT NULL,
    provider_cache_key VARCHAR(36) DEFAULT NULL
)
SQL);
        $connection->executeStatement('CREATE UNIQUE INDEX uniq_hatfield_session_provider_cache_key ON hatfield_session (provider_cache_key)');
        $connection->insert('hatfield_session', [
            'id' => 95,
            'cwd' => '/legacy/session-95',
            'prompt' => 'keep-me',
            'parent_id' => null,
            'root_id' => null,
            'model' => 'chatgpt/gpt-5',
            'model_provider' => 'chatgpt',
            'model_name' => 'gpt-5',
            'reasoning' => 'high',
            'reasoning_baseline' => '{"model":"chatgpt/gpt-5","effort":"medium"}',
            'created_at' => $now,
            'updated_at' => $now,
            'name' => 'legacy-session-95',
            'provider_cache_key' => $providerCacheKey,
        ]);
        $connection->insert('hatfield_session', [
            'id' => 96,
            'cwd' => '/legacy/session-96',
            'prompt' => 'delete-me',
            'parent_id' => null,
            'root_id' => null,
            'model' => 'chatgpt/gpt-5',
            'model_provider' => 'chatgpt',
            'model_name' => 'gpt-5',
            'reasoning' => 'medium',
            'reasoning_baseline' => '{"model":"chatgpt/gpt-5","effort":"low"}',
            'created_at' => $now,
            'updated_at' => $now,
            'name' => 'legacy-session-96',
            'provider_cache_key' => UuidV7::v7()->toRfc4122(),
        ]);
        $connection->delete('hatfield_session', ['id' => 96]);
        $this->assertSame(
            96,
            (int) $connection->fetchOne('SELECT seq FROM sqlite_sequence WHERE name = ?', ['hatfield_session']),
            'Pre-upgrade fixture must retain the deleted-id high-water mark',
        );

        $this->recordAppliedMigrationsThrough($connection, 'Version20261022235428');

        // This focused legacy-session fixture omits deferred-work tables;
        // Their migrations are covered against the full schema separately.
        $connection->insert('doctrine_migration_versions', ['version' => 'Version20261102143815', 'executed_at' => $now, 'execution_time' => 0]);
        $connection->insert('doctrine_migration_versions', ['version' => 'Version20261128023418', 'executed_at' => $now, 'execution_time' => 0]);
        $connection->insert('doctrine_migration_versions', ['version' => 'Version20261217200155', 'executed_at' => $now, 'execution_time' => 0]);
        $connection->insert('doctrine_migration_versions', ['version' => 'Version20261222002817', 'executed_at' => $now, 'execution_time' => 0]);
        $connection->insert('doctrine_migration_versions', ['version' => 'Version20261222185225', 'executed_at' => $now, 'execution_time' => 0]);
        (new ApplicationMigrationExecutor($connection, new NullLogger()))();

        $columns = $connection->createSchemaManager()->listTableColumns('hatfield_session');
        $this->assertArrayNotHasKey('reasoning_baseline', $columns);
        $this->assertNotFalse(
            $connection->fetchOne(
                'SELECT 1 FROM doctrine_migration_versions WHERE version = ?',
                ['Version20261023000232'],
            ),
        );

        $row = $connection->fetchAssociative('SELECT id, reasoning, provider_cache_key, model, name FROM hatfield_session');
        $this->assertIsArray($row);
        $this->assertSame(95, (int) $row['id']);
        $this->assertSame('high', $row['reasoning']);
        $this->assertSame($providerCacheKey, $row['provider_cache_key']);
        $this->assertSame('chatgpt/gpt-5', $row['model']);
        $this->assertSame('legacy-session-95', $row['name']);
        $this->assertSame(
            96,
            (int) $connection->fetchOne('SELECT seq FROM sqlite_sequence WHERE name = ?', ['hatfield_session']),
            'Upgrade must preserve the historical AUTOINCREMENT high-water mark after deleted ids',
        );

        $connection->insert('hatfield_session', [
            'cwd' => '/post-upgrade',
            'prompt' => null,
            'parent_id' => null,
            'root_id' => null,
            'model' => 'chatgpt/gpt-5',
            'model_provider' => 'chatgpt',
            'model_name' => 'gpt-5',
            'reasoning' => 'low',
            'created_at' => $now,
            'updated_at' => $now,
            'name' => 'post-upgrade',
            'provider_cache_key' => UuidV7::v7()->toRfc4122(),
        ]);
        $nextId = (int) $connection->fetchOne('SELECT id FROM hatfield_session WHERE name = ?', ['post-upgrade']);
        $this->assertGreaterThan(96, $nextId);

        $surviving = $connection->fetchAssociative(
            'SELECT id, reasoning, provider_cache_key, model, name FROM hatfield_session WHERE id = ?',
            [95],
        );
        $this->assertIsArray($surviving);
        $this->assertSame('high', $surviving['reasoning']);
        $this->assertSame($providerCacheKey, $surviving['provider_cache_key']);
        $this->assertSame('chatgpt/gpt-5', $surviving['model']);
        $this->assertSame('legacy-session-95', $surviving['name']);
    }

    public function testBusyTimeoutBelowMinimumThrowsRuntimeException(): void
    {
        // PDO::ATTR_TIMEOUT=1 maps to busy_timeout=1000ms, which is below
        // the 5000ms minimum the executor requires.  This ensures the
        // runtime check is not dead code.
        $connection = $this->createSqliteConnection($this->isolatedDir.'/busy_low.sqlite', timeout: 1);
        $executor = new ApplicationMigrationExecutor($connection, new NullLogger());

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('busy_timeout');
        $this->expectExceptionMessage('5000');

        $executor();
    }

    /**
     * @param non-empty-string $throughVersion basename of last migration already applied (exclusive of later ones)
     */
    private function recordAppliedMigrationsThrough(Connection $connection, string $throughVersion): void
    {
        $connection->executeStatement(
            'CREATE TABLE IF NOT EXISTS doctrine_migration_versions (
                version VARCHAR(191) NOT NULL PRIMARY KEY,
                executed_at DATETIME DEFAULT NULL,
                execution_time INTEGER DEFAULT NULL
            )'
        );

        $ordered = [
            'Version20260601152619',
            'Version20260606140000',
            'Version20260607000000',
            'Version20260608162000',
            'Version20260617141001',
            'Version20260617141002',
            'Version20260628140000',
            'Version20260710120000',
            'Version20260713120000',
            'Version20260713130000',
            'Version20260713140000',
            'Version20260713160000',
            'Version20260714140000',
            'Version20260715120000',
            'Version20260720120000',
            'Version20260723230000',
            'Version20260813031629',
            'Version20260828223857',
            'Version20260901015440',
            'Version20260901163503',
            'Version20260908010000',
            'Version20261004192458',
            'Version20261008200352',
            'Version20261019185942',
            'Version20261020210924',
            'Version20261021034317',
            'Version20261022235428',
        ];

        foreach ($ordered as $version) {
            $connection->insert('doctrine_migration_versions', [
                'version' => $version,
                'executed_at' => '2026-07-15 00:00:00',
                'execution_time' => 0,
            ]);

            if ($version === $throughVersion) {
                break;
            }
        }
    }

    /**
     * Create a SQLite connection for testing.
     *
     * Uses the test-container Doctrine connection factory with an explicit
     * per-fixture SQLite path. driverOptions set PDO::ATTR_TIMEOUT so the
     * busy_timeout assertion is meaningful and not the PDO 60000ms default.
     *
     * @param int $timeout PDO::ATTR_TIMEOUT value in seconds (default 5).
     *                     Busy timeout in ms = $timeout * 1000.
     */
    private function createSqliteConnection(string $dbPath, int $timeout = 5): Connection
    {
        $factory = static::getContainer()->get('doctrine.dbal.connection_factory');

        return $factory->createConnection([
            'driver' => 'pdo_sqlite',
            'path' => $dbPath,
            'driverOptions' => [\PDO::ATTR_TIMEOUT => $timeout],
        ]);
    }
}
