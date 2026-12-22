<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Migrations;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20261222002817;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use Psr\Log\NullLogger;

/**
 * The upgrade removes columns by rebuilding tables. Rows must survive with every remaining value, and the rebuild
 * must not lose the session id sequence with the old table: a session id is a durable directory name.
 */
final class Version20261222002817Test extends IsolatedKernelTestCase
{
    public function testUpgradeKeepsEveryRowAndARetiredSessionIdStaysRetired(): void
    {
        $db = self::getContainer()->get(Connection::class);
        $this->executeMigration($db, 'down');
        $times = ['created_at' => '2026-12-20 10:00:00', 'updated_at' => '2026-12-21 11:00:00'];
        $session = ['cwd' => '/example', 'prompt' => 'Prompt', 'model' => 'p/m', 'model_provider' => 'p', 'model_name' => 'm', 'reasoning' => 'high',
            'name' => 'kept', 'provider_cache_key' => 'key', 'draft' => 0, 'is_temporary' => 1, 'client_system_prompt' => 'Client.', 'client_system_prompt_override' => 1];
        // No released build writes a parent; the constructed values prove that such a row upgrades too.
        $db->insert('hatfield_session', ['id' => 525252, 'parent_id' => '12', 'root_id' => '7', ...$session, ...$times]);
        $db->insert('hatfield_session', ['id' => 525253, 'name' => 'retired', 'cwd' => '/example', ...$times]);
        $db->delete('hatfield_session', ['id' => 525253]);

        $run = ['run_id' => 'child', 'parent_run_id' => '525252', 'owner_session_id' => '525252', 'status' => 'cancelling', 'last_event_sequence' => 9];
        $db->insert('run_operational_state', ['turn_no' => 3, 'active_step_id' => 'step', 'last_applied_advance_key' => 'advance', 'last_applied_compaction_key' => 'compact', 'transition_version' => 17, ...$run, ...$times]);
        $db->insert('run_operational_tool_call', ['run_id' => 'child', 'batch_id' => 'batch', 'tool_call_id' => 'tool', 'order_index' => 0, 'status' => 'running', 'attempt' => 1, ...$times]);
        $db->insert('run_operational_human_input', ['run_id' => 'child', 'question_id' => 'question', 'order_index' => 0, 'continuation_kind' => 'tool_call', 'status' => 'waiting', ...$times]);

        $deferred = ['deferred_id' => 'deferred', 'run_id' => '525252', 'turn_no' => 1, 'step_id' => 'step', 'attempt' => 1, 'idempotency_key' => 'key', 'tool_call_id' => 'tool', 'tool_name' => 'subagent',
            'body_reference_json' => '{}', 'order_index' => 2, 'mode' => 'parallel', 'timeout_seconds' => 30, 'tools_ref' => 'ref', 'status' => 'pending', 'ready_at' => '2026-12-21 12:00:00'];
        $db->insert('tool_deferred_completion', ['id' => 41, 'tool_idempotency_key' => null, ...$deferred, ...$times]);

        $this->executeMigration($db, 'up');

        $this->assertEquals(['id' => 525252, ...$session, ...$times], $db->fetchAssociative('SELECT * FROM hatfield_session WHERE id = 525252'));
        $this->assertEquals([[...$run, ...$times]], $db->fetchAllAssociative('SELECT * FROM run_operational_state'));
        $this->assertEquals([['id' => 41, ...$deferred, ...$times]], $db->fetchAllAssociative('SELECT * FROM tool_deferred_completion'));
        $this->assertFalse($db->createSchemaManager()->tablesExist(['run_operational_tool_call']));
        $this->assertFalse($db->createSchemaManager()->tablesExist(['run_operational_human_input']));

        $db->insert('hatfield_session', ['cwd' => '/example', 'name' => 'next', ...$times]);

        // 525253 was used and deleted before the upgrade: the next session does not take its id.
        $this->assertSame(525254, (int) $db->lastInsertId());
    }

    private function executeMigration(Connection $db, string $direction): void
    {
        $migration = new Version20261222002817($db, new NullLogger());
        $migration->$direction(new Schema());
        foreach ($migration->getSql() as $query) {
            $db->executeStatement($query->getStatement());
        }
    }
}
