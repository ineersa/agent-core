<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Mcp\Tool;

use Ineersa\AgentCore\Application\Pipeline\RunContextAppender;
use Ineersa\AgentCore\Application\Replay\RunStateReducer;
use Ineersa\AgentCore\Contract\Tool\ActiveToolSet;
use Ineersa\AgentCore\Contract\Tool\ToolSetResolverInterface;
use Ineersa\AgentCore\Domain\Event\EventFactory;
use Ineersa\AgentCore\Domain\Event\RunEventTypeEnum;
use Ineersa\AgentCore\Domain\Message\AgentMessage;
use Ineersa\AgentCore\Domain\Run\RunState;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\CodingAgent\Mcp\Catalog\McpServerCatalogEntryDTO;
use Ineersa\CodingAgent\Mcp\Catalog\McpServerCatalogStatusEnum;
use Ineersa\CodingAgent\Mcp\Catalog\McpToolCatalogDTO;
use Ineersa\CodingAgent\Mcp\Catalog\McpToolCatalogStoreInterface;
use Ineersa\CodingAgent\Mcp\Catalog\McpToolDefinitionDTO;
use Ineersa\CodingAgent\Mcp\Tool\McpDiscoveryService;
use Ineersa\CodingAgent\Mcp\Tool\McpRunContextContributor;
use Ineersa\CodingAgent\Mcp\Tool\McpToolRegistrar;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;

final class McpRunContextContributorTest extends IsolatedKernelTestCase
{
    public function testInitialRefreshRemovalAndReplayPreserveHistoryPrefix(): void
    {
        $container = self::getContainer();
        $store = $container->get(McpToolCatalogStoreInterface::class);
        $registrar = $container->get(McpToolRegistrar::class);
        $resolver = $this->createStub(ToolSetResolverInterface::class);
        $resolver->method('resolve')->willReturnCallback(static function (string $ref, ?int $turn, ?string $run) use ($registrar): ActiveToolSet {
            $registrar->registerUsingCatalogFrom($run, $run);

            return new ActiveToolSet(['code_mode'], ['code_mode', 'fixture_search']);
        });
        $contributor = new McpRunContextContributor($resolver, $container->get(McpDiscoveryService::class));
        $appender = new RunContextAppender([$contributor]);
        $state = new RunState('context-run', RunStatus::Running, messages: [
            new AgentMessage('system', [['type' => 'text', 'text' => 'Stable system prompt']]),
            new AgentMessage('user', [['type' => 'text', 'text' => 'Investigate']]),
        ]);
        $this->assertNull($contributor->contextMessage($state));
        $factory = new EventFactory();
        $history = [$factory->event($state->runId, 1, 0, RunEventTypeEnum::RunStarted->value, [
            'payload' => ['messages' => array_map(static fn (AgentMessage $message): array => $message->toArray(), $state->messages)],
        ])];
        $state = $state->with(['lastSeq' => 1]);
        foreach (['Initial summary', 'Refreshed summary'] as $summary) {
            $store->write($state->runId, new McpToolCatalogDTO(runId: $state->runId, servers: [
                'fixture' => new McpServerCatalogEntryDTO('fixture', 'stdio', McpServerCatalogStatusEnum::CONNECTED,
                    tools: [new McpToolDefinitionDTO('fixture_search', 'fixture', 'search', 'Search', [])],
                    description: $summary, discovery: 'codemode'),
            ]));
            $result = $appender->append($state);
            $this->assertCount(1, $result->eventSpecs);
            $this->assertSame($state->messages, \array_slice($result->state->messages, 0, \count($state->messages)));
            $this->assertStringContainsString($summary, $result->state->messages[array_key_last($result->state->messages)]->content[0]['text']);
            array_push($history, ...$factory->eventsFromSpecs($state->runId, $state->turnNo, $state->lastSeq + 1, $result->eventSpecs));
            $replayed = $container->get(RunStateReducer::class)->replay($state, $history);
            $this->assertEquals($result->state->messages, $replayed->messages);
            // A fresh contributor uses retained canonical messages, not process-local state.
            $fresh = new McpRunContextContributor($resolver, $container->get(McpDiscoveryService::class));
            $this->assertNull($fresh->contextMessage($replayed));
            $state = $replayed;
        }
        $store->write($state->runId, new McpToolCatalogDTO(runId: $state->runId));
        $removed = $appender->append($state);
        $this->assertCount(1, $removed->eventSpecs);
        $this->assertSame($state->messages, \array_slice($removed->state->messages, 0, \count($state->messages)));
        $this->assertStringContainsString('No MCP servers', $removed->state->messages[array_key_last($removed->state->messages)]->content[0]['text']);
        $this->assertNull($contributor->contextMessage($removed->state));
    }

    public function testDescriptionsRespectRunScopeAndCodeModeAvailability(): void
    {
        $container = self::getContainer();
        $store = $container->get(McpToolCatalogStoreInterface::class);
        $store->write('scoped', new McpToolCatalogDTO(runId: 'scoped', servers: [
            'fixture' => new McpServerCatalogEntryDTO('fixture', 'stdio', McpServerCatalogStatusEnum::CONNECTED,
                tools: [
                    new McpToolDefinitionDTO('fixture_public', 'fixture', 'public', 'Public', []),
                    new McpToolDefinitionDTO('fixture_secret', 'fixture', 'secret', 'Secret', []),
                ], description: 'Secret capability', discovery: 'codemode'),
        ]));
        $container->get(McpToolRegistrar::class)->registerUsingCatalogFrom('scoped', 'scoped');
        foreach ([
            new ActiveToolSet(['code_mode'], ['code_mode', 'fixture_public']),
            new ActiveToolSet(['code_mode'], ['code_mode']),
            new ActiveToolSet(['fixture_public'], ['fixture_public']),
            new ActiveToolSet(['code_mode'], ['fixture_public']),
        ] as $index => $active) {
            $resolver = $this->createStub(ToolSetResolverInterface::class);
            $resolver->method('resolve')->willReturn($active);
            $provider = new McpRunContextContributor($resolver, $container->get(McpDiscoveryService::class));
            $message = $provider->contextMessage(new RunState('scoped', RunStatus::Running));
            if (0 !== $index) {
                $this->assertNull($message);
                continue;
            }
            $this->assertNotNull($message);
            $this->assertSame('user-context', $message->role);
            $this->assertStringContainsString('fixture_public', $message->content[0]['text']);
            $this->assertStringNotContainsString('Secret', $message->content[0]['text']);
            $this->assertStringNotContainsString('fixture_secret', $message->content[0]['text']);
        }
    }
}
