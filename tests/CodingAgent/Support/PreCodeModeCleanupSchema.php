<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Support;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20261217200155;
use Psr\Log\NullLogger;

/** Restore the columns used by historical migrations on an empty test database. */
final class PreCodeModeCleanupSchema
{
    public static function restore(Connection $db): void
    {
        $migration = new Version20261217200155($db, new NullLogger());
        $migration->down(new Schema());
        foreach ($migration->getSql() as $query) {
            $db->executeStatement($query->getStatement());
        }
        $db->delete('doctrine_migration_versions', ['version' => 'Version20261217200155']);
    }
}
