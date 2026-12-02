<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\CLI;

use Ineersa\CodingAgent\Build\InstalledArtifactCache;
use Ineersa\CodingAgent\CLI\InstalledCacheCleanupCommand;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\BufferedOutput;

final class InstalledCacheCleanupCommandTest extends TestCase
{
    public function testCommandReclaimsTheSelectedCacheRoot(): void
    {
        $root = TestDirectoryIsolation::createProjectTempDir('cleanup-command');
        $previous = getenv('HATFIELD_CACHE_DIR');
        try {
            $identity = str_repeat('a', 64).'-'.str_repeat('b', 64);
            mkdir($root.'/prod/'.$identity, 0755, true);
            putenv('HATFIELD_CACHE_DIR='.$root);
            $output = new BufferedOutput();
            $command = new InstalledCacheCleanupCommand(new InstalledArtifactCache());
            $this->assertSame(0, $command($output));
            $this->assertDirectoryDoesNotExist($root.'/prod/'.$identity);
            $this->assertStringContainsString('Unused installed-artifact caches', $output->fetch());
        } finally {
            putenv(false === $previous ? 'HATFIELD_CACHE_DIR' : 'HATFIELD_CACHE_DIR='.$previous);
            TestDirectoryIsolation::removeDirectory($root);
        }
    }
}
