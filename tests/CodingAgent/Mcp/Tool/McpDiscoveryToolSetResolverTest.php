<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Mcp\Tool;

use Ineersa\AgentCore\Contract\Tool\ActiveToolSet;
use Ineersa\AgentCore\Contract\Tool\ToolSetResolverInterface;
use Ineersa\CodingAgent\Mcp\Catalog\McpServerCatalogEntryDTO;
use Ineersa\CodingAgent\Mcp\Catalog\McpServerCatalogStatusEnum;
use Ineersa\CodingAgent\Mcp\Catalog\McpToolCatalogDTO;
use Ineersa\CodingAgent\Mcp\Catalog\McpToolCatalogStoreInterface;
use Ineersa\CodingAgent\Mcp\Catalog\McpToolDefinitionDTO;
use Ineersa\CodingAgent\Mcp\Tool\McpDiscoveryService;
use Ineersa\CodingAgent\Mcp\Tool\McpDiscoveryToolSetResolver;
use Ineersa\CodingAgent\Mcp\Tool\McpToolRegistrar;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;

final class McpDiscoveryToolSetResolverTest extends IsolatedKernelTestCase
{
    public function testProjectsOnlyAfterDelegationAndPreservesAuthorization(): void
    {
        $container = self::getContainer();
        $registrar = $container->get(McpToolRegistrar::class);
        $container->get(McpToolCatalogStoreInterface::class)->write('scoped', new McpToolCatalogDTO(runId: 'scoped', servers: [
            'fixture' => new McpServerCatalogEntryDTO('fixture', 'stdio', McpServerCatalogStatusEnum::CONNECTED, tools: [
                new McpToolDefinitionDTO('fixture_allowed', 'fixture', 'allowed', '', []),
                new McpToolDefinitionDTO('fixture_denied', 'fixture', 'denied', '', []),
            ], discovery: 'codemode'),
        ]));
        $allowed = new ActiveToolSet(['code_mode', 'fixture_allowed'], ['code_mode', 'fixture_allowed'], ['fixture_allowed' => 'parallel'], ['fixture_allowed' => 5]);
        $denied = new ActiveToolSet($allowed->toolNames, ['fixture_allowed']);
        $inner = $this->createMock(ToolSetResolverInterface::class);
        $inner->expects($this->exactly(5))->method('resolve')->willReturnCallback(static function (string $ref, ?int $turn, ?string $run) use ($registrar, $allowed, $denied): ActiveToolSet {
            self::assertSame(3, $turn);
            if ('scoped' === $run) {
                $registrar->registerUsingCatalogFrom($run, $run);
            }

            return 'denied' === $ref ? $denied : $allowed;
        });
        $resolver = new McpDiscoveryToolSetResolver($inner, $container->get(McpDiscoveryService::class));
        foreach ([null, '', 'no-catalog'] as $run) {
            $this->assertSame($allowed, $resolver->resolve('allowed', 3, $run));
        }
        $projected = $resolver->resolve('allowed', 3, 'scoped');
        $this->assertSame(['code_mode'], $projected->toolNames);
        $this->assertSame($allowed->allowListNames, $projected->allowListNames);
        $this->assertSame($allowed->executionModes, $projected->executionModes);
        $this->assertSame($allowed->timeoutSeconds, $projected->timeoutSeconds);
        $this->assertStringNotContainsString('fixture_denied', $projected->modelContext ?? '');
        $this->assertSame($denied, $resolver->resolve('denied', 3, 'scoped'));
    }
}
