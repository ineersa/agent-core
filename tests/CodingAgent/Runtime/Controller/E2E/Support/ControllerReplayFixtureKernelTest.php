<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Runtime\Controller\E2E\Support;

use DAMA\DoctrineTestBundle\Doctrine\DBAL\StaticDriver;
use Doctrine\ORM\EntityManagerInterface;
use Ineersa\CodingAgent\Migrations\StartupDatabaseMigrator;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;

final class ControllerReplayFixtureKernelTest extends TestCase
{
    public function testSeedCommitsToControllerDatabaseAndRestoresEnvironmentOnFailure(): void
    {
        $directory = TestDirectoryIsolation::createProjectTempDir('controller-fixture-kernel');
        TestDirectoryIsolation::createHatfieldTree($directory);
        $database = $directory.'/controller.sqlite';
        $cwd = getcwd();
        $environment = getenv();
        $env = $_ENV;
        $server = $_SERVER;
        $keepStatic = StaticDriver::isKeepStaticConnections();
        $failure = new \RuntimeException('fixture callback failure');
        try {
            $id = ControllerReplayFixtureKernel::withContainer($directory, $database, function (ContainerInterface $container) use ($directory, $database): string {
                $this->assertSame($directory, getcwd());
                $this->assertSame($directory, getenv('HOME'));
                $this->assertSame($database, $container->get(EntityManagerInterface::class)->getConnection()->getParams()['path']);
                ($container->get(StartupDatabaseMigrator::class))();

                return $container->get(HatfieldSessionStore::class)->createSession('committed seed');
            });
            try {
                ControllerReplayFixtureKernel::withContainer($directory, 'controller.sqlite', function (ContainerInterface $container) use ($id, $failure): void {
                    $this->assertNotNull($container->get(HatfieldSessionStore::class)->findSession($id));
                    throw $failure;
                });
                $this->fail('Expected the callback exception to propagate.');
            } catch (\RuntimeException $actual) {
                $this->assertSame($failure, $actual);
            }
            $this->assertSame($cwd, getcwd());
            $this->assertSame($environment, getenv());
            $this->assertSame($env, $_ENV);
            $this->assertSame($server, $_SERVER);
            $this->assertSame($keepStatic, StaticDriver::isKeepStaticConnections());
        } finally {
            TestDirectoryIsolation::removeDirectory($directory);
        }
    }

    public function testRejectsDatabaseSymlinkBeforeBoot(): void
    {
        $directory = TestDirectoryIsolation::createProjectTempDir('controller-fixture-symlink');
        TestDirectoryIsolation::createHatfieldTree($directory);
        $database = $directory.'/controller.sqlite';
        symlink($directory.'/untouched.sqlite', $database);
        try {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('Controller database must be inside the isolated fixture.');
            ControllerReplayFixtureKernel::withContainer($directory, $database, static function (): never {
                throw new \LogicException('Must not boot a redirected fixture.');
            });
        } finally {
            $this->assertFileDoesNotExist($directory.'/untouched.sqlite');
            TestDirectoryIsolation::removeDirectory($directory);
        }
    }
}
