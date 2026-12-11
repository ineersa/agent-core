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

/**
 * Opt-in live comparison of the two tool surfaces with a real model and a real stdio MCP fixture: on `cli` the
 * model reaches the fixture through `hatfield mcp` in bash, on `direct` it calls the fixture's declared tool.
 */
final class McpToolSurfaceLiveTest extends ControllerReplayE2eTestCase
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

    #[DataProvider('surfaces')]
    public function testFixture(string $surface): void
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
            'args' => [\dirname(__DIR__, 3).'/Mcp/Fixtures/stdio-echo-server.php', 'small'],
            'env' => ['MCP_FIXTURE_REVERSE_AUDIT' => $audit],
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
        // subprocesses. The timeout is a safety cap; terminal events synchronize it.
        $events = $this->collectEventsUntil('run.completed', 40);
        $this->stopProcess();
        $path = $this->tempDir.'/mcp-provider.json';
        $this->assertFileExists($path, $this->collectDiagnostics($events));
        $record = json_decode((string) file_get_contents($path), true, flags: \JSON_THROW_ON_ERROR);
        $proof = [];
        $firstSystemPrompt = null;
        $matchingPaths = [];
        $commands = [];
        foreach ($record['interactions'] as $exchange) {
            $body = $exchange['request']['body'];
            $request = json_decode($body, true, flags: \JSON_THROW_ON_ERROR);
            $tools = array_column(array_column($request['tools'] ?? [], 'function'), 'name');
            // The decoded prompt: the raw body escapes `<` in strings.
            $prompt = json_encode($request['messages'], \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR);
            $calls = [];
            foreach ($request['messages'] as $message) {
                foreach ($message['tool_calls'] ?? [] as $call) {
                    $calls[$call['id']] = $call['function']['name'];
                    if ('bash' === $call['function']['name']) {
                        $commands[$call['id']] = (string) (json_decode($call['function']['arguments'], true)['command'] ?? '');
                    }
                }
                if ('tool' === $message['role'] && str_contains(json_encode($message['content'], \JSON_THROW_ON_ERROR), 'pilcrepap')) {
                    $matchingPaths[$calls[$message['tool_call_id']] ?? 'unknown'] = true;
                }
            }
            // The run's own sections are in the system prompt, nowhere else.
            $system = json_encode($request['messages'][0], \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR);
            $firstSystemPrompt ??= $request['messages'][0]['content'] ?? null;
            $proof[] = [
                'bytes' => \strlen($body),
                'tools' => $tools,
                'fixture_declarations' => \count(array_filter($tools, static fn (string $name): bool => str_starts_with($name, 'fixture_'))),
                'system_role' => 'system' === $request['messages'][0]['role'],
                'mcp_servers_context' => str_contains($system, '<mcp_servers>') && str_contains($system, 'bash:\nfixture\n</mcp_servers>'),
                'hatfield_cli_section' => str_contains($system, '<hatfield_cli>') && str_contains($system, '`hatfield` in bash'),
                'scratch_directory' => str_contains($system, '<scratch_directory>'),
                'sections_outside_system' => substr_count($prompt, '<mcp_servers>') + substr_count($prompt, '<hatfield_cli>') + substr_count($prompt, '<scratch_directory>') - substr_count($system, '<mcp_servers>') - substr_count($system, '<hatfield_cli>') - substr_count($system, '<scratch_directory>'),
                'file_tools' => array_values(array_intersect(['read', 'write', 'edit'], $tools)),
                'status' => $exchange['response']['status'],
            ];
        }
        $fixtureCalls = is_file($audit) ? file($audit, \FILE_IGNORE_NEW_LINES | \FILE_SKIP_EMPTY_LINES) : [];
        $exactFixtureCall = \in_array('{"input":"paperclip","result":"pilcrepap"}', $fixtureCalls, true);
        $assistant = $this->indexByType($events)['assistant.message_completed'] ?? [];
        $final = trim((string) ($assistant[array_key_last($assistant)]['payload']['text'] ?? ''));
        $completed = array_any($events, fn (array $event): bool => 'run.completed' === $event['type'] && $this->runId === $event['runId']);
        $expectedPath = 'cli' === $surface ? 'bash' : 'fixture_reverse';
        $success = $completed && $exactFixtureCall && isset($matchingPaths[$expectedPath]) && str_contains($final, 'pilcrepap');
        $report = ['surface' => $surface, 'first_system_prompt' => $firstSystemPrompt, 'success' => $success, 'run_completed' => $completed, 'exact_fixture_call' => $exactFixtureCall, 'matching_tool_result_paths' => array_keys($matchingPaths), 'bash_commands' => array_values($commands), 'final_contains_result' => str_contains($final, 'pilcrepap'), 'requests' => $proof];
        $capture = (string) getenv('HATFIELD_PRIVATE_CASSETTE_DIR');
        file_put_contents($capture.'/mcp-'.$surface.'.json', json_encode($report, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR));
        $this->assertTrue($success, 'Expected the fixture to execute reverse(paperclip), return pilcrepap in a correlated '.$expectedPath.' result, and the final answer to report it.');
        $this->assertGreaterThanOrEqual(2, \count($proof));
        foreach ($proof as $request) {
            // cli: no MCP schema, the server listed for `hatfield mcp`; direct: the fixture's two tools declared, no listing.
            $this->assertSame('cli' === $surface ? 0 : 2, $request['fixture_declarations']);
            $this->assertTrue($request['system_role']);
            $this->assertSame('cli' === $surface, $request['mcp_servers_context']);
            $this->assertSame('cli' === $surface, $request['hatfield_cli_section']);
            $this->assertTrue($request['scratch_directory']);
            $this->assertSame(0, $request['sections_outside_system']);
            $this->assertSame('cli' === $surface ? [] : ['read', 'write', 'edit'], $request['file_tools']);
            $this->assertContains('bash', $request['tools']);
            $this->assertNotContains('code_mode', $request['tools']);
        }
        if ('cli' === $surface) {
            $this->assertNotEmpty(array_filter($commands, static fn (string $command): bool => str_contains($command, 'hatfield mcp')));
        }
    }

    public static function surfaces(): iterable
    {
        yield 'cli' => ['cli'];
        yield 'direct' => ['direct'];
    }

    /** The cli surface reaches MCP through bash, which the base class excludes. */
    protected function controllerExtraArgs(): array
    {
        return [];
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

        return Yaml::dump(['ai' => ['default_model' => 'llama_cpp/flash', 'providers' => ['llama_cpp' => ExtensionAgentCassetteConnection::scenarioProvider($connection)]], 'tools' => ['surface' => $this->providedData()[0]]]);
    }

    protected function replayExtraEnv(): array
    {
        // PATH lets the cli surface's bash run `hatfield`.
        return ['HATFIELD_TEST_MCP_CAPTURE' => $this->tempDir.'/mcp-provider.json', 'DD_TRACE_ENABLED' => '0', 'PATH' => (string) getenv('PATH')];
    }
}
