<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Mcp;

use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\AgentCore\Tests\Support\TestMessageBus;
use Ineersa\CodingAgent\Config\SettingsPathResolver;
use Ineersa\CodingAgent\Mcp\Catalog\McpToolCatalogStoreInterface;
use Ineersa\CodingAgent\Mcp\Catalog\SessionFileMcpToolCatalogStore;
use Ineersa\CodingAgent\Mcp\McpSessionLifecycleDispatcher;
use Ineersa\CodingAgent\Mcp\McpSessionStartup;
use Ineersa\CodingAgent\Tests\Support\Mcp\TestMcpConfigLoaderFactory;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\CodingAgent\Tool\ToolFilterRuntimeConfig;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\MessageBusInterface;

final class McpSessionStartupTest extends TestCase
{
    private string $root;
    private TestLogger $logger;

    protected function setUp(): void
    {
        $this->root = TestDirectoryIsolation::createProjectTempDir('mcp-startup');
        $this->logger = new TestLogger();
    }

    protected function tearDown(): void
    {
        TestDirectoryIsolation::removeDirectory($this->root);
    }

    public function testOneBudgetUsesTheLargestEnabledTimeout(): void
    {
        $dir = $this->root.'/.hatfield';
        TestDirectoryIsolation::ensureDirectory($dir);
        $this->assertSame(realpath($this->root).'/.hatfield', realpath($dir));
        $this->assertFalse(is_link($dir.'/mcp.json'));
        file_put_contents($dir.'/mcp.json', json_encode(['mcpServers' => [
            'one' => ['command' => 'unused', 'startupTimeoutMs' => 7000],
            'two' => ['command' => 'unused', 'startupTimeoutMs' => 5000],
            'off' => ['command' => 'unused', 'enabled' => false, 'startupTimeoutMs' => 60000],
        ]], \JSON_THROW_ON_ERROR));
        $catalogs = new SessionFileMcpToolCatalogStore($this->root);
        $startup = $this->startup(new TestMessageBus(), $catalogs);
        $before = hrtime(true) / 1e9;
        $startup->initialize('1', 'start_run', []);
        $deadline = $catalogs->read('1')?->startupDeadline;
        $this->assertGreaterThanOrEqual($before + 7, $deadline);
        $this->assertLessThanOrEqual(hrtime(true) / 1e9 + 7, $deadline);
    }

    public function testDispatchFailureClearsTheDeadline(): void
    {
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willThrowException(new \RuntimeException('Dispatch failed'));
        $catalogs = new SessionFileMcpToolCatalogStore($this->root);
        $this->startup($bus, $catalogs)->initialize('1', 'attach', [['name' => 'notes']]);
        $this->assertNull($catalogs->read('1')?->startupDeadline);
        $this->assertSame('Dispatch failed', $this->logger->records[0]['context']['error_message']);
    }

    public function testUnwritableNewCatalogDoesNotAbortTheRun(): void
    {
        $catalogs = $this->createStub(McpToolCatalogStoreInterface::class);
        $catalogs->method('write')->willThrowException(new \RuntimeException('Catalog unavailable'));
        $this->startup(new TestMessageBus(), $catalogs)->initialize('1', 'start_run', [['name' => 'notes']]);
        $this->assertSame('Catalog unavailable', $this->logger->records[0]['context']['error_message']);
    }

    private function startup(MessageBusInterface $bus, McpToolCatalogStoreInterface $catalogs): McpSessionStartup
    {
        return new McpSessionStartup(
            new McpSessionLifecycleDispatcher($bus, $this->logger),
            $catalogs,
            TestMcpConfigLoaderFactory::create(new SettingsPathResolver($this->root, $this->root), $this->root),
            new ToolFilterRuntimeConfig(),
            $this->logger,
        );
    }
}
