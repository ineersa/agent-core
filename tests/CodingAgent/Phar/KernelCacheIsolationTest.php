<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Phar;

use Ineersa\CodingAgent\Kernel;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;

/**
 * Source-checkout cache contract.
 *
 * Source checkouts keep project-local (or HATFIELD_CACHE_DIR override)
 * Symfony containers under `<root>/<environment>` with no artifact
 * identity segment. Installed PHAR/native identity isolation is proven
 * by PharSmokeTest and PharArtifactCacheRelocationTest against real
 * archives — this class only covers the source path on a booted kernel.
 */
class KernelCacheIsolationTest extends IsolatedKernelTestCase
{
    /**
     * Source-checkout caches must not include PHAR/native artifact identity.
     */
    public function testCacheDirectoryHasNoArtifactIdentityInSourceMode(): void
    {
        $kernel = self::$kernel;
        $this->assertNotNull($kernel, 'Kernel must be booted by IsolatedKernelTestCase::setUp()');
        $cacheDir = $kernel->getCacheDir();

        // Source mode honors HATFIELD_CACHE_DIR override (the test bootstrap
        // sets an absolute per-process root) then appends /<env> only — no XDG
        // installed root and no artifact identity segment.
        $override = getenv('HATFIELD_CACHE_DIR');
        if (false !== $override && '' !== $override) {
            $root = str_starts_with($override, '/')
                ? $override
                : $this->isolatedCwd().'/'.$override;
        } else {
            $root = $this->isolatedCwd().'/.hatfield/cache';
        }
        $expected = $root.'/test';
        $this->assertSame(
            $expected,
            $cacheDir,
            'Source-checkout cache must be override root + /test with no installed XDG identity. Got: '.$cacheDir
        );
    }

    public function testCacheDirectoryIsDeterministic(): void
    {
        $kernel = self::$kernel;
        $this->assertNotNull($kernel, 'Kernel must be booted');

        $dir1 = $kernel->getCacheDir();
        $dir2 = $kernel->getCacheDir();

        $this->assertSame($dir1, $dir2, 'Cache directory must be deterministic across repeated calls.');
    }

    public function testDifferentProjectRootsDoNotReuseLoadedContainerClasses(): void
    {
        $first = self::getContainer()->get('kernel')->getContainer();
        $otherProject = TestDirectoryIsolation::createProjectTempDir('kernel-cache-root');
        $cwd = getcwd();
        $env = getenv('HATFIELD_CWD');
        $cacheRoot = getenv('HATFIELD_CACHE_DIR');
        $envArray = $_ENV;
        $serverArray = $_SERVER;
        $other = new Kernel('test', false);
        try {
            // Kernels in one test process share its cache root; the project-local default separates projects.
            putenv('HATFIELD_CACHE_DIR');
            chdir($otherProject);
            $other->boot();
            $second = $other->getContainer();
            $this->assertNotSame($first::class, $second::class);
            $this->assertSame($other->getBuildDir(), $second->getParameter('kernel.build_dir'));
        } finally {
            $other->shutdown();
            chdir($cwd);
            putenv(false === $env ? 'HATFIELD_CWD' : 'HATFIELD_CWD='.$env);
            putenv(false === $cacheRoot ? 'HATFIELD_CACHE_DIR' : 'HATFIELD_CACHE_DIR='.$cacheRoot);
            $_ENV = $envArray;
            $_SERVER = $serverArray;
            TestDirectoryIsolation::removeDirectory($otherProject);
        }
    }
}
