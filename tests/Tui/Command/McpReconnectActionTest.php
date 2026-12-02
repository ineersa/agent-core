<?php

declare(strict_types=1);

namespace Ineersa\Tui\Tests\Command;

use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\CodingAgent\Config\SettingsPathResolver;
use Ineersa\CodingAgent\Mcp\Catalog\McpToolCatalogStoreInterface;
use Ineersa\CodingAgent\Runtime\Contract\AgentSessionClient;
use Ineersa\CodingAgent\Tests\Support\Mcp\TestMcpConfigLoaderFactory;
use Ineersa\Tui\Command\McpReconnectAction;
use Ineersa\Tui\CompactHeader\McpServerStatusView;
use Ineersa\Tui\CompactHeader\McpStatusSnapshot;
use Ineersa\Tui\CompactHeader\McpStatusSnapshotProvider;
use Ineersa\Tui\Runtime\RunActivityStateEnum;
use Ineersa\Tui\Runtime\TuiSessionState;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(McpReconnectAction::class)]
final class McpReconnectActionTest extends TestCase
{
    #[DataProvider('refusals')]
    public function testRefusesWithoutDispatch(bool $running, bool $draft, ?string $name, string $message): void
    {
        $client = $this->createMock(AgentSessionClient::class);
        $client->expects($this->never())->method('refreshMcpCatalog');
        $state = new TuiSessionState('sess-1', draft: $draft);
        if ($running) {
            $state->activity = RunActivityStateEnum::Running;
        }

        $result = ($this->action($client, $state))($name, new McpStatusSnapshot([]));

        $this->assertSame('error', $result->style);
        $this->assertStringContainsString($message, $result->text);
    }

    public static function refusals(): iterable
    {
        yield 'active' => [true, false, null, 'Cannot reconnect MCP while a run is active'];
        yield 'draft' => [false, true, null, 'Cannot reconnect MCP on a draft session'];
        yield 'unknown' => [false, false, 'missing', 'Unknown or disabled MCP server "missing".'];
    }

    #[DataProvider('requests')]
    public function testDispatchesNamedOrAllAndReportsRequest(?string $name, string $feedback): void
    {
        $client = $this->createMock(AgentSessionClient::class);
        $client->expects($this->once())->method('refreshMcpCatalog')->with('sess-1', $name);
        $snapshot = new McpStatusSnapshot([new McpServerStatusView('browser', 'http', 'not_initialized')]);

        $result = ($this->action($client, new TuiSessionState('sess-1')))($name, $snapshot);

        $this->assertSame('', $result->style);
        $this->assertStringStartsWith($feedback, $result->text);
    }

    public static function requests(): iterable
    {
        yield 'named' => ['browser', 'Sent reconnect request for MCP server "browser".'];
        yield 'all' => [null, 'Sent reconnect request for all MCP servers.'];
    }

    public function testInvalidConfigOnlyDispatchesReconnectAllSoConsumerCanInvalidateCatalog(): void
    {
        $client = $this->createMock(AgentSessionClient::class);
        $client->expects($this->once())->method('refreshMcpCatalog')->with('sess-1', null);
        $action = $this->action($client, new TuiSessionState('sess-1'));
        $snapshot = new McpStatusSnapshot([], configError: 'Invalid JSON: Syntax error');

        foreach (['browser', null] as $name) {
            $result = $action($name, $snapshot);
            $this->assertSame('error', $result->style);
            $this->assertSame('Failed to load MCP config: Invalid JSON: Syntax error', $result->text);
        }
    }

    public function testDispatchFailureShowsOriginalDiagnosticAndLogsFailure(): void
    {
        $client = $this->createMock(AgentSessionClient::class);
        $client->expects($this->once())->method('refreshMcpCatalog')->with('sess-1', null)
            ->willThrowException(new \RuntimeException('Transport write failed'));
        $logger = new TestLogger();

        $result = ($this->action($client, new TuiSessionState('sess-1'), $logger))(null, new McpStatusSnapshot([]));

        $this->assertSame('error', $result->style);
        $this->assertSame('MCP reconnect failed to dispatch: Transport write failed', $result->text);
        $this->assertCount(1, $logger->records);
        $this->assertSame('mcp_reconnect.dispatch_failed', $logger->records[0]['context']['event_type']);
        $this->assertSame('RuntimeException: Transport write failed', $logger->records[0]['context']['error_message']);
    }

    private function action(AgentSessionClient $client, TuiSessionState $state, ?TestLogger $logger = null): McpReconnectAction
    {
        $store = $this->createMock(McpToolCatalogStoreInterface::class);
        $store->expects($this->never())->method('read');
        $provider = new McpStatusSnapshotProvider($store, TestMcpConfigLoaderFactory::create(new SettingsPathResolver(__DIR__, __DIR__), __DIR__));

        return new McpReconnectAction($provider, $client, $state, $logger ?? new TestLogger());
    }
}
