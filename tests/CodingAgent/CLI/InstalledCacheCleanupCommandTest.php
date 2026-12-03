<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\CLI;

use Ineersa\CodingAgent\Build\InstalledArtifactCache;
use Ineersa\CodingAgent\CLI\InstalledCacheCleanupCommand;
use Ineersa\CodingAgent\Tests\Support\InstalledArtifactFixture;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

final class InstalledCacheCleanupCommandTest extends TestCase
{
    public function testRealCommandOptionsDryRunAndVersionReclamation(): void
    {
        $f = new InstalledArtifactFixture();
        $previous = getenv('HATFIELD_CACHE_DIR');
        try {
            $f->directory('cache');
            putenv('HATFIELD_CACHE_DIR='.$f->path('cache'));
            $service = new InstalledArtifactCache();
            $old = $service->publish($f->write('old', 'old', true), $f->path('install'));
            $service->publish($f->write('middle', 'middle', true), $f->path('install'));
            $current = $service->publish($f->write('current', 'current', true), $f->path('install'));
            $identity = str_repeat('a', 64).'-'.str_repeat('b', 64);
            $f->directory('cache/prod/'.$identity);
            $app = new Application();
            $app->addCommand(new InstalledCacheCleanupCommand($service));
            $tester = new CommandTester($app->find('cache:installed:cleanup'));
            $this->assertSame(0, $tester->execute(['--install-dir' => $f->path('install'), '--dry-run' => true]));
            $this->assertStringContainsString('would_remove '.$old, $tester->getDisplay());
            $this->assertFileExists($old);
            $this->assertDirectoryExists($f->path('cache/prod/'.$identity));
            $this->assertSame(0, $tester->execute(['--install-dir' => $f->path('install')]));
            $this->assertFileDoesNotExist($old);
            $this->assertFileExists($current);
            $this->assertDirectoryDoesNotExist($f->path('cache/prod/'.$identity));
        } finally {
            putenv(false === $previous ? 'HATFIELD_CACHE_DIR' : 'HATFIELD_CACHE_DIR='.$previous);
            $f->close();
        }
    }
}
