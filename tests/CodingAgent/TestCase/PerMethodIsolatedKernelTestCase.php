<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\TestCase;

use Ineersa\CodingAgent\Kernel;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DependencyInjection\Container;

/**
 * Base class for tests that need an isolated CWD and usually a fresh kernel
 * for EVERY test method.
 *
 * Use this only when per-class kernel boot ({@see IsolatedKernelTestCase})
 * is insufficient — for example when tests mutate the live container via
 * {@see Container::set()}, when
 * services cache state that cannot be cleared between methods, or when
 * per-method filesystem artifacts must be visible to a freshly-booted kernel.
 *
 * For most DB/config tests, the per-class {@see IsolatedKernelTestCase} is
 * preferred because it is dramatically faster.
 *
 * Lifecycle per test method:
 *  1. setUp(): creates isolated CWD + .hatfield tree, sets env vars,
 *     by default boots the kernel, then calls {@see afterKernelBoot()} so subclasses
 *     can install spies/mocks.
 *  2. tearDown(): restores original CWD, shuts down kernel directly
 *     (avoiding ensureKernelShutdown's re-boot side effect), removes
 *     the isolated directory, and pops the exception handler.
 *
 * Subclasses override {@see afterKernelBoot()} — not setUp() or tearDown() —
 * to inject spies or perform one-time per-method setup after kernel boot.
 */
abstract class PerMethodIsolatedKernelTestCase extends KernelTestCase
{
    protected const bool ISOLATE_HOME = false;
    protected const bool BOOT_KERNEL_IN_SETUP = true;

    private string $isolatedCwd;
    private string $isolatedHome;
    /** @var array{string|false, mixed, mixed}|null */
    private ?array $previousHome = null;
    private string|false $originalCwd;

    /** @var list<callable> */
    private array $exceptionHandlersAtTestMethodStart = [];

    // ── Per-method lifecycle ─────────────────────────────────────

    protected function setUp(): void
    {
        $this->exceptionHandlersAtTestMethodStart = self::captureActiveExceptionHandlers();

        // Do NOT call parent::setUp() — KernelTestCase::setUp() is an
        // empty hook, and kernel boot is handled here.

        $this->isolatedCwd = $this->createIsolatedWorkingDirectory();
        TestDirectoryIsolation::createHatfieldTree($this->isolatedCwd);

        if (static::ISOLATE_HOME) {
            $this->isolatedHome = $this->isolatedCwd.'/home';
            TestDirectoryIsolation::createHatfieldTree($this->isolatedHome);
            $this->previousHome = [getenv('HOME'), $_ENV['HOME'] ?? null, $_SERVER['HOME'] ?? null];
            putenv('HOME='.$this->isolatedHome);
            $_ENV['HOME'] = $_SERVER['HOME'] = $this->isolatedHome;
        }

        $this->originalCwd = getcwd();
        chdir($this->isolatedCwd);

        $_ENV['APP_ENV'] = 'test';
        $_ENV['APP_DEBUG'] = '0';
        $_ENV['APP_SECRET'] = 'test-secret';
        $_ENV['HATFIELD_CWD'] = $this->isolatedCwd;
        putenv('HATFIELD_CWD='.$this->isolatedCwd);

        if (static::BOOT_KERNEL_IN_SETUP) {
            // Boot without debug mode so Symfony ErrorHandler does not leave
            // exception handlers on PHPUnit's stack and mark tests risky.
            self::bootKernel(['environment' => 'test', 'debug' => false]);

            // Hook for subclasses to install spies/mocks after kernel boot.
            $this->afterKernelBoot();
        }
    }

