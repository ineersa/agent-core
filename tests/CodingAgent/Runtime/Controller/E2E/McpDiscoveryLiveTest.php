<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Runtime\Controller\E2E;

use Ineersa\CodingAgent\Mcp\Catalog\McpServerCatalogStatusEnum;
use Ineersa\CodingAgent\Mcp\Catalog\McpToolCatalogStoreInterface;
use Ineersa\CodingAgent\Mcp\Client\McpConnectionManagerInterface;
use Ineersa\CodingAgent\Mcp\Handler\McpInitializeSessionHandler;
use Ineersa\CodingAgent\Mcp\Message\McpInitializeSessionCommand;
use Ineersa\CodingAgent\Migrations\StartupDatabaseMigrator;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Tests\Runtime\Controller\E2E\Support\ControllerReplayFixtureKernel;
use Ineersa\CodingAgent\Tests\Support\ExtensionAgentCassetteConnection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Yaml\Yaml;

final class McpDiscoveryLiveTest extends ControllerReplayE2eTestCase
{
    protected function setUp(): void
    {
        $capture = getenv('HATFIELD_PRIVATE_CASSETTE_DIR');
        // Ordinary Castor QA explicitly empties the opt-in capture environment.
        if (false === $capture || '' === $capture) {
            $this->markTestSkipped('Requires castor llm:cassette:record --mcp.');
        }
        parent::setUp();
    }

