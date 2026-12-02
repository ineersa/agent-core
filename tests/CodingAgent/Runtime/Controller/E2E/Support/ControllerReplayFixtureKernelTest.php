<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Runtime\Controller\E2E\Support;

use DAMA\DoctrineTestBundle\Doctrine\DBAL\StaticDriver;
use Doctrine\ORM\EntityManagerInterface;
use Ineersa\CodingAgent\Migrations\StartupDatabaseMigrator;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Tests\Support\ProjectDir;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\ErrorHandler\ErrorHandler;
use Symfony\Component\Filesystem\Path;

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
        $cache = Path::makeAbsolute((string) getenv('HATFIELD_CACHE_DIR'), ProjectDir::get());
        try {
            $id = ControllerReplayFixtureKernel::withContainer($directory, $database, function (ContainerInterface $container) use ($directory, $database, $cache): string {
                $this->assertSame($directory, getcwd());
                $this->assertSame($directory, getenv('HOME'));
                $this->assertSame($cache.'/test', $container->getParameter('kernel.cache_dir'));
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
            // Never let PHPUnit export environment values into a failure report.
            $this->assertEnvironmentRestored($environment, getenv());
            $this->assertEnvironmentRestored($env, $_ENV);
            $this->assertEnvironmentRestored($server, $_SERVER);
            $this->assertSame($keepStatic, StaticDriver::isKeepStaticConnections());
        } finally {
            TestDirectoryIsolation::removeDirectory($directory);
        }
    }

    #[TestWith(['missing-root'])]
    #[TestWith(['redirected-root'])]
    #[TestWith(['redirected-sessions'])]
    #[TestWith(['outside-database'])]
    public function testRejectsEscapingFixtureBeforeBoot(string $case): void
    {
        $directory = TestDirectoryIsolation::createProjectTempDir('controller-fixture-guard');
        $other = TestDirectoryIsolation::createProjectTempDir('controller-fixture-untouched');
        TestDirectoryIsolation::createHatfieldTree($directory);
        $root = $directory;
        $database = $directory.'/controller.sqlite';
        $message = 'Fixture directory is missing or redirected:';
        if ('missing-root' === $case) {
            $root .= '/missing';
        } elseif ('redirected-root' === $case) {
            $root .= '/redirected';
            symlink($other, $root);
        } elseif ('redirected-sessions' === $case) {
            symlink($other, $directory.'/.hatfield/sessions');
            $message = 'Fixture sessions directory is redirected:';
        } else {
            $database = $other.'/controller.sqlite';
            $message = 'Controller database must be inside the isolated fixture.';
        }
        try {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage($message);
            ControllerReplayFixtureKernel::withContainer($root, $database, static function (): never {
                throw new \LogicException('Must refuse before boot.');
            });
        } finally {
            $this->assertSame(['.', '..'], scandir($other));
            $this->assertFileDoesNotExist($directory.'/controller.sqlite');
            TestDirectoryIsolation::removeDirectory($directory);
            TestDirectoryIsolation::removeDirectory($other);
        }
    }

    public function testPreservesCallerExceptionHandler(): void
    {
        $directory = TestDirectoryIsolation::createProjectTempDir('controller-fixture-handler');
        TestDirectoryIsolation::createHatfieldTree($directory);
        $handler = [new ErrorHandler(), 'handleException'];
        set_exception_handler($handler);
        try {
            ControllerReplayFixtureKernel::withContainer($directory, 'controller.sqlite', static fn (): null => null);
            $actual = set_exception_handler(static fn (): null => null);
            restore_exception_handler();
            if ($actual !== $handler) {
                // Restore our own handler before reporting the regression.
                set_exception_handler($handler);
            }
            $this->assertTrue($actual === $handler, 'Fixture removed the caller exception handler.');
        } finally {
            restore_exception_handler();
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

    /** @param array<string, mixed> $expected
     * @param array<string, mixed> $actual
     */
    private function assertEnvironmentRestored(array $expected, array $actual): void
    {
        $changedKeys = [];
        foreach (array_unique([...array_keys($expected), ...array_keys($actual)]) as $key) {
            if (!\array_key_exists($key, $expected) || !\array_key_exists($key, $actual) || $expected[$key] !== $actual[$key]) {
                $changedKeys[] = $key;
            }
        }
        $this->assertSame([], $changedKeys, 'Environment keys were not restored.');
    }
}
