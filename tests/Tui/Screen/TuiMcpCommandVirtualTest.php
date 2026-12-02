<?php

declare(strict_types=1);

namespace Ineersa\Tui\Tests\Screen;

use Ineersa\CodingAgent\Config\SettingsPathResolver;
use Ineersa\CodingAgent\Mcp\Catalog\McpServerCatalogEntryDTO;
use Ineersa\CodingAgent\Mcp\Catalog\McpServerCatalogStatusEnum;
use Ineersa\CodingAgent\Mcp\Catalog\McpToolCatalogDTO;
use Ineersa\CodingAgent\Mcp\Catalog\McpToolDefinitionDTO;
use Ineersa\CodingAgent\Mcp\Catalog\SessionFileMcpToolCatalogStore;
use Ineersa\CodingAgent\Runtime\Contract\AgentSessionClient;
use Ineersa\CodingAgent\Tests\Support\Mcp\TestMcpConfigLoaderFactory;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\Tui\Command\CommandParser;
use Ineersa\Tui\Command\NoOp;
use Ineersa\Tui\Command\SlashCommandCatalog;
use Ineersa\Tui\Command\SubmissionRouter;
use Ineersa\Tui\Command\TranscriptMessage;
use Ineersa\Tui\CompactHeader\McpStatusSnapshotProvider;
use Ineersa\Tui\Completion\CompletionContext;
use Ineersa\Tui\Completion\McpServerCompletionProvider;
use Ineersa\Tui\Listener\CompletionListener;
use Ineersa\Tui\Listener\McpCommandRegistrar;
use Ineersa\Tui\Runtime\RunActivityStateEnum;
use Ineersa\Tui\Runtime\TuiSessionLifecycleEventTypeEnum;
use Ineersa\Tui\Runtime\TuiSessionState;
use Ineersa\Tui\Tests\Support\TuiRuntimeContextBuilderTrait;
use Ineersa\Tui\Tests\Support\VirtualTuiHarness;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Tui\Event\TickEvent;

/**
 * Thesis: production parser/router/registrar/handler for /mcp renders
 * configured server names and statuses on the virtual screen.
 */
final class TuiMcpCommandVirtualTest extends TestCase
{
    use TuiRuntimeContextBuilderTrait;

    private string $projectRoot;
    private string $homeDir;

    private ClockInterface $originalClock;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalClock = Clock::get();
        $this->projectRoot = TestDirectoryIsolation::createProjectTempDir('mcp-virtual');
        $this->homeDir = TestDirectoryIsolation::createOsTempDir('mcp-home');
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

