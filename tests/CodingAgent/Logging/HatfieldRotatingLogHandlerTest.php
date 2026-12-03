<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Logging;

use Ineersa\CodingAgent\Config\LoggingConfig;
use Ineersa\CodingAgent\Logging\HatfieldRotatingLogHandler;
use Ineersa\CodingAgent\Tests\Support\InstalledArtifactFixture;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;

final class HatfieldRotatingLogHandlerTest extends TestCase
{
    public function testLogDirectoryCreationHas0755CeilingWithoutChangingExistingModes(): void
    {
        $fixture = new InstalledArtifactFixture();
        $previousUmask = umask(0000);
        try {
            $existing = $fixture->directory('existing');
            chmod($existing, 0700);
            $path = $fixture->path('existing/new/logs');
            $handler = new HatfieldRotatingLogHandler(new LoggingConfig($path));
            $logger = new Logger('fixture', [$handler]);
            $logger->warning('fixture diagnostic');
            $handler->close();
            $this->assertSame(0755, fileperms($path) & 0777);
            $this->assertSame(0755, fileperms(\dirname($path)) & 0777);
            $this->assertSame(0700, fileperms($existing) & 0777);
        } finally {
            umask($previousUmask);
            $fixture->close();
        }
    }
}
