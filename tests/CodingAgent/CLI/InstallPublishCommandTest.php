<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\CLI;

use Ineersa\CodingAgent\Build\InstalledArtifactCache;
use Ineersa\CodingAgent\CLI\InstallPublishCommand;
use Ineersa\CodingAgent\Tests\Support\InstalledArtifactFixture;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

final class InstallPublishCommandTest extends TestCase
{
    public function testCommandPublishesWithActualOptionBinding(): void
    {
        $f = new InstalledArtifactFixture();
        try {
            $source = $f->executable('source', 'executable');
            $app = new Application();
            $app->addCommand(new InstallPublishCommand(new InstalledArtifactCache()));
            $tester = new CommandTester($app->find('install:publish'));
            $this->assertSame(0, $tester->execute(['--source' => $source, '--install-dir' => $f->path('install')]));
            $this->assertTrue(is_link($f->path('install/hatfield')));
            $this->assertSame(file_get_contents($source), file_get_contents($f->path('install/hatfield')));
            $this->assertStringContainsString('Published ', $tester->getDisplay());
        } finally {
            $f->close();
        }
    }
}
