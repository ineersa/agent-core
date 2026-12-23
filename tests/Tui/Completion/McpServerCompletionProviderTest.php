<?php

declare(strict_types=1);

namespace Ineersa\Tui\Tests\Completion;

use Ineersa\CodingAgent\Config\SettingsPathResolver;
use Ineersa\CodingAgent\Mcp\Catalog\SessionFileMcpToolCatalogStore;
use Ineersa\CodingAgent\Tests\Support\Mcp\TestMcpConfigLoaderFactory;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\Tui\CompactHeader\McpStatusSnapshotProvider;
use Ineersa\Tui\Completion\CompletionContext;
use Ineersa\Tui\Completion\McpServerCompletionProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(McpServerCompletionProvider::class)]
final class McpServerCompletionProviderTest extends TestCase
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

    public function testMatchesOnlyRoundTrippableServerNames(): void
    {
        $rawName = "browser\x1b[31m";
        $this->writeMcpJson([$rawName => ['url' => 'https://example.test'], 'browser' => ['url' => 'https://example.test'], 'browser ' => ['url' => 'https://example.test'], ' browser' => ['url' => 'https://example.test']]);
        $provider = new McpServerCompletionProvider($this->provider(new SessionFileMcpToolCatalogStore($this->projectRoot.'/.hatfield/sessions')));
        $suggestions = $provider->getSuggestions(new CompletionContext('/mcp reconnect br'));
        $this->assertCount(1, $suggestions);
        $this->assertSame('browser', $suggestions[0]->display);
        $this->assertSame('browser', $suggestions[0]->insertText);
        $this->assertSame(\strlen('/mcp reconnect '), $suggestions[0]->replacementStart);
        $this->assertSame(2, $suggestions[0]->replacementLength);
        $this->assertSame([], $provider->getSuggestions(new CompletionContext('/mcp reconnect missing')));
        $this->assertSame([], $provider->getSuggestions(new CompletionContext('/mcp br')));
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
