<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Phar;

use Ineersa\CodingAgent\Kernel;
use Ineersa\CodingAgent\Tests\Support\ProjectDir;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Config\Resource\FileExistenceResource;
use Symfony\Component\Config\Resource\FileResource;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Source-checkout cache contract.
 *
 * Source checkouts keep project-local (or HATFIELD_CACHE_DIR override)
 * Symfony containers under `<root>/<environment>` with no artifact
 * identity segment. Installed PHAR/native identity isolation is proven
 * by PharSmokeTest and PharArtifactCacheRelocationTest against real
 * archives — this class covers source paths on booted kernels and direct
 * debug container compilation.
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

    /** @return iterable<string, array{string, bool}> */
    public static function debugConfigCases(): iterable
    {
        foreach (['dev', 'test'] as $environment) {
            yield $environment.' without generated files' => [$environment, false];
            yield $environment.' with existing generated files' => [$environment, true];
        }
    }

    #[DataProvider('debugConfigCases')]
    public function testDebugCompilationDoesNotGenerateOrTrackConfigArtifacts(string $environment, bool $existingFiles): void
    {
        $project = ProjectDir::get();
        $root = TestDirectoryIsolation::createProjectTempDir('kernel-config');
        $filesystem = new Filesystem();
        $config = $root.'/config';
        $artifacts = [$config.'/reference.php', $config.'/schema.json'];

        try {
            $this->assertSame($root, realpath($root));
            $filesystem->mkdir($config);
            $this->assertSame($config, realpath($config));
            $filesystem->mirror($project.'/config', $config);
            foreach ($artifacts as $artifact) {
                $filesystem->remove($artifact);
                if ($existingFiles) {
                    $filesystem->dumpFile($artifact, "existing artifact\n");
                }
            }

            // Service and entity discovery reads these inputs; compilation writes only to the fixture.
            foreach (['src', 'tests', 'vendor'] as $directory) {
                $filesystem->symlink($project.'/'.$directory, $root.'/'.$directory);
            }
            $filesystem->copy($project.'/composer.json', $root.'/composer.json');
            $kernel = new class($environment, $root) extends Kernel {
                public function __construct(string $environment, private readonly string $root)
                {
                    parent::__construct($environment, true);
                }

                public function getProjectDir(): string
                {
                    return $this->root;
                }

                public function getCacheDir(): string
                {
                    return $this->root.'/cache';
                }

                public function createContainerBuilder(): ContainerBuilder
                {
                    $this->initializeBundles();

                    return $this->buildContainer();
                }
            };
            $container = $kernel->createContainerBuilder();
            // FrameworkExtension uses this private parameter for lint:yaml before compilation removes it.
            $this->assertSame($config, $container->getParameterBag()->unescapeValue($container->getParameter('.kernel.config_dir')));
            $container->compile();
            $resources = array_map(
                static fn ($resource): string => $resource instanceof FileResource || $resource instanceof FileExistenceResource
                    ? $resource->getResource()
                    : (string) $resource,
                $container->getResources(),
            );
            foreach ($artifacts as $artifact) {
                if ($existingFiles) {
                    $this->assertSame("existing artifact\n", file_get_contents($artifact));
                } else {
                    $this->assertFileDoesNotExist($artifact);
                }
                $this->assertNotContains($artifact, $resources, 'Generated file must not invalidate the container cache.');
            }

            $bundleDefinitions = require $config.'/bundles.php';
            $expectedBundles = array_keys(array_filter(
                $bundleDefinitions,
                static fn (array $environments): bool => $environments[$environment] ?? $environments['all'] ?? false,
            ));
            // Symfony also registers internal bundles that are not declared in bundles.php.
            $registeredBundles = array_intersect(array_values($container->getParameter('kernel.bundles')), array_keys($bundleDefinitions));
            $this->assertEqualsCanonicalizing($expectedBundles, array_values($registeredBundles));
        } finally {
            TestDirectoryIsolation::removeDirectory($root);
        }
    }
}
