<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Tool\Cli;

use Ineersa\CodingAgent\Config\CodeModeConfig;
use Ineersa\CodingAgent\Runtime\Process\AppExecutableLocator;
use Ineersa\CodingAgent\Runtime\Process\RuntimeProcessConfig;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\CodingAgent\Tool\Cli\HatfieldCliCommand;
use Ineersa\CodingAgent\Tool\ToolFilterRuntimeConfig;
use Ineersa\SqliteQueue\Messenger\TransportFactory;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;

final class HatfieldCliCommandTest extends TestCase
{
    private string $tmpDir;

    private string|false $path;

    protected function setUp(): void
    {
        $this->tmpDir = TestDirectoryIsolation::createOsTempDir('hatfield-cli-command', 0o700);
        $this->path = getenv('PATH');
    }

    protected function tearDown(): void
    {
        putenv(false === $this->path ? 'PATH' : 'PATH='.$this->path);
        TestDirectoryIsolation::removeDirectory($this->tmpDir);
    }

    /** A process launched without PATH keeps the shell's default search: the shim alone would hide every command. */
    public function testTheShimGoesFirstOnPathAndAMissingPathStaysMissing(): void
    {
        $command = $this->command();

        putenv('PATH=/usr/bin:/bin');
        $environment = $command->ownerEnvironment('run-1', '[1,"step","call"]');
        $this->assertSame($this->tmpDir.'/bin:/usr/bin:/bin', $environment['PATH']);
        $this->assertSame($this->tmpDir.'/bin/hatfield', $environment[HatfieldCliCommand::ENV_SHIM]);
        $this->assertFileExists($environment[HatfieldCliCommand::ENV_SHIM]);

        putenv('PATH');
        $environment = $command->ownerEnvironment('run-1', '[1,"step","call"]');
        $this->assertArrayNotHasKey('PATH', $environment);
        $this->assertSame($this->tmpDir.'/bin/hatfield', $environment[HatfieldCliCommand::ENV_SHIM]);
    }

    private function command(): HatfieldCliCommand
    {
        $locator = $this->createStub(AppExecutableLocator::class);
        $locator->method('command')->willReturn([\PHP_BINARY, 'bin/console']);

        return new HatfieldCliCommand(
            new TransportFactory(),
            new PhpSerializer(),
            new ToolFilterRuntimeConfig(new CodeModeConfig(enabled: false)),
            new RuntimeProcessConfig($locator, $this->tmpDir),
            new NullLogger(),
            $this->tmpDir.'/broker.sock',
        );
    }
}
