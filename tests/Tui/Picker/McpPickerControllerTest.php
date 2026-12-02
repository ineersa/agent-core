<?php

declare(strict_types=1);

namespace Ineersa\Tui\Tests\Picker;

use Ineersa\CodingAgent\Config\SettingsPathResolver;
use Ineersa\CodingAgent\Mcp\Auth\McpCredentialStorage;
use Ineersa\CodingAgent\Mcp\Catalog\McpServerCatalogEntryDTO;
use Ineersa\CodingAgent\Mcp\Catalog\McpServerCatalogStatusEnum;
use Ineersa\CodingAgent\Mcp\Catalog\McpToolCatalogDTO;
use Ineersa\CodingAgent\Mcp\Catalog\SessionFileMcpToolCatalogStore;
use Ineersa\CodingAgent\Runtime\Contract\AgentSessionClient;
use Ineersa\CodingAgent\Runtime\Process\AppExecutableLocator;
use Ineersa\CodingAgent\Runtime\Process\RuntimeProcessConfig;
use Ineersa\CodingAgent\Tests\Support\Mcp\TestMcpConfigLoaderFactory;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\CodingAgent\Tests\Support\TestProcessRuntime;
use Ineersa\Tui\Command\McpReconnectAction;
use Ineersa\Tui\CompactHeader\McpStatusSnapshotProvider;
use Ineersa\Tui\Picker\McpAuthProcess;
use Ineersa\Tui\Picker\McpCredentialActions;
use Ineersa\Tui\Picker\McpPickerController;
use Ineersa\Tui\Runtime\RunActivityStateEnum;
use Ineersa\Tui\Runtime\TuiSessionState;
use Ineersa\Tui\Tests\Support\VirtualTuiHarness;
use Mcp\Client\Auth\ClientRegistration;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

#[CoversClass(McpPickerController::class)]
final class McpPickerControllerTest extends TestCase
{
    private string $projectRoot;
    private string $homeDir;

