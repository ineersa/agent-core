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
use Ineersa\Tui\Application\SessionTui;
use Ineersa\Tui\Command\McpReconnectAction;
use Ineersa\Tui\Command\NoOp;
use Ineersa\Tui\Command\SlashCommand;
use Ineersa\Tui\CompactHeader\McpStatusSnapshotProvider;
use Ineersa\Tui\Listener\McpCommandHandler;
use Ineersa\Tui\Listener\McpCommandRegistrar;
use Ineersa\Tui\Picker\McpAuthProcess;
use Ineersa\Tui\Picker\McpCredentialActions;
use Ineersa\Tui\Picker\McpPickerController;
use Ineersa\Tui\Runtime\RunActivityStateEnum;
use Ineersa\Tui\Runtime\TuiSessionLifecycleEventTypeEnum;
use Ineersa\Tui\Runtime\TuiSessionState;
use Ineersa\Tui\Tests\Support\TuiRuntimeContextBuilderTrait;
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
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Widget\SelectListWidget;

#[CoversClass(McpPickerController::class)]
final class McpPickerControllerTest extends TestCase
{
    use TuiRuntimeContextBuilderTrait;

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

    public function testLongMultilineServerItemsOccupyOneRow(): void
    {
        $servers = [];
        foreach (range(1, 12) as $id) {
            $servers['Server '.$id.' '.str_repeat("界 long\n name\t", 60)] = ['url' => 'https://example.test'];
        }
        $this->writeMcpJson($servers);
        $paths = new SettingsPathResolver($this->projectRoot, $this->homeDir);
        $provider = $this->provider(new SessionFileMcpToolCatalogStore($this->projectRoot));
        foreach ([40, 80, 200] as $columns) {
            $harness = new VirtualTuiHarness(columns: $columns, sessionId: 'run');
            $state = new TuiSessionState('run');
            $client = $this->createStub(AgentSessionClient::class);
            $picker = new McpPickerController($harness->tui(), $harness->screen(), $state, $provider, new McpReconnectAction($provider, $client, $state, new NullLogger()), new McpCredentialActions(TestMcpConfigLoaderFactory::create($paths, $this->projectRoot), new McpCredentialStorage($paths, new Filesystem())), new McpAuthProcess(TestProcessRuntime::source()));
            $picker->open();
            $list = $harness->tui()->getFocus();
            $this->assertInstanceOf(SelectListWidget::class, $list);
            $this->assertCount(11, $list->render(new RenderContext($columns, 1000)));
            $list->handleInput("\x1b[B");
            $this->assertCount(11, $list->render(new RenderContext($columns, 1000)));
            $picker->close();
        }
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
        $client->expects($this->never())->method('refreshMcpCatalog');
        $paths = new SettingsPathResolver($this->projectRoot, $this->homeDir);
        $loader = TestMcpConfigLoaderFactory::create($paths, $this->projectRoot);
        $storage = new McpCredentialStorage($paths, new Filesystem());
        $definition = $loader->load()->servers[$name];
        $storage->forServer($definition)->saveClientRegistration('https://example.test', new ClientRegistration('fixture-client'));
        $provider = $this->provider($store);
        $picker = new McpPickerController($harness->tui(), $harness->screen(), $state, $provider, new McpReconnectAction($provider, $client, $state, new NullLogger()), new McpCredentialActions($loader, $storage), new McpAuthProcess(TestProcessRuntime::source()));
        $clock = new MockClock();
        Clock::set($clock);
        $picker->open();
        $harness->sendInput("\r");
        $this->assertStringContainsString('Re-authenticate', $harness->plainScreenText());
        $this->assertStringContainsString('Clear credentials', $harness->plainScreenText());
        $state->activity = RunActivityStateEnum::Running;
        $this->assertStringContainsString('while a run is active', $picker->authenticate($name) ?? '');
        $this->assertStringContainsString('while a run is active', $picker->clearCredentials($name) ?? '');
        $this->assertTrue($storage->exists($definition));
        $state->activity = RunActivityStateEnum::Idle;
        $storage->remove($definition);
        $clock->sleep(3);
        $picker->tick();
        $this->assertStringNotContainsString('Clear credentials', $harness->plainScreenText());
        $harness->stopInputLoop();
    }

