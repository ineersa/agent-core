<?php

declare(strict_types=1);

namespace Ineersa\Tui\Tests\Listener;

use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\CodingAgent\Config\SettingsPathResolver;
use Ineersa\CodingAgent\Mcp\Auth\McpCredentialStorage;
use Ineersa\CodingAgent\Mcp\Catalog\SessionFileMcpToolCatalogStore;
use Ineersa\CodingAgent\Runtime\Contract\AgentSessionClient;
use Ineersa\CodingAgent\Tests\Support\Mcp\TestMcpConfigLoaderFactory;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\CodingAgent\Tests\Support\TestProcessRuntime;
use Ineersa\Tui\Command\McpReconnectAction;
use Ineersa\Tui\Command\SlashCommand;
use Ineersa\Tui\Command\TranscriptMessage;
use Ineersa\Tui\CompactHeader\McpStatusSnapshotProvider;
use Ineersa\Tui\Listener\McpCommandHandler;
use Ineersa\Tui\Picker\McpAuthProcess;
use Ineersa\Tui\Picker\McpCredentialActions;
use Ineersa\Tui\Picker\McpPickerController;
use Ineersa\Tui\Runtime\TuiSessionState;
use Ineersa\Tui\Tests\Support\VirtualTuiHarness;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Invalid /mcp subcommands show usage; valid routing is exercised by the virtual TUI.
 */
#[CoversClass(McpCommandHandler::class)]
final class McpCommandHandlerTest extends TestCase
{
    private string $projectRoot;
    private string $homeDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->projectRoot = TestDirectoryIsolation::createProjectTempDir('mcp-cmd');
        $this->homeDir = TestDirectoryIsolation::createOsTempDir('mcp-cmd-home');
        TestDirectoryIsolation::createHatfieldTree($this->projectRoot, withSessions: true);
        TestDirectoryIsolation::ensureDirectory($this->homeDir.'/.hatfield');
    }

    protected function tearDown(): void
    {
        TestDirectoryIsolation::removeDirectory($this->projectRoot);
        TestDirectoryIsolation::removeDirectory($this->homeDir);
        parent::tearDown();
    }

    #[Test]
    public function testUnknownArgsShowUsage(): void
    {
        $handler = $this->createHandler(
            provider: $this->provider(new SessionFileMcpToolCatalogStore($this->projectRoot.'/.hatfield/sessions')),
            client: $this->createStub(AgentSessionClient::class),
            state: new TuiSessionState('sess-1', true),
        );

        $result = $handler->handle(new SlashCommand('mcp', 'wat', '/mcp wat'));

        $this->assertInstanceOf(TranscriptMessage::class, $result);
        $this->assertStringContainsString('Usage:', $result->text);
        $this->assertStringContainsString('`/mcp reconnect [server]`', $result->text);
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

    private function createHandler(
        McpStatusSnapshotProvider $provider,
        AgentSessionClient $client,
        TuiSessionState $state,
    ): McpCommandHandler {
        $harness = new VirtualTuiHarness(sessionId: $state->sessionId);

        $reconnect = new McpReconnectAction($provider, $client, $state, new TestLogger());
        $picker = new McpPickerController($harness->tui(), $harness->screen(), $state, $provider, $reconnect, new McpCredentialActions(TestMcpConfigLoaderFactory::create(new SettingsPathResolver($this->projectRoot, $this->homeDir), $this->projectRoot), new McpCredentialStorage(new SettingsPathResolver($this->projectRoot, $this->homeDir), new Filesystem())), new McpAuthProcess(TestProcessRuntime::source()));

        return new McpCommandHandler($picker, $reconnect);
    }
}
