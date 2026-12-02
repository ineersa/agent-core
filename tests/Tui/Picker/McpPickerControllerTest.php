<?php

declare(strict_types=1);

namespace Ineersa\Tui\Tests\Picker;

use Ineersa\CodingAgent\Config\SettingsPathResolver;
use Ineersa\CodingAgent\Mcp\Catalog\McpServerCatalogEntryDTO;
use Ineersa\CodingAgent\Mcp\Catalog\McpServerCatalogStatusEnum;
use Ineersa\CodingAgent\Mcp\Catalog\McpToolCatalogDTO;
use Ineersa\CodingAgent\Mcp\Catalog\McpToolDefinitionDTO;
use Ineersa\CodingAgent\Mcp\Catalog\SessionFileMcpToolCatalogStore;
use Ineersa\CodingAgent\Tests\Support\Mcp\TestMcpConfigLoaderFactory;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\Tui\CompactHeader\McpStatusSnapshotProvider;
use Ineersa\Tui\Picker\McpPickerController;
use Ineersa\Tui\Runtime\TuiSessionState;
use Ineersa\Tui\Tests\Support\VirtualTuiHarness;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Widget\SelectListWidget;

#[CoversClass(McpPickerController::class)]
final class McpPickerControllerTest extends TestCase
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

    public function testDetailFeedbackAndSameGenerationUpdatesKeepFocusAndToolSelection(): void
    {
        $name = "broken\x1b[31m";
        $this->writeMcpJson([$name => ['url' => 'https://example.test'], 'pending' => ['url' => 'https://example.test']]);
        $store = new SessionFileMcpToolCatalogStore($this->projectRoot);
        $store->write('run', McpToolCatalogDTO::empty('run', 2));
        $harness = new VirtualTuiHarness(sessionId: 'run');
        $harness->startInputLoop();
        $picker = new McpPickerController($harness->tui(), $harness->screen(), new TuiSessionState('run'), $this->provider($store), function (string $raw) use ($name): string {
            $this->assertSame($name, $raw);

            return "Queued\x07";
        });
        $picker->open();
        $this->assertStringContainsString('MCP catalog invalidated', $harness->plainScreenText());
        $store->write('run', new McpToolCatalogDTO(generation: 2, servers: [$name => new McpServerCatalogEntryDTO($name, 'stdio', McpServerCatalogStatusEnum::FAILED, errorMessage: "oops\x1b[31m")]));
        $picker->tick();
        $this->assertStringContainsString('Discovery may still be in progress', $harness->plainScreenText());
        $harness->sendInput("\r");
        $this->assertStringContainsString('Error: oops[31m', $harness->plainScreenText());
        $harness->sendInput("\r");
        $this->assertStringContainsString('Queued', $harness->plainScreenText());
        $this->writeMcpJson(['pending' => ['url' => 'https://example.test']]);
        $picker->tick();
        $harness->sendInput("\r");
        $this->assertStringContainsString('pending —', $harness->plainScreenText());
        $this->assertStringNotContainsString('Queued', $harness->plainScreenText());
        $harness->sendInput("\x1b");
        $this->writeMcpJson([$name => ['url' => 'https://example.test'], 'pending' => ['url' => 'https://example.test']]);
        $picker->tick();
        $harness->sendInput("\x1b[A");
        $harness->sendInput("\r");
        $writeTools = static function (array $names) use ($store, $name): void {
            $tools = array_map(static fn (string $tool): McpToolDefinitionDTO => new McpToolDefinitionDTO($tool, $name, $tool, '', []), $names);
            $store->write('run', new McpToolCatalogDTO(generation: 2, servers: [$name => new McpServerCatalogEntryDTO($name, 'stdio', McpServerCatalogStatusEnum::CONNECTED, tools: $tools)]));
        };
        $writeTools(['alpha', 'beta']);
        $picker->tick();
        $list = $harness->tui()->getFocus();
        $this->assertInstanceOf(SelectListWidget::class, $list);
        $list->setSelectedIndex(2);
        $otherFocus = $harness->screen()->editorWidget();
        $harness->tui()->setFocus($otherFocus);
        $writeTools(['beta', 'alpha', "gamma\x07"]);
        $picker->tick();
        $this->assertSame($otherFocus, $harness->tui()->getFocus());
        $this->assertSame('tool:beta', $list->getSelectedItem()['value'] ?? null);
        $this->assertStringContainsString('Tool: gamma', $harness->plainScreenText());
        $harness->tui()->setFocus($list);
        $harness->sendInput("\x1b");
        $this->assertStringContainsString('Enter for details', $harness->plainScreenText());
        $harness->sendInput("\x1b");
        $this->assertFalse($harness->screen()->hasInputOverlay());
        $picker->open();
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