    #[Test]
    public function testMcpRoutesAndRendersServerStatuses(): void
    {
        file_put_contents($this->projectRoot.'/.hatfield/mcp.json', json_encode([
            'mcpServers' => [
                "browser\x1b[31m" => ['url' => 'https://example.test'],
                'browser' => [
                    'enabled' => true,
                    'url' => 'https://example.test/browser',
                ],
                'oauth' => ['url' => 'https://example.test/oauth'],
                'waiting' => ['url' => 'https://example.test/waiting'],
                'bad' => [
                    'enabled' => true,
                    'url' => 'https://example.test/bad',
                ],
            ],
        ], \JSON_THROW_ON_ERROR));

        $store = new SessionFileMcpToolCatalogStore($this->projectRoot);
        $store->write('mcp-virtual', new McpToolCatalogDTO(
            schemaVersion: 1,
            runId: 'mcp-virtual',
            generatedAt: '2026-08-18T00:00:00Z',
            generation: 1,
            servers: [
                'browser' => new McpServerCatalogEntryDTO(
                    serverName: 'browser',
                    transport: 'http',
                    status: McpServerCatalogStatusEnum::CONNECTED,
                    tools: [
                        new McpToolDefinitionDTO('browser_navigate', 'browser', 'navigate', 'Go', []),
                    ],
                ),
                'oauth' => new McpServerCatalogEntryDTO('oauth', 'http', McpServerCatalogStatusEnum::NEEDS_AUTH, tools: []),
                'bad' => new McpServerCatalogEntryDTO(
                    serverName: 'bad',
                    transport: 'http',
                    status: McpServerCatalogStatusEnum::FAILED,
                    errorMessage: 'boom',
                    tools: [],
                ),
            ],
        ));

        $provider = new McpStatusSnapshotProvider(
            $store,
            TestMcpConfigLoaderFactory::create(
                new SettingsPathResolver($this->projectRoot, $this->homeDir),
                $this->projectRoot,
            ),
        );
        $suggestions = (new McpServerCompletionProvider($provider))->getSuggestions(new CompletionContext('/mcp reconnect br'));
        $header = array_column($provider->build('mcp-virtual')->headerEntries, 'needsAuth', 'name');
        $this->assertTrue($header['oauth']);
        $this->assertFalse($header['bad']);
        $this->assertSame(['browser'], array_column($suggestions, 'insertText'));
        $catalog = new SlashCommandCatalog();
        $state = new TuiSessionState('mcp-virtual', true);
        $harness = new VirtualTuiHarness(sessionId: 'mcp-virtual');
        $clock = new MockClock();
        Clock::set($clock);
        $registrar = new McpCommandRegistrar();
        $client = $this->createMock(AgentSessionClient::class);
        $requests = new \ArrayObject();
        $client->expects($this->exactly(3))->method('refreshMcpCatalog')->willReturnCallback(
            static function (string $id, ?string $name) use ($requests): void {
                $requests[] = [$id, $name];
            },
        );
        $harness->startInputLoop();
        $context = $this->buildTuiContext()
            ->withClient($client)
            ->withTui($harness->tui())
            ->withState($state)
            ->withScreen($harness->screen())
            ->withSessionServices($this->createSessionServices(tui: $harness->tui(), screen: $harness->screen(), state: $state, client: $client, catalog: $catalog, mcpStatusProvider: $provider))
            ->build();
        $registrar->register($context);

        $this->assertTrue($catalog->has('mcp'));
        $router = new SubmissionRouter(new CommandParser(), $context->sessionServices->commandRegistry);
        $this->assertInstanceOf(NoOp::class, $router->route('/mcp'));
        $screen = $harness->plainScreenText();
        $this->assertStringContainsString('browser', $screen);
        $this->assertStringContainsString('Connected', $screen);
        $this->assertStringContainsString('Failed', $screen);
        $this->assertStringContainsString('Needs authentication', $screen);
        $this->assertStringContainsString('Not initialized', $screen);

        $harness->sendInput("\r");
        $this->assertStringContainsString('Error: boom', $harness->plainScreenText());
        $state->activity = RunActivityStateEnum::Running;
        $harness->sendInput("\r");
        $this->assertStringContainsString('Cannot reconnect MCP while a run is active', $harness->plainScreenText());
        $this->assertSame([], $requests->getArrayCopy());
        foreach (['auth', 'logout'] as $action) {
            $refusal = $router->route('/mcp '.$action.' oauth');
            $this->assertInstanceOf(TranscriptMessage::class, $refusal);
            $this->assertStringContainsString('while a run is active', $refusal->text);
        }
        $state->activity = RunActivityStateEnum::Idle;
        $harness->sendInput("\r");
        $this->assertSame([['mcp-virtual', 'bad']], $requests->getArrayCopy());
        $store->write('mcp-virtual', new McpToolCatalogDTO(runId: 'mcp-virtual', generation: 2, servers: [
            'bad' => new McpServerCatalogEntryDTO('bad', 'http', McpServerCatalogStatusEnum::CONNECTED, tools: [
                new McpToolDefinitionDTO('bad_now_ok', 'bad', 'now_ok', '', []),
            ]),
        ]));
        $context->ticks->dispatch(new TickEvent());
        $this->assertStringNotContainsString('Tool: bad_now_ok', $harness->plainScreenText());
        $clock->sleep(2.5);
        $context->ticks->dispatch(new TickEvent());
        $this->assertStringContainsString('Tool: bad_now_ok', $harness->plainScreenText());
        $harness->sendInput("\x1b");
        $this->assertStringContainsString('Enter for details', $harness->plainScreenText());
        $harness->sendInput("\x1b[B");
        $harness->sendInput("\r");
        $this->assertStringContainsString('"browser" — http — Not initialized', $harness->plainScreenText());
        $harness->sendInput("\x1b");
        $harness->sendInput("\x1b");
        $this->assertStringNotContainsString('Enter for details', $harness->plainScreenText());

        $state->draft = true;
        $result = $router->route('/mcp reconnect bad');
        $this->assertInstanceOf(TranscriptMessage::class, $result);
        $this->assertStringContainsString('draft session', $result->text);
        $state->draft = false;
        $result = $router->route('/mcp reconnect unknown');
        $this->assertInstanceOf(TranscriptMessage::class, $result);
        $this->assertStringContainsString('Unknown or disabled MCP server "unknown"', $result->text);
        (new CompletionListener(new McpServerCompletionProvider($provider)))->register($context);
        $harness->sendInput('/mcp reconnect br');
        $harness->sendInput("\t");
        $harness->sendInput("\t");
        $router->route($harness->screen()->editorWidget()->getText());
        $harness->sendInput("\x1b");
        $harness->screen()->clearEditor();
        $router->route('/mcp reconnect');
        $this->assertSame([['mcp-virtual', 'bad'], ['mcp-virtual', 'browser'], ['mcp-virtual', null]], $requests->getArrayCopy());
        file_put_contents($this->projectRoot.'/.hatfield/mcp.json', '{broken');
        $router->route('/mcp');
        $this->assertStringContainsString('Failed to load MCP config', $harness->plainScreenText());
        $context->lifecycle->dispatch(TuiSessionLifecycleEventTypeEnum::SessionEnded);
        $this->assertStringNotContainsString('Failed to load MCP config', $harness->plainScreenText());
        $harness->stopInputLoop();
    }
}
