<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Migrations;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use DoctrineMigrations\Version20260601152619;
use DoctrineMigrations\Version20260606140000;
use DoctrineMigrations\Version20260607000000;
use DoctrineMigrations\Version20260608162000;
use DoctrineMigrations\Version20260617141001;
use DoctrineMigrations\Version20260617141002;
use DoctrineMigrations\Version20260628140000;
use DoctrineMigrations\Version20260710120000;
use DoctrineMigrations\Version20260713120000;
use DoctrineMigrations\Version20260713130000;
use DoctrineMigrations\Version20260713140000;
use DoctrineMigrations\Version20260713160000;
use DoctrineMigrations\Version20260714140000;
use DoctrineMigrations\Version20260715120000;
use DoctrineMigrations\Version20260720120000;
use DoctrineMigrations\Version20260723230000;
use DoctrineMigrations\Version20260813031629;
use DoctrineMigrations\Version20260828223857;
use DoctrineMigrations\Version20260901015440;
use DoctrineMigrations\Version20260901163503;
use DoctrineMigrations\Version20260908010000;
use DoctrineMigrations\Version20261004192458;
use DoctrineMigrations\Version20261008200352;
use DoctrineMigrations\Version20261019185942;
use DoctrineMigrations\Version20261020210924;
use DoctrineMigrations\Version20261021034317;
use DoctrineMigrations\Version20261022235428;
use DoctrineMigrations\Version20261023000232;
use DoctrineMigrations\Version20261024223528;
use DoctrineMigrations\Version20261027144431;
use DoctrineMigrations\Version20261029130139;
use DoctrineMigrations\Version20261030155748;
use DoctrineMigrations\Version20261102143815;
use DoctrineMigrations\Version20261116201719;
use DoctrineMigrations\Version20261121044306;
use DoctrineMigrations\Version20261128023418;
use DoctrineMigrations\Version20261128230431;
use DoctrineMigrations\Version20261130001201;
use DoctrineMigrations\Version20261205032113;
use DoctrineMigrations\Version20261208041945;
use DoctrineMigrations\Version20261208230438;
use DoctrineMigrations\Version20261214014641;
use DoctrineMigrations\Version20261217200155;
use DoctrineMigrations\Version20261220204427;
use DoctrineMigrations\Version20261222002817;
use DoctrineMigrations\Version20261222162508;
use Psr\Log\LoggerInterface;

/**
 * Executes known Doctrine migration classes at runtime without filesystem
 * discovery or the Doctrine Migrations console command.
 *
 * WHY THIS EXISTS
 * ───────────────
 * The PHAR-packaged application cannot use Doctrine MigrationsBundle's
 * built-in migrate command because:
 *   1. The command scans migrations/ via GlobResource/Finder which uses
 *      realpath() and filesystem iteration — neither works cleanly inside
 *      phar:// stream wrappers.
 *   2. Extracting migration files to /tmp at PHAR boot (the previous
 *      approach) adds fragility and a filesystem dependency for what
 *      should be a pure-runtime operation.
 *
 * This executor solves both problems by maintaining an explicit ordered
 * list of known migration classes. It:
 *   - Creates the doctrine_migration_versions tracking table if absent.
 *   - For each known migration class not yet recorded as applied:
 *     - Instantiates the migration, calls up(), and reads its planned
 *       SQL via the public AbstractMigration::getSql() method.
 *     - Executes the SQL statements in a transaction.
 *     - Records the version in doctrine_migration_versions so dev
 *       doctrine:migrations:status commands remain consistent.
 *
 * DESIGN
 * ──────
 * - Only migrations listed in $knownMigrations are ever auto-applied.
 *   New migration classes MUST be added to this list in order.
 * - The doctrine_migration_versions table is the shared version store
 *   between this runtime executor and dev doctrine:migrations commands.
 * - Only UP direction is supported at runtime. Down/rollback is a
 *   development-only concern via the CLI.
 * - Idempotent per process (the $ran guard prevents double execution
 *   if called multiple times in the same request).
 *
 * @see StartupDatabaseMigrator
 *      The DI-injectable facade that calls this executor on agent startup.
 */
