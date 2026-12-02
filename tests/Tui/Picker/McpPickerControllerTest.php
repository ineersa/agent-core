<?php

declare(strict_types=1);

namespace Ineersa\Tui\Tests\Picker;

use Ineersa\CodingAgent\Config\SettingsPathResolver;
use Ineersa\CodingAgent\Mcp\Catalog\McpServerCatalogEntryDTO;
use Ineersa\CodingAgent\Mcp\Catalog\McpServerCatalogStatusEnum;
use Ineersa\CodingAgent\Mcp\Catalog\McpToolCatalogDTO;
use Ineersa\CodingAgent\Mcp\Catalog\SessionFileMcpToolCatalogStore;
use Ineersa\CodingAgent\Runtime\Contract\AgentSessionClient;
use Ineersa\CodingAgent\Tests\Support\Mcp\TestMcpConfigLoaderFactory;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\Tui\Command\McpReconnectAction;
use Ineersa\Tui\CompactHeader\McpStatusSnapshotProvider;
use Ineersa\Tui\Picker\McpPickerController;
use Ineersa\Tui\Runtime\TuiSessionState;
use Ineersa\Tui\Tests\Support\VirtualTuiHarness;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;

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
        $picker = new McpPickerController($harness->tui(), $harness->screen(), $state, $provider, $reconnect);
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
