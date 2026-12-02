<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Runtime\Controller\E2E\Support;

use DAMA\DoctrineTestBundle\Doctrine\DBAL\StaticDriver;
use Ineersa\CodingAgent\Kernel;
use Ineersa\CodingAgent\Tests\Support\ProjectDir;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\HttpKernel\KernelInterface;

/** Short-lived kernel sharing the controller's isolated fixture, without a seed subprocess. */
final class ControllerReplayFixtureKernel
{
    /**
     * @template T
     *
     * @param callable(ContainerInterface): T $callback
     *
     * @return T
     */
    public static function withContainer(
        string $isolatedProjectDir,
        string $appDbEnvPath,
        callable $callback,
    ): mixed {
        // Reject redirected fixture roots before the kernel can write settings or data.
        foreach ([$isolatedProjectDir, $isolatedProjectDir.'/.hatfield'] as $directory) {
            if (realpath($directory) !== $directory) {
                throw new \RuntimeException('Fixture directory is missing or redirected: '.$directory);
            }
        }
        $sessions = $isolatedProjectDir.'/.hatfield/sessions';
        if (is_link($sessions) || (file_exists($sessions) && realpath($sessions) !== $sessions)) {
            throw new \RuntimeException('Fixture sessions directory is redirected: '.$sessions);
        }
        $appDbEnvPath = Path::makeAbsolute($appDbEnvPath, $isolatedProjectDir);
        if (\dirname($appDbEnvPath) !== $isolatedProjectDir || is_link($appDbEnvPath)) {
            throw new \RuntimeException('Controller database must be inside the isolated fixture.');
        }

        $saved = [
            'cwd' => getcwd(),
            'APP_ENV' => getenv('APP_ENV'),
            'APP_DEBUG' => getenv('APP_DEBUG'),
            'APP_SECRET' => getenv('APP_SECRET'),
            'DOCTRINE_DEPRECATIONS' => getenv('DOCTRINE_DEPRECATIONS'),
            'HATFIELD_CWD' => getenv('HATFIELD_CWD'),
            'HATFIELD_CACHE_DIR' => getenv('HATFIELD_CACHE_DIR'),
            'HOME' => getenv('HOME'),
            'HATFIELD_CONTROLLER_TEST_DATABASE_PATH' => getenv('HATFIELD_CONTROLLER_TEST_DATABASE_PATH'),
            'env' => [
                'APP_ENV' => $_ENV['APP_ENV'] ?? null,
                'APP_DEBUG' => $_ENV['APP_DEBUG'] ?? null,
                'APP_SECRET' => $_ENV['APP_SECRET'] ?? null,
                'DOCTRINE_DEPRECATIONS' => $_ENV['DOCTRINE_DEPRECATIONS'] ?? null,
                'HATFIELD_CWD' => $_ENV['HATFIELD_CWD'] ?? null,
                'HATFIELD_CACHE_DIR' => $_ENV['HATFIELD_CACHE_DIR'] ?? null,
                'HOME' => $_ENV['HOME'] ?? null,
                'HATFIELD_CONTROLLER_TEST_DATABASE_PATH' => $_ENV['HATFIELD_CONTROLLER_TEST_DATABASE_PATH'] ?? null,
            ],
            'server' => [
                'APP_ENV' => $_SERVER['APP_ENV'] ?? null,
                'APP_DEBUG' => $_SERVER['APP_DEBUG'] ?? null,
                'APP_SECRET' => $_SERVER['APP_SECRET'] ?? null,
                'DOCTRINE_DEPRECATIONS' => $_SERVER['DOCTRINE_DEPRECATIONS'] ?? null,
                'HATFIELD_CWD' => $_SERVER['HATFIELD_CWD'] ?? null,
                'HATFIELD_CACHE_DIR' => $_SERVER['HATFIELD_CACHE_DIR'] ?? null,
                'HOME' => $_SERVER['HOME'] ?? null,
                'HATFIELD_CONTROLLER_TEST_DATABASE_PATH' => $_SERVER['HATFIELD_CONTROLLER_TEST_DATABASE_PATH'] ?? null,
            ],
        ];

        $kernel = null;
        $keepStatic = null;
        $exceptionHandler = set_exception_handler(static fn (): null => null);
        restore_exception_handler();
        try {
            if (class_exists(StaticDriver::class)) {
                $keepStatic = StaticDriver::isKeepStaticConnections();
                StaticDriver::setKeepStaticConnections(false);
            }

            if (!@chdir($isolatedProjectDir)) {
                throw new \RuntimeException('Unable to chdir into isolated project: '.$isolatedProjectDir);
            }

            self::put('APP_ENV', 'test');
            self::put('APP_DEBUG', '0');
            self::put('APP_SECRET', 'test-secret');
            self::put('HATFIELD_CWD', $isolatedProjectDir);
            // Settings also search HOME/.hatfield; pin it to the isolated tree like the controller subprocess.
            self::put('HOME', $isolatedProjectDir);
            self::put('HATFIELD_CONTROLLER_TEST_DATABASE_PATH', $appDbEnvPath);
            // Match controllerSubprocessEnv: a relative Castor cache belongs to
            // the checkout, not each fixture CWD. Cold boot is still valid.
            if (false !== $saved['HATFIELD_CACHE_DIR'] && '' !== trim($saved['HATFIELD_CACHE_DIR'])) {
                self::put('HATFIELD_CACHE_DIR', Path::makeAbsolute($saved['HATFIELD_CACHE_DIR'], ProjectDir::get()));
            }

            $kernel = new Kernel('test', false);
            $kernel->boot();

            $container = $kernel->getContainer();
            if ($container->has('test.service_container')) {
                $container = $container->get('test.service_container');
            }

            return $callback($container);
        } finally {
            if ($kernel instanceof KernelInterface) {
                $kernel->shutdown();
            }
            // FrameworkBundle can reuse the caller's Symfony handler, or boot
            // can fail before registration. Pop only a handler actually added.
            $currentHandler = set_exception_handler(static fn (): null => null);
            restore_exception_handler();
            if ($currentHandler !== $exceptionHandler) {
                restore_exception_handler();
            }
            if (null !== $keepStatic && class_exists(StaticDriver::class)) {
                StaticDriver::setKeepStaticConnections($keepStatic);
            }

            if (\is_string($saved['cwd']) && '' !== $saved['cwd']) {
                @chdir($saved['cwd']);
            }

            self::restore('APP_ENV', $saved['APP_ENV'], $saved['env']['APP_ENV'], $saved['server']['APP_ENV']);
            self::restore('APP_DEBUG', $saved['APP_DEBUG'], $saved['env']['APP_DEBUG'], $saved['server']['APP_DEBUG']);
            self::restore('APP_SECRET', $saved['APP_SECRET'], $saved['env']['APP_SECRET'], $saved['server']['APP_SECRET']);
            self::restore('DOCTRINE_DEPRECATIONS', $saved['DOCTRINE_DEPRECATIONS'], $saved['env']['DOCTRINE_DEPRECATIONS'], $saved['server']['DOCTRINE_DEPRECATIONS']);
            self::restore('HATFIELD_CWD', $saved['HATFIELD_CWD'], $saved['env']['HATFIELD_CWD'], $saved['server']['HATFIELD_CWD']);
            self::restore('HATFIELD_CACHE_DIR', $saved['HATFIELD_CACHE_DIR'], $saved['env']['HATFIELD_CACHE_DIR'], $saved['server']['HATFIELD_CACHE_DIR']);
            self::restore('HOME', $saved['HOME'], $saved['env']['HOME'], $saved['server']['HOME']);
            self::restore('HATFIELD_CONTROLLER_TEST_DATABASE_PATH', $saved['HATFIELD_CONTROLLER_TEST_DATABASE_PATH'], $saved['env']['HATFIELD_CONTROLLER_TEST_DATABASE_PATH'], $saved['server']['HATFIELD_CONTROLLER_TEST_DATABASE_PATH']);
        }
    }

    private static function put(string $key, string $value): void
    {
        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;
        putenv($key.'='.$value);
    }

    private static function restore(string $key, mixed $getenvValue, mixed $envValue, mixed $serverValue): void
    {
        if (false === $getenvValue || null === $getenvValue) {
            putenv($key);
            unset($_ENV[$key], $_SERVER[$key]);
        } else {
            putenv($key.'='.$getenvValue);
        }

        if (null === $envValue) {
            unset($_ENV[$key]);
        } else {
            $_ENV[$key] = $envValue;
        }

        if (null === $serverValue) {
            unset($_SERVER[$key]);
        } else {
            $_SERVER[$key] = $serverValue;
        }
    }
}