final class ApplicationMigrationExecutor
{
    /**
     * Ordered list of fully-qualified migration class names that the
     * runtime should auto-apply on startup.
     *
     * Adding a new migration:
     *   1. Generate via doctrine:migrations:diff in the source checkout.
     *   2. Make sure the class exists under migrations/ and has the
     *      DoctrineMigrations namespace.
     *   3. Add its FQCN to the END of this list (order matters: later
     *      migrations may depend on earlier DDL in this list).
     *   4. The runtime executor will apply it on next agent boot.
     *
     * The controller runs StartupDatabaseMigrator before launching Messenger
     * consumers, so handlers may assume registered migration tables exist.
     *
     * @var list<class-string<AbstractMigration>>
     */
    private const KNOWN_MIGRATIONS = [
        Version20260601152619::class,
        Version20260606140000::class,
        Version20260607000000::class,
        Version20260608162000::class,
        Version20260617141001::class,
        Version20260617141002::class,
        Version20260628140000::class,
        Version20260710120000::class,
        Version20260713120000::class,
        Version20260713130000::class,
        Version20260713140000::class,
        Version20260713160000::class,
        Version20260714140000::class,
        Version20260715120000::class,
        Version20260720120000::class,
        Version20260723230000::class,
        Version20260813031629::class,
        Version20260828223857::class,
        Version20260901015440::class,
        Version20260901163503::class,
        Version20260908010000::class,
        Version20261004192458::class,
        Version20261008200352::class,
        Version20261019185942::class,
        Version20261020210924::class,
        Version20261021034317::class,
        Version20261022235428::class,
        Version20261023000232::class,
        Version20261024223528::class,
        Version20261027144431::class,
        Version20261029130139::class,
        Version20261030155748::class,
        Version20261102143815::class,
        Version20261116201719::class,
        Version20261121044306::class,
        Version20261128023418::class,
        Version20261128230431::class,
        Version20261130001201::class,
        Version20261205032113::class,
        Version20261208041945::class,
        Version20261208230438::class,
        Version20261214014641::class,
        Version20261217200155::class,
        Version20261220204427::class,
        Version20261222002817::class,
        Version20261222162508::class,
    ];

    private bool $ran = false;

    /**
     * @param list<class-string<AbstractMigration>> $knownMigrations
     */
    public function __construct(
        private readonly Connection $connection,
        private readonly LoggerInterface $logger,
        private readonly array $knownMigrations = self::KNOWN_MIGRATIONS,
    ) {
    }

    /**
     * Apply all known migrations that have not yet been recorded as applied.
     *
     * Safe to call multiple times — only executes on the first call.
     * Throws on failure — intended to fail agent startup loudly so the
     * operator knows the DB is broken rather than silently degrading.
     */
    public function __invoke(): void
    {
        if ($this->ran) {
            return;
        }

        $this->ran = true;

        (new SqliteConnectionHardener($this->connection))->apply();

        $this->ensureVersionsTable();

        foreach ($this->knownMigrations as $class) {
            $versionId = $this->resolveVersionId($class);

            if ($this->isApplied($class, $versionId)) {
                continue;
            }

            $this->executeMigration($class, $versionId);
        }
    }

    /**
     * Whether any known migration is not recorded as applied.
     *
     * Reads only: a missing versions table means pending and is not created.
     */
    public function hasPendingMigrations(): bool
    {
        if (!$this->connection->createSchemaManager()->tablesExist(['doctrine_migration_versions'])) {
            return true;
        }

        foreach ($this->knownMigrations as $class) {
            if (!$this->isApplied($class, $this->resolveVersionId($class))) {
                return true;
            }
        }

        return false;
    }

    // ─── Schema ───────────────────────────────────────────────────────────

    /**
     * Create the doctrine_migration_versions metadata table if it does not
     * already exist. The table format matches DoctrineMigrationsBundle's
     * default storage schema exactly so dev CLI commands are compatible.
     */
    private function ensureVersionsTable(): void
    {
        $schemaManager = $this->connection->createSchemaManager();

        if ($schemaManager->tablesExist(['doctrine_migration_versions'])) {
            return;
        }

        $this->connection->executeStatement(
            'CREATE TABLE IF NOT EXISTS doctrine_migration_versions (
                version VARCHAR(191) NOT NULL PRIMARY KEY,
                executed_at DATETIME DEFAULT NULL,
                execution_time INTEGER DEFAULT NULL
            )'
        );

