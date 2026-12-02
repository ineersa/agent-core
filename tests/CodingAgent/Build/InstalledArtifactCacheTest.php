<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Build;

use Ineersa\CodingAgent\Build\InstalledArtifactCache;
use Ineersa\CodingAgent\Tests\Support\ProjectDir;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use PHPUnit\Framework\TestCase;

final class InstalledArtifactCacheTest extends TestCase
{
    public function testHeldReleasedAndLegacyCachesAndRecreation(): void
    {
        $root = TestDirectoryIsolation::createProjectTempDir('installed-cache');
        try {
            $cache = new InstalledArtifactCache();
            $identity = str_repeat('a', 64).'-'.str_repeat('b', 64);
            $legacy = str_repeat('c', 64).'-'.str_repeat('d', 64);
            $lock = $cache->acquireCache($root, 'prod', $identity);
            mkdir($root.'/prod/'.$legacy);
            $cache->cleanup($root);
            $this->assertDirectoryExists($root.'/prod/'.$identity);
            $this->assertDirectoryDoesNotExist($root.'/prod/'.$legacy);
            $lock->release();
            $cache->cleanup($root);
            $this->assertDirectoryDoesNotExist($root.'/prod/'.$identity);
            $lock = $cache->acquireCache($root, 'prod', $identity);
            $this->assertDirectoryExists($root.'/prod/'.$identity);
            $lock->release();
        } finally {
            TestDirectoryIsolation::removeDirectory($root);
        }
    }

    public function testStartingProcessRecreatesDeletedCacheAndProtectsItUntilExit(): void
    {
        $root = TestDirectoryIsolation::createProjectTempDir('installed-cache-barrier');
        $process = null;
        $pipes = [];
        try {
            $identity = str_repeat('a', 64).'-'.str_repeat('b', 64);
            $cache = new InstalledArtifactCache();
            $initial = $cache->acquireCache($root, 'prod', $identity);
            $initial->release();
            $script = <<<'PHP'
require $argv[1].'/vendor/autoload.php';
$cache = new Ineersa\CodingAgent\Build\InstalledArtifactCache();
echo "READY\n";
fgets(STDIN);
$lock = $cache->acquireCache($argv[2], 'prod', $argv[3]);
echo is_dir($argv[2].'/prod/'.$argv[3]) ? "HELD\n" : "MISSING\n";
fgets(STDIN);
PHP;
            $env = getenv();
            unset($env['HATFIELD_SESSION_ID']);
            $env['HOME'] = $root;
            $env['HATFIELD_CACHE_DIR'] = $root;
            $process = proc_open([\PHP_BINARY, '-r', $script, ProjectDir::get(), $root, $identity], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $env);
            $this->assertIsResource($process);
            stream_set_timeout($pipes[1], 10);
            $this->assertSame("READY\n", fgets($pipes[1]));
            $cache->cleanup($root);
            $this->assertDirectoryDoesNotExist($root.'/prod/'.$identity);
            fwrite($pipes[0], "acquire\n");
            $this->assertSame("HELD\n", fgets($pipes[1]));
            $cache->cleanup($root);
            $this->assertDirectoryExists($root.'/prod/'.$identity);
            fclose($pipes[0]);
            unset($pipes[0]);
            $this->assertSame('', stream_get_contents($pipes[2]));
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            $pipes = [];
            $this->assertSame(0, proc_close($process));
            $process = null;
            $cache->cleanup($root);
            $this->assertDirectoryDoesNotExist($root.'/prod/'.$identity);
        } finally {
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            if (\is_resource($process)) {
                proc_close($process);
            }
            TestDirectoryIsolation::removeDirectory($root);
        }
    }

    public function testSymlinksAndUnknownFilesAreNotRemoved(): void
    {
        $root = TestDirectoryIsolation::createProjectTempDir('installed-cache-safe');
        try {
            mkdir($root.'/cache/prod', 0755, true);
            mkdir($root.'/outside');
            file_put_contents($root.'/outside/keep', 'keep');
            $identity = str_repeat('a', 64).'-'.str_repeat('b', 64);
            symlink($root.'/outside', $root.'/cache/prod/'.$identity);
            $nested = str_repeat('c', 64).'-'.str_repeat('d', 64);
            mkdir($root.'/cache/prod/'.$nested);
            symlink($root.'/outside', $root.'/cache/prod/'.$nested.'/linked');
            mkdir($root.'/cache/prod/unknown');
            (new InstalledArtifactCache())->cleanup($root.'/cache');
            $this->assertFileExists($root.'/outside/keep');
            $this->assertTrue(is_link($root.'/cache/prod/'.$identity));
            $this->assertTrue(is_link($root.'/cache/prod/'.$nested.'/linked'));
            $this->assertDirectoryExists($root.'/cache/prod/unknown');
        } finally {
            TestDirectoryIsolation::removeDirectory($root);
        }
    }

    public function testSymlinkedCacheRootIsRefused(): void
    {
        $root = TestDirectoryIsolation::createProjectTempDir('installed-root-link');
        try {
            mkdir($root.'/outside');
            symlink($root.'/outside', $root.'/cache');
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('Refusing installed-artifact cleanup through a symlink');
            (new InstalledArtifactCache())->cleanup($root.'/cache');
        } finally {
            TestDirectoryIsolation::removeDirectory($root);
        }
    }

    public function testArtifactCollectorKeepsCurrentPreviousAndHeldAcrossCacheRoots(): void
    {
        $root = TestDirectoryIsolation::createProjectTempDir('installed-versions');
        try {
            mkdir($root.'/.hatfield-versions');
            $paths = [];
            foreach (['current', 'previous', 'held', 'unused'] as $value) {
                $path = $root.'/.hatfield-versions/'.hash('sha256', $value);
                file_put_contents($path, $value);
                $paths[$value] = $path;
            }
            symlink('.hatfield-versions/'.basename($paths['current']), $root.'/hatfield');
            symlink(basename($paths['previous']), $root.'/.hatfield-versions/previous');
            file_put_contents($root.'/.hatfield-versions/unknown', 'keep');
            file_put_contents($root.'/outside', 'external');
            $linked = $root.'/.hatfield-versions/'.hash('sha256', 'external');
            symlink($root.'/outside', $linked);
            $cache = new InstalledArtifactCache();
            $held = $cache->acquireArtifact($paths['held']);
            $cache->cleanup($root.'/cache', $root);
            foreach (['current', 'previous', 'held'] as $value) {
                $this->assertFileExists($paths[$value]);
            }
            $this->assertFileDoesNotExist($paths['unused']);
            $this->assertFileExists($root.'/.hatfield-versions/unknown');
            $this->assertTrue(is_link($linked));
            $this->assertSame('external', file_get_contents($root.'/outside'));
            $held?->release();
            $cache->cleanup($root.'/other-cache', $root);
            $this->assertFileDoesNotExist($paths['held']);
        } finally {
            TestDirectoryIsolation::removeDirectory($root);
        }
    }
}