    public function testClearWaitsOffLoopForSdkLockAndReconnectsAfterRelease(): void
    {
        if (\function_exists('posix_geteuid') && 0 === posix_geteuid()) {
            $this->markTestSkipped('The cancellable child is not started as root.');
        }
        $name = 'browser';
        $this->writeMcpJson([$name => ['url' => 'https://example.test']]);
        $paths = new SettingsPathResolver($this->projectRoot, $this->homeDir);
        $loader = TestMcpConfigLoaderFactory::create($paths, $this->projectRoot);
        $storage = new McpCredentialStorage($paths, new Filesystem());
        $definition = $loader->load()->servers[$name];
        $sdkStorage = $storage->forServer($definition);
        $sdkStorage->saveClientRegistration('https://example.test', new ClientRegistration('fixture-client'));
        $provider = $this->provider(new SessionFileMcpToolCatalogStore($this->projectRoot));
        $state = new TuiSessionState('run');
        $harness = new VirtualTuiHarness(sessionId: 'run');
        $harness->startInputLoop();
        $client = $this->createMock(AgentSessionClient::class);
        $client->expects($this->once())->method('refreshMcpCatalog')->with('run', $name);
        $locator = $this->createStub(AppExecutableLocator::class);
        $console = TestProcessRuntime::source()->executableCommand();
        $locator->method('command')->willReturn(['env', 'HOME='.$this->homeDir, 'APP_ENV=prod', 'HATFIELD_CACHE_DIR='.$this->projectRoot.'/.hatfield/cache', ...$console]);
        $process = new McpAuthProcess(new RuntimeProcessConfig($locator, $this->projectRoot));
        $picker = new McpPickerController($harness->tui(), $harness->screen(), $state, $provider, new McpReconnectAction($provider, $client, $state, new NullLogger()), new McpCredentialActions($loader, $storage), $process);
        $handler = new McpCommandHandler($picker, new McpReconnectAction($provider, $client, $state, new NullLogger()));
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertIsResource($socket);
        $holder = new Process([\PHP_BINARY, '-r', <<<'PHP'
            require $argv[1].'/vendor/autoload.php';
            $paths = new Ineersa\CodingAgent\Config\SettingsPathResolver($argv[2], $argv[3]);
            $loader = Ineersa\CodingAgent\Tests\Support\Mcp\TestMcpConfigLoaderFactory::create($paths, $argv[2]);
            $storage = new Ineersa\CodingAgent\Mcp\Auth\McpCredentialStorage($paths, new Symfony\Component\Filesystem\Filesystem());
            $storage->forServer($loader->load()->servers['browser'])->synchronize(static function () use ($argv): void {
                $peer = stream_socket_client($argv[4]);
                stream_set_timeout($peer, 5);
                fwrite($peer, "locked\n");
                fgets($peer);
                fclose($peer);
            });
            PHP, '--', TestProcessRuntime::source()->runtimeCwd(), $this->projectRoot, $this->homeDir, 'tcp://'.stream_socket_get_name($socket, false)], env: ['HATFIELD_SESSION_ID' => false], timeout: 6);
        $peer = null;
        try {
            $holder->start();
            $peer = stream_socket_accept($socket, 3);
            $this->assertIsResource($peer, $holder->getErrorOutput());
            stream_set_timeout($peer, 3);
            $this->assertSame("locked\n", fgets($peer));
            $this->assertInstanceOf(NoOp::class, $handler->handle(new SlashCommand('mcp', 'logout '.$name, '/mcp logout '.$name)));
            $picker->tick();
            $this->assertStringContainsString('Clearing credentials', $harness->plainScreenText());
            $this->assertStringContainsString('already pending', $picker->authenticate($name) ?? '');
            $harness->sendInput("\x1b");
            $this->assertStringContainsString('clearing cancelled', $harness->plainScreenText());
            $this->assertTrue($storage->exists($definition));
            $picker->close();
            $this->assertInstanceOf(NoOp::class, $handler->handle(new SlashCommand('mcp', 'logout '.$name, '/mcp logout '.$name)));
            $picker->tick();
            fwrite($peer, "release\n");
            $this->assertSame(0, $holder->wait());
            $child = new \ReflectionProperty(McpAuthProcess::class, 'child')->getValue($process);
            $this->assertInstanceOf(Process::class, $child);
            $child->setTimeout(5);
            $this->assertSame(0, $child->wait(), $child->getErrorOutput().$child->getOutput());
            $picker->tick();
            $this->assertFalse($storage->exists($definition));
            $this->assertStringContainsString('Sent reconnect request', $harness->plainScreenText());
        } finally {
            if (\is_resource($peer)) {
                fclose($peer);
            }
            fclose($socket);
            $holder->stop(0);
            $picker->close();
            $harness->stopInputLoop();
        }
    }

