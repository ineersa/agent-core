<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Migrations;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20261208230438;
use DoctrineMigrations\Version20261222002817;
use Ineersa\CodingAgent\Tests\Support\PreCodeModeCleanupSchema;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use Psr\Log\NullLogger;

/**
 * The downgrade of the client system prompt column is the generated table rebuild, and a rebuild drops the id
 * sequence with the old table. Session ids are durable directory names, so one that was used and deleted must not
 * be given to a new session after a downgrade and the upgrade again.
 */
final class Version20261208230438Test extends IsolatedKernelTestCase
{
    public function testADowngradeKeepsTheRowsAndARetiredSessionIdStaysRetired(): void
    {
        $db = self::getContainer()->get(Connection::class);
        PreCodeModeCleanupSchema::revert($db, Version20261222002817::class);
        $row = ['cwd' => '/example', 'created_at' => '2026-12-08', 'updated_at' => '2026-12-08'];
        $db->insert('hatfield_session', ['id' => 424242, 'name' => 'kept', 'client_system_prompt' => 'Keep me.', ...$row]);
        $db->insert('hatfield_session', ['id' => 424243, 'name' => 'retired', ...$row]);
        $db->delete('hatfield_session', ['id' => 424243]);

        $this->executeMigration($db, 'down');

        $this->assertArrayNotHasKey('client_system_prompt', $db->createSchemaManager()->listTableColumns('hatfield_session'));
        $this->assertSame('kept', $db->fetchOne('SELECT name FROM hatfield_session WHERE id = 424242'));

        $this->executeMigration($db, 'up');
        $db->insert('hatfield_session', ['name' => 'next', ...$row]);

        // 424243 was used and deleted before the downgrade: the next session does not take its id.
        $this->assertSame(424244, (int) $db->lastInsertId());
        $this->assertNull($db->fetchOne('SELECT client_system_prompt FROM hatfield_session WHERE id = 424242'));
    }

    private function executeMigration(Connection $db, string $direction): void
    {
        $migration = new Version20261208230438($db, new NullLogger());
        $migration->$direction(new Schema());
        foreach ($migration->getSql() as $query) {
            $db->executeStatement($query->getStatement());
        }
    }
}
