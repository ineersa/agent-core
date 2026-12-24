<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Runtime\Process;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\ChildInvocationBackgroundService;
use Ineersa\CodingAgent\Extension\Session\ExtensionSessionEventPublisher;
use Ineersa\CodingAgent\PromptTemplate\PromptTemplatesRuntimeConfig;
use Ineersa\CodingAgent\Runtime\BackgroundWorkSnapshotProvider;
use Ineersa\CodingAgent\Runtime\Contract\StartRunRequest;
use Ineersa\CodingAgent\Runtime\Contract\UserCommand;
use Ineersa\CodingAgent\Runtime\Contract\UserCommandTypeEnum;
use Ineersa\CodingAgent\Runtime\Process\AppExecutableLocator;
use Ineersa\CodingAgent\Runtime\Process\JsonlProcessAgentSessionClient;
use Ineersa\CodingAgent\Runtime\Process\RuntimeProcessConfig;
use Ineersa\CodingAgent\Tests\Support\ExplicitSessionStoreFactory;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\CodingAgent\Tests\Support\UnusedBackgroundProcessManagerFactory;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use Ineersa\CodingAgent\Tool\ToolFilterRuntimeConfig;

/**
 * @covers \Ineersa\CodingAgent\Runtime\Process\JsonlProcessAgentSessionClient::send
 */
final class JsonlProcessShellStandalonePayloadTest extends IsolatedKernelTestCase
{
    private string $tmpDir;
    private string $fakeScript;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmpDir = TestDirectoryIsolation::createProjectTempDir('jsonl-shell');
        $this->fakeScript = $this->tmpDir.'/controller.php';

        file_put_contents($this->fakeScript, <<<'PHP'
<?php
$dumpFile = null;
foreach ($argv as $i => $arg) {
    if (0 === $i) {
        continue;
    }
    if (str_starts_with($arg, '--commands-dump=')) {
        $dumpFile = substr($arg, strlen('--commands-dump='));
    }
}
if (null === $dumpFile) {
    fwrite(STDERR, "missing --commands-dump\n");
    exit(1);
}

fwrite(STDOUT, json_encode(['type' => 'runtime.ready', 'runId' => '', 'seq' => 0, 'payload' => ['version' => '1.0']]) . "\n");
fflush(STDOUT);

$writeDump = static function (string $path, array $data): void {
    $tmp = $path.'.tmp.'.getmypid();
    file_put_contents($tmp, json_encode($data));
    rename($tmp, $path);
};

$commands = [];
while (($line = fgets(STDIN)) !== false) {
    $line = trim($line);
    if ('' === $line) {
        continue;
    }
    $commands[] = json_decode($line, true);
    $cmd = end($commands);
    if (!is_array($cmd)) {
        continue;
    }
    if ('start_run' === ($cmd['type'] ?? '')) {
        fwrite(STDOUT, json_encode(['type' => 'run.started', 'runId' => $cmd['runId'] ?? 'run', 'seq' => 1, 'payload' => ['status' => 'running']]) . "\n");
        fflush(STDOUT);
    }
    if ('shell_command' === ($cmd['type'] ?? '')) {
        $writeDump($dumpFile, $commands);
        exit(0);
    }
}
$writeDump($dumpFile, $commands);
exit(0);
PHP);
        chmod($this->fakeScript, 0o755);
    }

    protected function tearDown(): void
    {
        TestDirectoryIsolation::removeDirectory($this->tmpDir);
        parent::tearDown();
    }

    public function testWirePayloadsForShellAndMcpRefresh(): void
    {
        $commandsFile = $this->tmpDir.'/commands.json';
        $dumpFlag = '--commands-dump='.$commandsFile;

        $runtimeConfig = new RuntimeProcessConfig(
            executableLocator: new class($this->fakeScript, $dumpFlag) implements AppExecutableLocator {
                public function __construct(
                    private string $fakeScript,
                    private string $dumpFlag,
                ) {
                }

                public function command(): array
                {
                    return [\PHP_BINARY, $this->fakeScript, $this->dumpFlag];
                }

                public function path(): string
                {
                    return $this->fakeScript;
                }
            },
            runtimeCwd: $this->tmpDir,
        );

        $client = new JsonlProcessAgentSessionClient(
            backgroundProcesses: UnusedBackgroundProcessManagerFactory::create(
                $this->createStub(EntityManagerInterface::class),
                $this->createStub(ManagerRegistry::class),
            ),
            runtimeConfig: $runtimeConfig,
            promptTemplatesConfig: new PromptTemplatesRuntimeConfig(),
            toolFilterConfig: new ToolFilterRuntimeConfig(),
            logger: new TestLogger(),
            sessionStore: ExplicitSessionStoreFactory::create($this->createStub(EntityManagerInterface::class), $this->tmpDir),
            childBackground: self::getContainer()->get(ChildInvocationBackgroundService::class),
            backgroundWork: self::getContainer()->get(BackgroundWorkSnapshotProvider::class),
            extensionEvents: self::getContainer()->get(ExtensionSessionEventPublisher::class),
        );

        $runId = 'run-shell-'.bin2hex(random_bytes(4));
        $client->start(new StartRunRequest(
            prompt: 'hello',
            runId: $runId,
        ));

        $client->refreshMcpCatalog($runId, 'browser');
        $client->refreshMcpCatalog($runId);
        $client->send($runId, new UserCommand(
            type: UserCommandTypeEnum::ShellCommand,
            text: '!ls -1',
        ));

        // Fake controller writes the commands dump before exiting after the
        // shell_command line.
        $process = (new \ReflectionProperty($client, 'process'))->getValue($client);
        $this->assertIsResource($process);
        $status = proc_get_status($process);
        if ($status['running']) {
            // The controller writes no errors, so its stderr becomes readable when it ends.
            $stderr = (new \ReflectionProperty($client, 'pipes'))->getValue($client)[2];
            $read = [$stderr];
            $write = $except = null;
            $this->assertSame(1, stream_select($read, $write, $except, 1), 'The controller is still running');
            $this->assertSame('', stream_get_contents($stderr));
            $this->assertTrue(pcntl_waitid(\P_PID, $status['pid'], $info, \WEXITED | \WNOWAIT));
        }
        $this->assertFileExists($commandsFile, 'commands dump must exist after shell_command send');
        $commands = json_decode((string) file_get_contents($commandsFile), true);
        $this->assertIsArray($commands);

        $refresh = array_values(array_filter($commands, static fn (array $command): bool => 'mcp_refresh' === $command['type']));
        $this->assertSame([['serverName' => 'browser'], []], array_column($refresh, 'payload'));
        $shell = null;
        foreach ($commands as $command) {
            if (\is_array($command) && 'shell_command' === ($command['type'] ?? '')) {
                $shell = $command;
                break;
            }
        }

        $this->assertNotNull($shell, 'shell_command JSONL line must be written');
        $this->assertSame('!ls -1', $shell['payload']['text'] ?? null);
        $this->assertArrayNotHasKey('standalone', $shell['payload'] ?? []);
    }
}