    #[DataProvider('modes')]
    public function testFixture(string $mode, string $size): void
    {
        $directory = realpath($this->tempDir.'/.hatfield');
        $this->assertSame($this->tempDir.'/.hatfield', $directory);
        $target = $directory.'/mcp.json';
        $this->assertFileDoesNotExist($target);
        $this->assertFalse(is_link($target));
        $audit = $this->tempDir.'/reverse.jsonl';
        $this->assertFileDoesNotExist($audit);
        $this->assertFalse(is_link($audit));
        file_put_contents($target, json_encode(['mcpServers' => ['fixture' => [
            'command' => \PHP_BINARY,
            'args' => [\dirname(__DIR__, 3).'/Mcp/Fixtures/stdio-echo-server.php', $size],
            'env' => ['MCP_FIXTURE_REVERSE_AUDIT' => $audit],
            'discovery' => $mode,
        ]]], \JSON_THROW_ON_ERROR));
        // Seed synchronously through the test container; no timed kernel-boot subprocess.
        $this->runId = ControllerReplayFixtureKernel::withContainer($this->tempDir, $this->tempDir.'/app_test-replay-'.$this->sessionId.'.sqlite', static function (ContainerInterface $container): string {
            ($container->get(StartupDatabaseMigrator::class))();
            $sessions = $container->get(HatfieldSessionStore::class);
            $runId = $sessions->createSession('bootstrap fixture');
            $sessions->updateMetadata($runId, ['model' => 'llama_cpp/flash']);
            try {
                ($container->get(McpInitializeSessionHandler::class))(new McpInitializeSessionCommand($runId));
                $server = $container->get(McpToolCatalogStoreInterface::class)->read($runId)?->servers['fixture'] ?? null;
                if (McpServerCatalogStatusEnum::CONNECTED !== $server?->status || !\in_array('fixture_reverse', array_column($server->tools, 'hatfieldName'), true)) {
                    throw new \RuntimeException('The isolated session did not publish the real MCP fixture catalog: '.($server?->errorMessage ?? 'missing catalog or reverse tool'));
                }
            } finally {
                $container->get(McpConnectionManagerInterface::class)->disconnectAll($runId);
            }

            return $runId;
        });
        $this->spawnController();
        $this->waitForEvent('runtime.ready', $this->controllerReadyTimeout());
        $this->writeCommand(['v' => 1, 'id' => 'mcp-start', 'type' => 'start_run', 'runId' => $this->runId,
            'payload' => ['prompt' => 'Use the fixture MCP server to reverse the string paperclip. Report the exact tool result; do not compute it yourself.']]);
        // Only this opt-in test exercises live model latency plus controller/MCP/PHP
        // subprocesses. The 20-second timeout is a safety cap; terminal events synchronize it.
        $events = $this->collectEventsUntil('run.completed', 20);
        $this->stopProcess();
        $path = $this->tempDir.'/mcp-provider.json';
        $this->assertFileExists($path, $this->collectDiagnostics($events));
        $record = json_decode((string) file_get_contents($path), true, flags: \JSON_THROW_ON_ERROR);
        $proof = [];
        $toolMessages = 0;
        $matchingPaths = [];
        $helpers = [];
        foreach ($record['interactions'] as $exchange) {
            $body = $exchange['request']['body'];
            $request = json_decode($body, true, flags: \JSON_THROW_ON_ERROR);
            $tools = array_column(array_column($request['tools'] ?? [], 'function'), 'name');
            $context = str_contains($body, 'fixture: use describeServer()');
            foreach ($request['messages'] as $message) {
                if ('system' === $message['role']) {
                    $this->assertStringNotContainsString('fixture: use describeServer()', json_encode($message['content'], \JSON_THROW_ON_ERROR));
                }
            }
            $toolMessages = max($toolMessages, \count(array_filter($request['messages'], static fn (array $message): bool => 'tool' === $message['role'])));
            $calls = [];
            foreach ($request['messages'] as $message) {
                foreach ($message['tool_calls'] ?? [] as $call) {
                    $calls[$call['id']] = $call['function']['name'];
                    if ('code_mode' === $call['function']['name']) {
                        foreach (['searchTools', 'describeTool', 'describeServer'] as $helper) {
                            if (preg_match('/\\b'.$helper.'\\s*\\(/', $call['function']['arguments'])) {
                                $helpers[$helper] = true;
                            }
                        }
                    }
                }
                if ('tool' === $message['role']) {
                    $path = $calls[$message['tool_call_id']] ?? null;
                    if (\in_array($path, ['fixture_reverse', 'code_mode'], true) && str_contains(json_encode($message['content'], \JSON_THROW_ON_ERROR), 'pilcrepap')) {
                        $matchingPaths[$path] = true;
                    }
                }
            }
            $proof[] = ['bytes' => \strlen($body), 'fixture_reverse' => \in_array('fixture_reverse', $tools, true), 'code_mode' => \in_array('code_mode', $tools, true), 'discovery_context' => $context, 'fixture_declarations' => \count(array_filter($tools, static fn (string $name): bool => str_starts_with($name, 'fixture_'))), 'status' => $exchange['response']['status']];
        }
        $fixtureCalls = is_file($audit) ? file($audit, \FILE_IGNORE_NEW_LINES | \FILE_SKIP_EMPTY_LINES) : [];
        $exactFixtureCall = \in_array('{"input":"paperclip","result":"pilcrepap"}', $fixtureCalls, true);
        $assistant = $this->indexByType($events)['assistant.message_completed'] ?? [];
        $final = trim((string) ($assistant[array_key_last($assistant)]['payload']['text'] ?? ''));
        $completed = array_any($events, fn (array $event): bool => 'run.completed' === $event['type'] && $this->runId === $event['runId']);
        $success = $completed && $exactFixtureCall && [] !== $matchingPaths && str_contains($final, 'pilcrepap');
        $report = ['mode' => $mode, 'size' => $size, 'success' => $success, 'run_completed' => $completed, 'exact_fixture_call' => $exactFixtureCall, 'matching_tool_result_paths' => array_keys($matchingPaths), 'final_contains_result' => str_contains($final, 'pilcrepap'), 'provider_visible_tool_result_messages' => $toolMessages, 'metadata_helpers_in_submitted_scripts' => array_keys($helpers), 'requests' => $proof];
        $capture = (string) getenv('HATFIELD_PRIVATE_CASSETTE_DIR');
        file_put_contents($capture.'/mcp-'.$size.'-'.$mode.'.json', json_encode($report, \JSON_PRETTY_PRINT | \JSON_THROW_ON_ERROR));
        $this->assertTrue($success, 'Expected the fixture to execute reverse(paperclip), return pilcrepap in a correlated tool result, and the final answer to report it.');
        $this->assertGreaterThanOrEqual(2, \count($proof));
        foreach ($proof as $request) {
            $this->assertSame('direct' === $mode, $request['fixture_reverse']);
            $this->assertSame('direct' === $mode ? ('large' === $size ? 26 : 2) : 0, $request['fixture_declarations']);
            $this->assertSame('codemode' === $mode, $request['discovery_context']);
        }
    }

    public static function modes(): iterable
    {
        yield 'small direct' => ['direct', 'small'];
        yield 'small codemode' => ['codemode', 'small'];
        yield 'large direct' => ['direct', 'large'];
        yield 'large codemode' => ['codemode', 'large'];
    }

    protected function tempDirPrefix(): string
    {
        return 'test-mcp-live';
    }

    protected function tempDirPermissions(): int
    {
        return 0o700;
    }

    protected function extraSettingsYaml(): string
    {
        $dir = (string) getenv('HATFIELD_PRIVATE_CASSETTE_DIR');
        $connection = Yaml::parseFile($dir.'/connection.yaml');

        return Yaml::dump(['ai' => ['default_model' => 'llama_cpp/flash', 'providers' => ['llama_cpp' => ExtensionAgentCassetteConnection::scenarioProvider($connection)]], 'tools' => ['code_mode' => ['enabled' => true]]]);
    }

    protected function replayExtraEnv(): array
    {
        return ['HATFIELD_TEST_MCP_CAPTURE' => $this->tempDir.'/mcp-provider.json', 'DD_TRACE_ENABLED' => '0'];
    }
}
