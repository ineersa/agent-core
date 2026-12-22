<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Support;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use DoctrineMigrations\Version20261217200155;
use DoctrineMigrations\Version20261222002817;
use Psr\Log\NullLogger;

/** Restore the columns used by historical migrations on an empty test database. */
final class PreCodeModeCleanupSchema
{
    public static function restore(Connection $db): void
    {
        // Newest first: the cleanup's downgrade reads the columns that the later migration removes.
        self::revert($db, Version20261222002817::class);
        self::revert($db, Version20261217200155::class);
    }

    /** @param class-string<AbstractMigration> $class */
    public static function revert(Connection $db, string $class): void
    {
        $migration = new $class($db, new NullLogger());
        $migration->down(new Schema());
        foreach ($migration->getSql() as $query) {
            $db->executeStatement($query->getStatement());
        }
        $db->delete('doctrine_migration_versions', ['version' => substr((string) strrchr($class, '\\'), 1)]);
    }
}
