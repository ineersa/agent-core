<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Runtime\Controller\E2E\Support;

use Doctrine\ORM\EntityManagerInterface;
use Ineersa\CodingAgent\Kernel;
use Ineersa\CodingAgent\Migrations\StartupDatabaseMigrator;
use Ineersa\CodingAgent\Tests\Support\BackgroundProcessFixture;
use Ineersa\CodingAgent\Tool\BackgroundProcess\ProcessLifecycle;
use Ineersa\CodingAgent\Tool\BackgroundProcess\ProcessStore;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Seeds and inspects accepted process state in the isolated SQLite database
 * used by a real controller-replay subprocess.
 *
 * The short-lived test kernel uses the identical CWD and database environment
 * as the controller, then exercises the existing migration and ProcessStore
 * services rather than writing SQLite directly.
 */
final class ControllerReplayBackgroundProcessSeeder
{
    /**
     * @return array{id: int, log: string, status: string, pid: string}
     */
    public static function seedAcceptedFinished(
        string $isolatedProjectDir,
        string $appDbEnvPath,
        string $sessionId,
        string $prefix,
    ): array {
        return ControllerReplayFixtureKernel::withContainer($isolatedProjectDir, $appDbEnvPath, static function (ContainerInterface $container) use ($sessionId, $prefix): array {
            /** @var StartupDatabaseMigrator $migrator */
            $migrator = $container->get(StartupDatabaseMigrator::class);
            $migrator();

            /** @var ProcessLifecycle $lifecycle */
            $lifecycle = $container->get(ProcessLifecycle::class);
            $basePath = $lifecycle->ensureStorageDir().'/'.$prefix;
            $logPath = $basePath.'.log';
            $statusPath = $basePath.'.status';
            $pidPath = $basePath.'.pid';
            file_put_contents($logPath, 'seeded output');
            file_put_contents($statusPath, '0');
            file_put_contents($pidPath, '999999');

            /** @var ProcessStore $store */
            $store = $container->get(ProcessStore::class);
            $id = $store->insertRecord([
                'pid' => 999999,
                'pgid' => null,
                'session_id' => $sessionId,
                'command' => 'seeded fixture',
                'log_path' => $logPath,
                'status_path' => $statusPath,
                'started_at' => new \DateTimeImmutable(),
            ]);
            $entity = BackgroundProcessFixture::record($container, $id);
            if (null === $entity) {
                throw new \RuntimeException(\sprintf('Seeded background process %d missing after insert.', $id));
            }
            // Acceptance must precede finish: workers no longer accept finished rows.
            if (!$store->acceptLocal($id, $sessionId)) {
                throw new \RuntimeException(\sprintf('Unable to accept seeded background process %d.', $id));
            }
            BackgroundProcessFixture::finish($entity, 0, new \DateTimeImmutable());
            $container->get(EntityManagerInterface::class)->flush();

            return [
                'id' => $id,
                'log' => $logPath,
                'status' => $statusPath,
                'pid' => $pidPath,
            ];
        });
    }

    public static function recordExists(
        string $isolatedProjectDir,
        string $appDbEnvPath,
        int $id,
    ): bool {
        return ControllerReplayFixtureKernel::withContainer($isolatedProjectDir, $appDbEnvPath, static function (ContainerInterface $container) use ($id): bool {
            /** @var StartupDatabaseMigrator $migrator */
            $migrator = $container->get(StartupDatabaseMigrator::class);
            $migrator();

            /** @var ProcessStore $store */
            $store = $container->get(ProcessStore::class);

            return null !== $store->snapshot($id);
        });
    }
}