    #[TestWith(['escape'])]
    #[TestWith(['ignore TERM'])]
    #[TestWith(['session cleanup'])]
    #[TestWith(['normal quit'])]
    #[TestWith(['escape then quit'])]
    #[TestWith(['malformed'])]
    #[TestWith(['oversized'])]
    #[TestWith(['success'])]
    #[TestWith(['failure'])]
    #[TestWith(['nonzero success event'])]
    public function testPendingOverlayUsesTransientUrlAndHandlesChildTermination(string $outcome): void
    {
        if (\function_exists('posix_geteuid') && 0 === posix_geteuid()) {
            $this->markTestSkipped('The cancellable child is not started as root.');
        }
        if ('ignore TERM' === $outcome && !\function_exists('pcntl_signal')) {
            $this->markTestSkipped('Requires pcntl for the TERM-ignoring fixture.');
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
            .'if ($argv[3] === "ignore TERM") {pcntl_signal(SIGTERM, SIG_IGN);}'
            .'echo $argv[2], PHP_EOL; fwrite($socket, "ready\\n");'
            .'stream_set_timeout($socket, 3); $mode = trim((string) fgets($socket));'
            .'if ($mode === "malformed" || $mode === "oversized") {echo ($mode === "malformed" ? "not-json" : str_repeat("X", 65537)), PHP_EOL; fwrite($socket, "written\\n"); fgets($socket);}'
            .'if ($argv[3] === "ignore TERM") {fwrite($socket, "survived\\n");}'
            .'if ($mode === "success" || $mode === "nonzero success event") {echo json_encode(["type" => "result", "success" => true, "message" => "Authenticated MCP server: browser"]), PHP_EOL; exit($mode === "success" ? 0 : 1);}'
            .'if ($mode === "failure") {echo json_encode(["type" => "result", "success" => false, "message" => "Provider refused consent: code=fixture-secret https://example.test/login?state=transient-fixture"]), PHP_EOL; exit(1);}';
        $locator = $this->createStub(AppExecutableLocator::class);
        $locator->method('command')->willReturn([\PHP_BINARY, '-r', $script, '--', 'tcp://'.$endpoint, json_encode(['type' => 'authorization_url', 'url' => $url], \JSON_THROW_ON_ERROR), $outcome]);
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
            if ('success' === $outcome) {
                $handler = new McpCommandHandler($picker, new McpReconnectAction($provider, $client, $state, new NullLogger()));
                $this->assertInstanceOf(NoOp::class, $handler->handle(new SlashCommand('mcp', 'auth browser', '/mcp auth browser')));
            } else {
                $harness->sendInput("\x1b[B\r");
            }
            $peer = stream_socket_accept($socket, 2);
            $this->assertIsResource($peer);
            try {
                stream_set_timeout($peer, 2);
                $this->assertSame("ready\n", fgets($peer));
                $this->assertSame('MCP authentication is already pending.', $picker->authenticate('browser'));
                $picker->tick();
                $this->assertStringContainsString('If the browser did not open, visit: '.$url, $harness->plainScreenText());
                if (\in_array($outcome, ['escape', 'ignore TERM'], true)) {
                    $harness->sendInput("\x1b");
                    $this->assertStringContainsString('MCP authentication cancelled', $harness->plainScreenText());
                    $picker->tick(); // A later tick escalates cancellation without waiting.
                } elseif (\in_array($outcome, ['malformed', 'oversized'], true)) {
                    fwrite($peer, $outcome."\n");
                    if ('oversized' === $outcome) {
                        $child = new \ReflectionProperty(McpAuthProcess::class, 'child')->getValue($process);
                        $this->assertInstanceOf(Process::class, $child);
                        $child->setTimeout(3);
                        $bytes = 0;
                        $this->assertTrue($child->waitUntil(static function (string $type, string $data) use (&$bytes): bool {
                            return Process::OUT === $type && ($bytes += \strlen($data)) >= 65538;
                        }));
                    }
                    $this->assertSame("written\n", fgets($peer));
                    $picker->tick();
                    $this->assertStringContainsString('malformed' === $outcome ? 'invalid machine event' : 'oversized output', $harness->plainScreenText());
                    $this->assertInstanceOf(Process::class, new \ReflectionProperty(McpAuthProcess::class, 'child')->getValue($process));
                    $picker->tick();
                } elseif (\in_array($outcome, ['normal quit', 'escape then quit'], true)) {
                    if ('escape then quit' === $outcome) {
                        $harness->terminal()->simulateInput("\x1b");
                    }
                    $tui = $harness->tui();
                    $this->assertInstanceOf(SessionTui::class, $tui);
                    $tui->setSensitiveOverlayCleanup($picker->hideAuthorizationUrl(...));
                    $tui->stop();
                    $terminal = $harness->terminal();
                    $buffer = new ScreenBuffer(width: $terminal->getColumns(), height: $terminal->getRows());
                    $buffer->write($terminal->getOutput());
                    $this->assertStringNotContainsString($url, $buffer->getScreen());
                    $picker->close();
                } elseif ('session cleanup' === $outcome) {
                    $services = $this->createSessionServices(tui: $harness->tui(), screen: $harness->screen(), state: $state, client: $client, mcpPicker: $picker);
                    $context = $this->buildTuiContext()->withTui($harness->tui())->withScreen($harness->screen())->withState($state)->withSessionServices($services)->build();
                    new McpCommandRegistrar()->register($context);
                    $context->lifecycle->dispatch(TuiSessionLifecycleEventTypeEnum::SessionEnded);
                    $this->assertNull(new \ReflectionProperty(McpAuthProcess::class, 'child')->getValue($process));
                    $this->assertStringNotContainsString('Authenticating MCP server', $harness->plainScreenText());
                } else {
                    fwrite($peer, $outcome."\n");
                    // Wait for the exact owned child to exit without polling the TUI on a timer.
                    // Keep this synchronization in the test, not in the tick path.
                    $child = new \ReflectionProperty(McpAuthProcess::class, 'child')->getValue($process);
                    $this->assertInstanceOf(Process::class, $child);
                    $child->setTimeout(3);
                    $this->assertSame('success' === $outcome ? 0 : 1, $child->wait());
                    // No tick: Esc on a completed child must apply its result.
                    $harness->terminal()->simulateInput("\x1b");
                    $text = $harness->plainScreenText();
                    if ('success' === $outcome) {
                        $this->assertStringContainsString('Authenticated MCP server: browser', $text);
                        $this->assertStringContainsString('Sent reconnect request', $text);
                    } elseif ('nonzero success event' === $outcome) {
                        $this->assertStringContainsString('exit code: 1. Authenticated MCP server: browser', $text);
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
