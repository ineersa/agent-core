<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Migrations;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20261211175928;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use Psr\Log\NullLogger;

/**
 * Dropping the code-mode columns is the generated table rebuild, and a rebuild drops the id sequence with the old
 * table. Completion receipts name background process records by id, so one that was used and deleted must not be
 * given to a new record, whichever way the migration runs.
 */
final class Version20261211175928Test extends IsolatedKernelTestCase
{
    public function testTheColumnsGoAndTheRowsAndARetiredIdSurviveBothDirections(): void
    {
        $db = self::getContainer()->get(Connection::class);
        $this->executeMigration($db, 'down');
        $row = ['session_id' => 'run', 'command' => 'true', 'log_path' => '/l', 'status_path' => '/s', 'stopped_by_user' => 0, 'status' => 'finished', 'created_at' => '2026-12-11', 'updated_at' => '2026-12-11'];
        $db->insert('background_process', ['id' => 424242, 'pid' => 7, ...$row]);
        $db->insert('background_process', ['id' => 424243, 'code_mode_id' => 'invocation', 'code_mode_launch' => '{}', ...$row]);
        $db->insert('background_process', ['id' => 424244, 'pid' => 8, ...$row]);
        $db->delete('background_process', ['id' => 424244]);

        $this->executeMigration($db, 'up');

        $columns = $db->createSchemaManager()->listTableColumns('background_process');
        $this->assertArrayNotHasKey('code_mode_id', $columns);
        $this->assertArrayNotHasKey('code_mode_launch', $columns);
        // A row code mode left keeps no pid: bash queries skip it by that.
        $this->assertSame([[424242, 7], [424243, null]], array_map(static fn (array $r): array => [(int) $r['id'], null === $r['pid'] ? null : (int) $r['pid']], $db->fetchAllAssociative('SELECT id, pid FROM background_process ORDER BY id')));
        $db->insert('background_process', ['pid' => 9, ...$row]);
        // 424244 was used and deleted before the rebuild: the next record does not take its id.
        $this->assertSame(424245, (int) $db->lastInsertId());
        $db->delete('background_process', ['id' => 424245]);

        $this->executeMigration($db, 'down');
        $db->insert('background_process', ['pid' => 10, ...$row]);
        $this->assertSame(424246, (int) $db->lastInsertId());
    }

    private function executeMigration(Connection $db, string $direction): void
    {
        $migration = new Version20261211175928($db, new NullLogger());
        $migration->$direction(new Schema());
        foreach ($migration->getSql() as $query) {
            $db->executeStatement($query->getStatement());
        }
    }
}
