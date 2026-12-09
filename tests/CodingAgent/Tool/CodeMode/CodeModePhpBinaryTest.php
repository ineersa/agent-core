<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Tool\CodeMode;

use Ineersa\CodingAgent\Config\AppConfig;
use Ineersa\CodingAgent\Config\CodeModeConfig;
use Ineersa\CodingAgent\Config\LoggingConfig;
use Ineersa\CodingAgent\Config\ToolsConfig;
use Ineersa\CodingAgent\Config\TuiConfig;
use Ineersa\CodingAgent\Runtime\Process\AppExecutableLocator;
use Ineersa\CodingAgent\Runtime\Process\SourceTreeExecutableLocator;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\CodingAgent\Tool\CodeMode\CodeModePhpBinary;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;

final class CodeModePhpBinaryTest extends TestCase
{
    public function testSourceInstallsRunScriptsWithTheirOwnInterpreter(): void
    {
        $php = new CodeModePhpBinary(new SourceTreeExecutableLocator('/app'), new NullLogger());
        $enabled = $this->appConfig(true);

        $this->assertSame(\PHP_BINARY, $php->path());
        $this->assertSame($enabled->tools->codeMode, $php->effectiveConfig($enabled));
        $this->assertFalse($php->unavailableWhileEnabled($enabled));
    }

    public function testFusedBinaryWithoutPhpOnPathKeepsCodeModeOffAndWarns(): void
    {
        $directory = TestDirectoryIsolation::createOsTempDir('code-mode-php');
        $path = getenv('PATH');
        $env = $_ENV;
        $server = $_SERVER;
        try {
            putenv('PATH='.$directory);
            $_ENV['PATH'] = $_SERVER['PATH'] = $directory;
            $logger = new class extends AbstractLogger {
                /** @var list<array{string, string, array<mixed>}> */
                public array $records = [];

                public function log($level, \Stringable|string $message, array $context = []): void
                {
                    $this->records[] = [(string) $level, (string) $message, $context];
                }
            };
            $fused = new class implements AppExecutableLocator {
                public function command(): array
                {
                    return ['/opt/hatfield'];
                }

                public function path(): string
                {
                    return '/opt/hatfield';
                }
            };
            $php = new CodeModePhpBinary($fused, $logger);

            $this->assertNull($php->path());
            $this->assertFalse($php->effectiveConfig($this->appConfig(true))->enabled);
            $this->assertTrue($php->unavailableWhileEnabled($this->appConfig(true)));
            $this->assertSame('warning', $logger->records[0][0]);
            $this->assertSame('code_mode.php_unavailable', $logger->records[0][2]['event_type']);

            // Disabled code mode needs no interpreter and logs nothing.
            $disabled = $this->appConfig(false);
            $this->assertSame($disabled->tools->codeMode, $php->effectiveConfig($disabled));
            $this->assertFalse($php->unavailableWhileEnabled($disabled));
            $this->assertCount(1, $logger->records);
        } finally {
            putenv(false === $path ? 'PATH' : 'PATH='.$path);
            $_ENV = $env;
            $_SERVER = $server;
            TestDirectoryIsolation::removeDirectory($directory);
        }
    }

    private function appConfig(bool $enabled): AppConfig
    {
        return new AppConfig(tui: new TuiConfig(theme: 'default'), logging: new LoggingConfig(), tools: new ToolsConfig(codeMode: new CodeModeConfig($enabled)));
    }
}
