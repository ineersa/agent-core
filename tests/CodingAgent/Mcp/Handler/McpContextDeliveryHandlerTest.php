<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Mcp\Handler;

use Ineersa\AgentCore\Application\Pipeline\RunMessageProcessor;
use Ineersa\AgentCore\Contract\ActiveRunContextInterface;
use Ineersa\AgentCore\Contract\CommandStoreInterface;
use Ineersa\AgentCore\Contract\PreparedTransitionEventStoreInterface;
use Ineersa\AgentCore\Contract\Replay\RunStateRebuilderInterface;
use Ineersa\AgentCore\Contract\Tool\ActiveToolSet;
use Ineersa\AgentCore\Contract\Tool\ToolSetResolverInterface;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Domain\Message\AdvanceRun;
use Ineersa\AgentCore\Domain\Message\AgentMessage;
use Ineersa\AgentCore\Domain\Run\RunState;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\AgentCore\Tests\Support\PreparedEventStoreSeeder;
use Ineersa\CodingAgent\Mcp\Catalog\McpServerCatalogEntryDTO;
use Ineersa\CodingAgent\Mcp\Catalog\McpServerCatalogStatusEnum;
use Ineersa\CodingAgent\Mcp\Catalog\McpToolCatalogDTO;
use Ineersa\CodingAgent\Mcp\Catalog\McpToolCatalogStoreInterface;
use Ineersa\CodingAgent\Mcp\Catalog\McpToolDefinitionDTO;
use Ineersa\CodingAgent\Mcp\Config\McpConfigLoader;
use Ineersa\CodingAgent\Mcp\Context\McpContextBuilder;
use Ineersa\CodingAgent\Mcp\DTO\DeliverMcpContextDTO;
use Ineersa\CodingAgent\Mcp\Handler\McpContextDeliveryHandler;
use Ineersa\CodingAgent\Mcp\Tool\McpDiscoveryService;
use Ineersa\CodingAgent\Mcp\Tool\McpServerToolAvailability;
use Ineersa\CodingAgent\Mcp\Tool\McpToolRegistrar;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Tests\TestCase\PerMethodIsolatedKernelTestCase;
use Ineersa\CodingAgent\Tool\ToolRegistryInterface;

final class McpContextDeliveryHandlerTest extends PerMethodIsolatedKernelTestCase
{
    public function testLifecycleSnapshotsDeduplicateBeforeAndAfterConsumptionWithoutWakingIdleRun(): void
    {
        $container = self::getContainer();
        $registrar = $container->get(McpToolRegistrar::class);
        $resolver = $this->createStub(ToolSetResolverInterface::class);
        $resolver->method('resolve')->willReturnCallback(static function (string $ref, ?int $turn, ?string $run) use ($registrar): ActiveToolSet {
            $registrar->registerUsingCatalogFrom($run, $run);

            return new ActiveToolSet(['code_mode'], ['code_mode', 'fixture_search']);
        });
        $container->set(McpContextBuilder::class, new McpContextBuilder($resolver, $container->get(McpDiscoveryService::class), $registrar, $container->get(ToolRegistryInterface::class), $container->get(McpConfigLoader::class), $container->get(McpServerToolAvailability::class)));
        $run = $container->get(HatfieldSessionStore::class)->createSession('MCP lifecycle');
        $prefix = [new AgentMessage('system', [['type' => 'text', 'text' => 'Stable prefix']]), new AgentMessage('user', [['type' => 'text', 'text' => 'Original request']])];
        $events = $container->get(PreparedTransitionEventStoreInterface::class);
        PreparedEventStoreSeeder::appendMany($events, [
            RunEvent::forAppend($run, 0, 'run_started', ['payload' => ['messages' => array_map(static fn (AgentMessage $message): array => $message->toArray(), $prefix), 'metadata' => ['model' => 'test-model', 'session' => []]]]),
            RunEvent::forAppend($run, 0, 'agent_end', ['reason' => 'completed']),
        ]);
        $catalogs = $container->get(McpToolCatalogStoreInterface::class);
        $handler = $container->get(McpContextDeliveryHandler::class);
        $commands = $container->get(CommandStoreInterface::class);
        $runs = $container->get(ActiveRunContextInterface::class);
        $processor = $container->get(RunMessageProcessor::class);
        foreach (['Initial summary', 'Changed summary', null] as $index => $description) {
            $catalogs->write($run, new McpToolCatalogDTO(runId: $run, servers: null === $description ? [] : [
                'fixture' => new McpServerCatalogEntryDTO('fixture', 'stdio', McpServerCatalogStatusEnum::CONNECTED,
                    tools: [new McpToolDefinitionDTO('fixture_search', 'fixture', 'search', 'Search', [])], description: $description, discovery: 'codemode'),
            ]));
            $handler(new DeliverMcpContextDTO($run));
            $handler(new DeliverMcpContextDTO($run));
            $this->assertCount(1, $commands->pending($run), 'Repeated lifecycle delivery must not queue duplicate snapshots.');
            $this->assertTrue($commands->pending($run)[0]->payload['passive']);
            $state = $runs->requireLoaded($run);
            $processor->process('test', new AdvanceRun($run, $state->turnNo, 'drain-'.$index, 1, 'drain-'.$index));
            $state = $runs->requireLoaded($run);
            $this->assertSame(RunStatus::Completed, $state->status);
            $this->assertEquals($prefix, \array_slice($state->messages, 0, 2));
            $last = $state->messages[array_key_last($state->messages)];
            $this->assertTrue(McpContextBuilder::isSnapshot($last));
            $this->assertStringContainsString($description ?? 'No MCP servers', $last->content[0]['text']);
            $this->assertCount($index + 3, $state->messages);
            $handler(new DeliverMcpContextDTO($run));
            $this->assertSame([], $commands->pending($run));
            $cold = $container->get(RunStateRebuilderInterface::class)->rebuildIfStale(RunState::queued($run), $run)->rebuiltState;
            $this->assertEquals($state->messages, $cold->messages);
            $this->assertSame(RunStatus::Completed, $cold->status);
        }
        $this->assertSame([], $container->get('messenger.transport.llm')->getSent());
    }
}