        $this->logger->info('migration_runner.versions_table_created', [
            'component' => 'migration_runner',
            'event_type' => 'migration_runner.versions_table_created',
        ]);
    }

    // ─── Version tracking ─────────────────────────────────────────────────

    /**
     * Check whether a migration version has already been applied, by
     * querying the doctrine_migration_versions metadata table.
     */
    private function isApplied(string $class, string $versionId): bool
    {
        $row = $this->connection->fetchOne(
            'SELECT 1 FROM doctrine_migration_versions WHERE version IN (?, ?, ?)',
            [$class, $versionId, 'DoctrineMigrations\\'.$versionId],
        );

        return false !== $row;
    }

    /**
     * Derive the Doctrine Migrations version identifier from a migration
     * class FQCN (e.g. DoctrineMigrations\Version20260601152619).
     *
     * This matches the convention Doctrine uses internally when generating
     * migration classes, so the same identifier is used by dev CLI commands.
     */
    private function resolveVersionId(string $class): string
    {
        // Extract the class basename (e.g. "Version20260601152619").
        $parts = explode('\\', $class);

        return end($parts);
    }

    // ─── Migration execution ──────────────────────────────────────────────

    /**
     * Execute a single migration class and record it as applied.
     *
     * Extracts the planned SQL from AbstractMigration::$plannedSql
     * (set by addSql() calls in the migration's up() method) and
     * executes it in a single transaction.
     */
    private function executeMigration(string $class, string $versionId): void
    {
        $logger = $this->logger;

        $logger->info('migration_runner.executing', [
            'component' => 'migration_runner',
            'event_type' => 'migration_runner.executing',
            'version' => $versionId,
        ]);

        /** @var AbstractMigration $migration */
        $migration = new $class($this->connection, $logger);

        // Collect SQL via the public AbstractMigration::getSql() after
        // calling up(). The migration populates its planned SQL list via
        // addSql() calls inside up(); getSql() is the public accessor.
        $migrationSchema = $this->createEmptySchema();
        $migration->up($migrationSchema);

        $plannedSql = $migration->getSql();

        if ([] === $plannedSql) {
            // No SQL produced. Check whether the migration attempted Schema
            // object manipulation (tables/sequences/namespaces) without addSql().
            // Such migrations are not supported by this PHAR-safe executor;
            // migrations must use addSql() to produce explicit SQL.
            if ($this->hasSchemaChanges($migrationSchema)) {
                throw new \RuntimeException(\sprintf('Migration %s used Schema object manipulation without addSql(). Schema-based migrations are not supported by the PHAR-safe startup executor. Use addSql() to produce explicit SQL statements.', $versionId));
            }

            // Truly no-op migration (no SQL, no schema mutation).
            // Record it as applied so it is not re-attempted on every boot.
            $this->connection->insert('doctrine_migration_versions', [
                'version' => $versionId,
                'executed_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
                'execution_time' => 0,
            ]);

            $logger->info('migration_runner.no_op', [
                'component' => 'migration_runner',
                'event_type' => 'migration_runner.no_op',
                'version' => $versionId,
            ]);

            return;
        }

        $startTime = microtime(true);
        $transactionActive = false;

        try {
            $this->connection->beginTransaction();
            $transactionActive = true;

            foreach ($plannedSql as $query) {
                $this->connection->executeStatement(
                    $query->getStatement(),
                    $query->getParameters(),
                    $query->getTypes(),
                );
            }

            $executionTime = (int) ((microtime(true) - $startTime) * 1000);

            $this->connection->insert('doctrine_migration_versions', [
                'version' => $versionId,
                'executed_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
                'execution_time' => $executionTime,
            ]);

            $this->connection->commit();
        } catch (\Throwable $e) {
            if ($transactionActive) {
                $this->connection->rollBack();
            }

            $logger->error('migration_runner.execution_failed', [
                'component' => 'migration_runner',
                'event_type' => 'migration_runner.execution_failed',
                'version' => $versionId,
                'error' => $e->getMessage(),
            ]);

            throw new \RuntimeException(\sprintf('Migration %s failed: %s', $versionId, $e->getMessage()), 0, $e);
        }

        $logger->info('migration_runner.migration_completed', [
            'component' => 'migration_runner',
            'event_type' => 'migration_runner.migration_completed',
            'version' => $versionId,
            'execution_time' => $executionTime,
        ]);
    }

    /**
     * Create an empty Schema object for the migration's up() method.
     *
     * We pass an empty Schema because this executor only supports
     * migrations that use addSql() to produce explicit SQL statements.
     * Schema-based migrations (createTable/ addSequence/ etc.) will be
     * detected and rejected with a clear error message.
     */
    private function createEmptySchema(): Schema
    {
        return new Schema();
    }

    /**
     * Detect whether a Schema was mutated during a migration's up() call.
     *
     * Checks for tables, sequences, and namespaces added to the Schema.
     * This detects migrations that use the Schema API without addSql(),
     * which we do not support.
     */
    private function hasSchemaChanges(Schema $schema): bool
    {
        return [] !== $schema->getTables()
            || [] !== $schema->getSequences()
            || [] !== $schema->getNamespaces();
    }
}
