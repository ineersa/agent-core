<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Migrations;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20261214014641;
use DoctrineMigrations\Version20261222002817;
use Ineersa\CodingAgent\Tests\Support\PreCodeModeCleanupSchema;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use Psr\Log\NullLogger;

/**
 * The override column is added with a default, so every existing session stays one whose client text is appended.
 * Its downgrade is the generated table rebuild, and a rebuild drops the id sequence with the old table: a session id
 * that was used and deleted must not be given to a new session after a downgrade and the upgrade again.
 */
final class Version20261214014641Test extends IsolatedKernelTestCase
{
    public function testExistingSessionsAreNotIsolatedAndADowngradeKeepsTheRowsAndARetiredSessionIdStaysRetired(): void
    {
        $db = self::getContainer()->get(Connection::class);
        PreCodeModeCleanupSchema::revert($db, Version20261222002817::class);
        $row = ['cwd' => '/example', 'created_at' => '2026-12-14', 'updated_at' => '2026-12-14'];
        $this->executeMigration($db, 'down');
        $db->insert('hatfield_session', ['id' => 525252, 'name' => 'kept', 'client_system_prompt' => 'Keep me.', ...$row]);
        $db->insert('hatfield_session', ['id' => 525253, 'name' => 'retired', ...$row]);
        $db->delete('hatfield_session', ['id' => 525253]);

        $this->executeMigration($db, 'up');
        $this->assertSame(0, (int) $db->fetchOne('SELECT client_system_prompt_override FROM hatfield_session WHERE id = 525252'));

        $this->executeMigration($db, 'down');
        $this->assertArrayNotHasKey('client_system_prompt_override', $db->createSchemaManager()->listTableColumns('hatfield_session'));
        $this->assertSame('Keep me.', $db->fetchOne('SELECT client_system_prompt FROM hatfield_session WHERE id = 525252'));

        $this->executeMigration($db, 'up');
        $db->insert('hatfield_session', ['name' => 'next', ...$row]);

        // 525253 was used and deleted before the downgrade: the next session does not take its id.
        $this->assertSame(525254, (int) $db->lastInsertId());
    }

    private function executeMigration(Connection $db, string $direction): void
    {
        $migration = new Version20261214014641($db, new NullLogger());
        $migration->$direction(new Schema());
        foreach ($migration->getSql() as $query) {
            $db->executeStatement($query->getStatement());
        }
    }
}
