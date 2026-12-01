<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Mcp\Context;

use Ineersa\AgentCore\Contract\Tool\ActiveToolSet;
use Ineersa\AgentCore\Contract\Tool\ToolSetResolverInterface;
use Ineersa\AgentCore\Domain\Message\AgentMessage;
use Ineersa\CodingAgent\Mcp\Catalog\McpServerCatalogEntryDTO;
use Ineersa\CodingAgent\Mcp\Catalog\McpServerCatalogStatusEnum;
use Ineersa\CodingAgent\Mcp\Catalog\McpToolCatalogDTO;
use Ineersa\CodingAgent\Mcp\Catalog\McpToolCatalogStoreInterface;
use Ineersa\CodingAgent\Mcp\Catalog\McpToolDefinitionDTO;
use Ineersa\CodingAgent\Mcp\Config\McpConfigLoader;
use Ineersa\CodingAgent\Mcp\Context\McpContextBuilder;
use Ineersa\CodingAgent\Mcp\Tool\McpDiscoveryService;
use Ineersa\CodingAgent\Mcp\Tool\McpServerToolAvailability;
use Ineersa\CodingAgent\Mcp\Tool\McpToolRegistrar;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use Ineersa\CodingAgent\Tool\ToolRegistryInterface;

final class McpContextBuilderTest extends IsolatedKernelTestCase
{
    public function testLaunchScopeAndDisabledCodeModeCannotExposeServerCapabilities(): void
    {
        $container = self::getContainer();
        $container->get(McpToolCatalogStoreInterface::class)->write('parent', new McpToolCatalogDTO(runId: 'parent', servers: [
            'fixture' => new McpServerCatalogEntryDTO('fixture', 'stdio', McpServerCatalogStatusEnum::CONNECTED,
                tools: [new McpToolDefinitionDTO('fixture_public', 'fixture', 'public', 'Public', []), new McpToolDefinitionDTO('fixture_secret', 'fixture', 'secret', 'Secret', [])],
                description: 'Secret capability', discovery: 'codemode'),
        ]));
        $registry = $this->createStub(ToolRegistryInterface::class);
        $registry->method('activeToolNames')->willReturn(['code_mode', 'fixture_public', 'fixture_secret']);
        $resolver = $this->createMock(ToolSetResolverInterface::class);
        $resolver->expects($this->never())->method('resolve');
        $builder = new McpContextBuilder($resolver, $container->get(McpDiscoveryService::class), $container->get(McpToolRegistrar::class), $registry, $container->get(McpConfigLoader::class), $container->get(McpServerToolAvailability::class));
        $message = $builder->forChildLaunch('child', 'parent', ['code_mode', 'fixture_public']);
        $this->assertNotNull($message);
        $this->assertTrue(McpContextBuilder::isSnapshot($message));
        $this->assertStringContainsString('fixture_public', $message->content[0]['text']);
        $this->assertStringNotContainsString('Secret', $message->content[0]['text']);
        $this->assertStringNotContainsString('fixture_secret', $message->content[0]['text']);
        $this->assertNull($builder->forChildLaunch('disabled', 'parent', ['fixture_public']));
        $this->assertNull($builder->forChildLaunch('denied', 'parent', ['code_mode']));
        $this->assertFalse(McpContextBuilder::isSnapshot(new AgentMessage('user', $message->content)));
    }

    public function testRunContextUsesFinalResolverPermissions(): void
    {
        $container = self::getContainer();
        $resolver = $this->createMock(ToolSetResolverInterface::class);
        $resolver->expects($this->once())->method('resolve')->with('registered', null, 'run')->willReturn(new ActiveToolSet([], []));
        $builder = new McpContextBuilder($resolver, $container->get(McpDiscoveryService::class), $container->get(McpToolRegistrar::class), $container->get(ToolRegistryInterface::class), $container->get(McpConfigLoader::class), $container->get(McpServerToolAvailability::class));
        $this->assertNull($builder->forRun('run'));
    }
}
