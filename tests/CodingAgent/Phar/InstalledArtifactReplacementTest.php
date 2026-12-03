<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Phar;

use Ineersa\CodingAgent\Build\InstalledArtifactCache;
use Ineersa\CodingAgent\Tests\Support\InstalledArtifactFixture;
use Ineersa\CodingAgent\Tests\Support\ProjectDir;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class InstalledArtifactReplacementTest extends TestCase
{
    public function testSymlinkInstallPreservesLazyClassLoadingAndPhysicalExecutablePath(): void
    {
        $this->exerciseReplacement('');
    }

    #[Group('native-artifact')]
    public function testFusedSymlinkInstallPreservesLazyClassLoading(): void
    {
        $native = getenv('HATFIELD_NATIVE_BINARY_PATH');
        if (false === $native || !is_file($native) || 'Linux' !== \PHP_OS_FAMILY) {
            $this->markTestSkipped('Requires built Linux HATFIELD_NATIVE_BINARY_PATH for the micro runtime prefix.');
        }
        $handle = fopen($native, 'rb');
        $this->assertIsResource($handle);
        try {
            $header = fread($handle, 64);
            $this->assertSame("\x7fELF", substr($header, 0, 4));
            $offset = unpack('Poffset', substr($header, 40, 8))['offset'];
            $size = unpack('vsize', substr($header, 58, 2))['size'];
            $count = unpack('vcount', substr($header, 60, 2))['count'];
            rewind($handle);
            $prefix = fread($handle, $offset + $size * $count);
        } finally {
            fclose($handle);
        }
        $this->exerciseReplacement($prefix);
    }

    private function exerciseReplacement(string $prefix): void
    {
        $fixture = new InstalledArtifactFixture();
        $root = $fixture->root;
        $publisher = new InstalledArtifactCache();
        $process = null;
        $pipes = [];
        try {
            $fixture->directory('home');
            $fixture->directory('cache');
            $env = array_merge(getenv(), ['HOME' => $root.'/home', 'XDG_CACHE_HOME' => $root.'/cache', 'HATFIELD_CACHE_DIR' => $root.'/cache']);
            unset($env['HATFIELD_SESSION_ID']);
            $builder = <<<'PHP'
<?php
$p = new Phar($argv[1]);
$p['padding'] = str_repeat('x', (int) $argv[3]);
$p['lazy.php'] = '<?php class LateLoaded { const VERSION = "'.$argv[2].'"; }';
$p['interface.php'] = file_get_contents($argv[4].'/src/CodingAgent/Runtime/Process/AppExecutableLocator.php');
$p['locator.php'] = file_get_contents($argv[4].'/src/CodingAgent/Runtime/Process/PharExecutableLocator.php');
$p['main.php'] = <<<'CODE'
<?php
if (($argv[1] ?? '') === '--version') {
    echo "Hatfield replacement probe\n";
    return;
}
require 'phar://probe/interface.php';
require 'phar://probe/locator.php';
$locator = new Ineersa\CodingAgent\Runtime\Process\PharExecutableLocator();
fwrite(STDOUT, $locator->path()."\n");
fgets(STDIN);
require 'phar://probe/lazy.php';
echo LateLoaded::VERSION, "\n";
CODE;
$p->setStub("#!/usr/bin/env php\n".'<?php Phar::mapPhar("probe"); require "phar://probe/main.php"; __HALT_COMPILER();');
PHP;
            $fixture->write('build.php', $builder);
            foreach (['old' => 1, 'new' => 2000] as $version => $padding) {
                (new Process([\PHP_BINARY, '-d', 'phar.readonly=0', $fixture->path('build.php'), $fixture->path($version.'.phar'), $version, (string) $padding, ProjectDir::get()], $root, $env))->mustRun();
                $fixture->write($version, $prefix.file_get_contents($root.'/'.$version.'.phar'), true);
            }
            $path = $fixture->path('bin/hatfield');
            $publisher->publish($fixture->path('old'), $fixture->path('bin'));
            $physicalOld = realpath($path);
            $command = '' === $prefix ? [\PHP_BINARY, $path] : [$path];
            // Pipe barrier, not a timing window: replacement occurs only after the
            // old PHAR manifest is loaded, and the lazy class only after replacement.
            $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $env);
            $this->assertIsResource($process);
            stream_set_timeout($pipes[1], 10);
            $this->assertSame($physicalOld."\n", fgets($pipes[1]));
            $publisher->publish($fixture->path('new'), $fixture->path('bin'));
            $physicalNew = realpath($path);
            $this->assertNotSame($physicalOld, $physicalNew);
            $fresh = new Process($command, $root, $env);
            $fresh->setInput("go\n");
            $fresh->mustRun();
            $this->assertSame($physicalNew."\nnew\n", $fresh->getOutput());
            fwrite($pipes[0], "go\n");
            fclose($pipes[0]);
            unset($pipes[0]);
            $this->assertSame("old\n", stream_get_contents($pipes[1]));
            $this->assertSame('', stream_get_contents($pipes[2]));
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            $pipes = [];
            $this->assertSame(0, proc_close($process));
            $process = null;
        } finally {
            // EOF releases the child's barrier even on an assertion failure.
            foreach ($pipes as $pipe) {
                if (\is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            if (\is_resource($process)) {
                proc_close($process);
            }
            $fixture->close();
        }
    }
}