    private ClockInterface $originalClock;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalClock = Clock::get();
        $this->projectRoot = TestDirectoryIsolation::createProjectTempDir('mcp-cmd');
        $this->homeDir = TestDirectoryIsolation::createOsTempDir('mcp-cmd-home');
        TestDirectoryIsolation::createHatfieldTree($this->projectRoot, withSessions: true);
        TestDirectoryIsolation::ensureDirectory($this->homeDir.'/.hatfield');
    }

    protected function tearDown(): void
    {
        Clock::set($this->originalClock);
        TestDirectoryIsolation::removeDirectory($this->projectRoot);
        TestDirectoryIsolation::removeDirectory($this->homeDir);
        parent::tearDown();
    }

    public function testSnapshotRefreshesSameGenerationOnThrottleWhilePreservingDetail(): void
    {
        $name = "broken\x1b[31m";
        $this->writeMcpJson([$name => ['url' => 'https://example.test'], 'pending' => ['url' => 'https://example.test']]);
        $store = new SessionFileMcpToolCatalogStore($this->projectRoot);
        $store->write('run', McpToolCatalogDTO::empty('run', 2));
        $harness = new VirtualTuiHarness(sessionId: 'run');
        $harness->startInputLoop();
        $clock = new MockClock();
        Clock::set($clock);
        $state = new TuiSessionState('run');
        $provider = $this->provider($store);
        $client = $this->createMock(AgentSessionClient::class);
        $client->expects($this->once())->method('refreshMcpCatalog')->with('run', $name);
        $reconnect = new McpReconnectAction($provider, $client, $state, new NullLogger());
        $picker = new McpPickerController($harness->tui(), $harness->screen(), $state, $provider, $reconnect, new McpCredentialActions(TestMcpConfigLoaderFactory::create(new SettingsPathResolver($this->projectRoot, $this->homeDir), $this->projectRoot), new McpCredentialStorage(new SettingsPathResolver($this->projectRoot, $this->homeDir), new Filesystem())), new McpAuthProcess(TestProcessRuntime::source()));
        $picker->open();
        $this->assertStringContainsString('MCP catalog invalidated', $harness->plainScreenText());
        $store->write('run', new McpToolCatalogDTO(generation: 2, servers: [$name => new McpServerCatalogEntryDTO($name, 'stdio', McpServerCatalogStatusEnum::FAILED, errorMessage: "oops\x1b[31m")]));
        $picker->open();
        $harness->sendInput("\r");
        $this->assertStringNotContainsString('oops', $harness->plainScreenText());
        $harness->sendInput("\r");
        $this->assertStringContainsString('Sent reconnect request', $harness->plainScreenText());
        $clock->sleep(2.5);
        $picker->tick();
        $this->assertStringContainsString('Error: oops[31m', $harness->plainScreenText());
        $this->assertStringNotContainsString('Sent reconnect request', $harness->plainScreenText());
        $harness->sendInput("\x1b");
        $harness->sendInput("\x1b");
        $this->writeMcpJson([]);
        $picker->open();
        $this->assertStringContainsString('No MCP servers configured (see docs/mcp.md)', $harness->plainScreenText());
        $harness->stopInputLoop();
    }

    public function testRegistrationOnlyCredentialsCanBeClearedButNotDuringActiveRun(): void
    {
        $name = 'Provider "A"';
        $this->writeMcpJson([$name => ['url' => 'https://example.test']]);
        $store = new SessionFileMcpToolCatalogStore($this->projectRoot);
        $state = new TuiSessionState('run');
        $harness = new VirtualTuiHarness(sessionId: 'run');
        $harness->startInputLoop();
        $client = $this->createMock(AgentSessionClient::class);
        $client->expects($this->once())->method('refreshMcpCatalog')->with('run', $name);
        $paths = new SettingsPathResolver($this->projectRoot, $this->homeDir);
        $loader = TestMcpConfigLoaderFactory::create($paths, $this->projectRoot);
        $storage = new McpCredentialStorage($paths, new Filesystem());
        $definition = $loader->load()->servers[$name];
        $storage->forServer($definition)->saveClientRegistration('https://example.test', new ClientRegistration('fixture-client'));
        $provider = $this->provider($store);
        $picker = new McpPickerController($harness->tui(), $harness->screen(), $state, $provider, new McpReconnectAction($provider, $client, $state, new NullLogger()), new McpCredentialActions($loader, $storage), new McpAuthProcess(TestProcessRuntime::source()));
        $picker->open();
        $harness->sendInput("\r");
        $this->assertStringContainsString('Re-authenticate', $harness->plainScreenText());
        $this->assertStringContainsString('Clear credentials', $harness->plainScreenText());
        $state->activity = RunActivityStateEnum::Running;
        $this->assertStringContainsString('while a run is active', $picker->authenticate($name) ?? '');
        $this->assertStringContainsString('while a run is active', $picker->clearCredentials($name));
        $this->assertTrue($storage->exists($definition));
        $state->activity = RunActivityStateEnum::Idle;
        $harness->sendInput("\x1b[B\x1b[B\r");
        $this->assertFalse($storage->exists($definition));
        $this->assertStringContainsString('Sent reconnect request', $harness->plainScreenText());
        $this->assertStringNotContainsString('Clear credentials', $harness->plainScreenText());
        $harness->stopInputLoop();
    }

    #[TestWith(['escape'])]
    #[TestWith(['session cleanup'])]
    #[TestWith(['success'])]
    #[TestWith(['failure'])]
    public function testPendingOverlayUsesTransientUrlAndHandlesChildTermination(string $outcome): void
    {
        if (\function_exists('posix_geteuid') && 0 === posix_geteuid()) {
            $this->markTestSkipped('The cancellable child is not started as root.');
        }
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertIsResource($socket);
        $endpoint = stream_socket_get_name($socket, false);
        $this->assertIsString($endpoint);
        $url = 'https://example.test/login?state=transient-fixture';
        // The socket handshake occurs only after the URL has reached the stdout pipe.
        // Blocking on the socket keeps the child pending without timing assumptions.
        $script = '$socket = stream_socket_client($argv[1]);'
            .'if (false !== getenv("HATFIELD_SESSION_ID")) {fwrite($socket, "tagged\\n"); exit(1);}'
            .'echo $argv[2], PHP_EOL; fwrite($socket, "ready\\n");'
            .'stream_set_timeout($socket, 3); $mode = trim((string) fgets($socket));'
            .'if ($mode === "success") {echo json_encode(["type" => "result", "success" => true, "message" => "Authenticated MCP server: browser"]), PHP_EOL; exit(0);}'
            .'if ($mode === "failure") {echo json_encode(["type" => "result", "success" => false, "message" => "Provider refused consent: code=fixture-secret"]), PHP_EOL; exit(1);}';
        $locator = $this->createStub(AppExecutableLocator::class);
        $locator->method('command')->willReturn([\PHP_BINARY, '-r', $script, '--', 'tcp://'.$endpoint, json_encode(['type' => 'authorization_url', 'url' => $url], \JSON_THROW_ON_ERROR)]);
        $process = new McpAuthProcess(new RuntimeProcessConfig($locator, $this->projectRoot));
        $this->writeMcpJson(['browser' => ['url' => 'https://example.test']]);
        $store = new SessionFileMcpToolCatalogStore($this->projectRoot);
        $store->write('run', new McpToolCatalogDTO(generation: 1, servers: ['browser' => new McpServerCatalogEntryDTO('browser', 'http', McpServerCatalogStatusEnum::NEEDS_AUTH)]));
        $state = new TuiSessionState('run');
        $provider = $this->provider($store);
        $client = $this->createMock(AgentSessionClient::class);
        if ('success' === $outcome) {
            $client->expects($this->once())->method('refreshMcpCatalog')->with('run', 'browser');
        } else {
            $client->expects($this->never())->method('refreshMcpCatalog');
        }
        $paths = new SettingsPathResolver($this->projectRoot, $this->homeDir);
        $credentials = new McpCredentialActions(TestMcpConfigLoaderFactory::create($paths, $this->projectRoot), new McpCredentialStorage($paths, new Filesystem()));
        $harness = new VirtualTuiHarness(sessionId: 'run');
        $harness->startInputLoop();
        $picker = new McpPickerController($harness->tui(), $harness->screen(), $state, $provider, new McpReconnectAction($provider, $client, $state, new NullLogger()), $credentials, $process);
        try {
            $picker->open();
            $harness->sendInput("\r");
            $this->assertStringContainsString('Authenticate', $harness->plainScreenText());
            $this->assertStringNotContainsString('Clear credentials', $harness->plainScreenText());
            $harness->sendInput("\x1b[B\r");
            $peer = stream_socket_accept($socket, 2);
            $this->assertIsResource($peer);
            try {
                stream_set_timeout($peer, 2);
                $this->assertSame("ready\n", fgets($peer));
                $this->assertSame('MCP authentication is already pending.', $picker->authenticate('browser'));
                $picker->tick();
                $this->assertStringContainsString('If the browser did not open, visit: '.$url, $harness->plainScreenText());
                if ('escape' === $outcome) {
                    $harness->sendInput("\x1b");
                    $this->assertStringContainsString('MCP authentication cancelled', $harness->plainScreenText());
                } elseif ('session cleanup' === $outcome) {
                    $picker->close();
                    $this->assertStringNotContainsString('Authenticating MCP server', $harness->plainScreenText());
                } else {
                    fwrite($peer, $outcome."\n");
                    // Wait for the exact owned child to exit without polling the TUI on a timer.
                    // Keep this synchronization in the test, not in the tick path.
                    $child = new \ReflectionProperty(McpAuthProcess::class, 'child')->getValue($process);
                    $this->assertInstanceOf(Process::class, $child);
                    $child->setTimeout(3);
                    $this->assertSame('success' === $outcome ? 0 : 1, $child->wait());
                    $picker->tick();
                    $text = $harness->plainScreenText();
                    if ('success' === $outcome) {
                        $this->assertStringContainsString('Authenticated MCP server: browser', $text);
                        $this->assertStringContainsString('Sent reconnect request', $text);
                    } else {
                        $this->assertStringContainsString('Provider refused consent: code=<redacted>', $text);
                        $this->assertStringNotContainsString('fixture-secret', $text);
                    }
                    $this->assertStringContainsString('Needs authentication', $text);
                }
                $this->assertStringNotContainsString($url, $harness->plainScreenText());
                $this->assertSame('', fread($peer, 1));
                $this->assertTrue(feof($peer));
            } finally {
                fclose($peer);
            }
        } finally {
            $picker->close();
            $harness->stopInputLoop();
            fclose($socket);
        }
    }

    /**
     * @param array<string, array<string, mixed>> $servers
     */
    private function writeMcpJson(array $servers): void
    {
        $payload = ['mcpServers' => []];
        foreach ($servers as $name => $fields) {
            $payload['mcpServers'][$name] = array_merge(['enabled' => true], $fields);
        }
        file_put_contents(
            $this->projectRoot.'/.hatfield/mcp.json',
            json_encode($payload, \JSON_THROW_ON_ERROR | \JSON_PRETTY_PRINT),
        );
    }

    private function provider(SessionFileMcpToolCatalogStore $store): McpStatusSnapshotProvider
    {
        return new McpStatusSnapshotProvider(
            $store,
            TestMcpConfigLoaderFactory::create(
                new SettingsPathResolver($this->projectRoot, $this->homeDir),
                $this->projectRoot,
            ),
        );
    }
}