    protected function tearDown(): void
    {
        // Restore original CWD before kernel shutdown.
        if (false !== $this->originalCwd) {
            @chdir($this->originalCwd);
        }

        if (self::$booted) {
            // Direct shutdown to avoid ensureKernelShutdown's internal
            // re-boot, which would push an extra exception handler and
            // leak it onto the handler stack for downstream test classes.
            self::$kernel->shutdown();
        }

        // KernelTestCase keeps its kernel reference in a static property shared
        // by all test classes in this worker. Clear it before removing this
        // method's CWD so the next kernel boot cannot reuse a container whose
        // proxy paths belong to this isolated cache root.
        self::$kernel = null;
        self::$class = null;
        self::$booted = false;

        if (null !== $this->previousHome) {
            [$process, $env, $server] = $this->previousHome;
            putenv(false === $process ? 'HOME' : 'HOME='.$process);
            unset($_ENV['HOME'], $_SERVER['HOME']);
            if (null !== $env) {
                $_ENV['HOME'] = $env;
            }
            if (null !== $server) {
                $_SERVER['HOME'] = $server;
            }
        }

        // Clean up the isolated directory tree.
        if (isset($this->isolatedCwd) && is_dir($this->isolatedCwd)) {
            TestDirectoryIsolation::removeDirectory($this->isolatedCwd);
        }

        // Restore the exact handler stack from before this test method ran.
        // A single restore_exception_handler() is wrong when a prior test left
        // handlers on the stack: boot may not push another (ErrorHandler::$replace=false)
        // but tearDown would still pop one, triggering PHPUnit risky detection.
        self::restoreActiveExceptionHandlers($this->exceptionHandlersAtTestMethodStart);

        // Do NOT call parent::tearDown() — KernelTestCase::tearDown()
        // calls ensureKernelShutdown() which re-boots the kernel.
    }

    /**
     * Override in subclasses to install spies, configure container
     * overrides via Container::set(), or perform other per-method
     * setup that requires a booted kernel.
     *
     * Called only when setUp() boots the kernel, before the
     * test method body runs.
     */
    protected function afterKernelBoot(): void
    {
        // Default: no-op.
    }

    /**
     * Create the per-method isolated working directory used as HATFIELD_CWD.
     *
     * Default is project var/tmp. Override to createOsTempDir() when the
     * contract requires an ancestor walk that must not discover monorepo
     * AGENTS.md / skills under the project tree (AgentsContextDiscovery
     * walks from cwd to filesystem root).
     */
    protected function createIsolatedWorkingDirectory(): string
    {
        return TestDirectoryIsolation::createProjectTempDir('hatfield-test', 0o750);
    }

    // ── Kernel factory ───────────────────────────────────────────

    /**
     * Override so subclasses don't need KERNEL_CLASS in phpunit.xml.dist.
     */
    protected static function createKernel(array $options = []): Kernel
    {
        $env = $options['environment'] ?? $_ENV['APP_ENV'] ?? $_SERVER['APP_ENV'] ?? 'test';
        $debug = (bool) ($options['debug'] ?? $_ENV['APP_DEBUG'] ?? $_SERVER['APP_DEBUG'] ?? false);

        return new Kernel($env, $debug);
    }

    // ─── Utility ─────────────────────────────────────────────────

    /** Returns the method-owned HOME when ISOLATE_HOME is enabled. */
    protected function isolatedHome(): string
    {
        return $this->isolatedHome;
    }

    /**
     * Returns the isolated project temp directory created during setUp().
     * Subclasses writing temp files (e.g. prompt templates) can use this
     * instead of reflection to find the isolated CWD.
     */
    protected function isolatedCwd(): string
    {
        return $this->isolatedCwd;
    }

    // ── Exception handler stack ─────────────────────────────────

    /**
     * @return list<callable>
     */
    private static function captureActiveExceptionHandlers(): array
    {
        $handlers = [];

        while (true) {
            $previousHandler = set_exception_handler(static fn () => null);
            restore_exception_handler();

            if (null === $previousHandler) {
                break;
            }

            $handlers[] = $previousHandler;
            restore_exception_handler();
        }

        $handlers = array_reverse($handlers);

        foreach ($handlers as $handler) {
            set_exception_handler($handler);
        }

        return $handlers;
    }

    /**
     * @param list<callable> $handlers
     */
    private static function restoreActiveExceptionHandlers(array $handlers): void
    {
        while (true) {
            $previousHandler = set_exception_handler(static fn () => null);
            restore_exception_handler();

            if (null === $previousHandler) {
                break;
            }

            restore_exception_handler();
        }

        foreach ($handlers as $handler) {
            set_exception_handler($handler);
        }
    }
}
