<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Runtime\Controller\CommandHandler;

use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\AgentCore\Tests\Support\TestMessageBus;
use Ineersa\CodingAgent\Mcp\McpSessionLifecycleDispatcher;
use Ineersa\CodingAgent\Mcp\Message\McpRefreshCatalogCommand;
use Ineersa\CodingAgent\Runtime\Controller\CommandHandler\McpRefreshHandler;
use Ineersa\CodingAgent\Runtime\Controller\Event\ControllerCommandEvent;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeCommand;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEvent;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventTypeEnum;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Validation;

/**
 * Thesis: JSONL mcp_refresh dispatches McpRefreshCatalogCommand; missing runId emits protocol.error.
 */
#[CoversClass(McpRefreshHandler::class)]
final class McpRefreshHandlerTest extends TestCase
{
    public function testMcpRefreshDispatchesRefreshCatalogCommand(): void
    {
        $bus = new TestMessageBus();
        $handler = new McpRefreshHandler(
            new McpSessionLifecycleDispatcher($bus, new TestLogger()),
            Validation::createValidator(),
            new TestLogger(),
        );

        $emitted = [];
        $emit = static function (RuntimeEvent $event) use (&$emitted): void {
            $emitted[] = $event;
        };

        $handler(new ControllerCommandEvent(
            new RuntimeCommand(id: 'cmd_mcp_1', type: 'mcp_refresh', runId: 'run-42', payload: ['serverName' => 'browser']),
            $emit,
        ));

        $this->assertCount(1, $bus->messages);
        $this->assertInstanceOf(McpRefreshCatalogCommand::class, $bus->messages[0]);
        $this->assertSame('run-42', $bus->messages[0]->runId);
        $this->assertSame('browser', $bus->messages[0]->serverName);
        $this->assertSame('cmd_mcp_1', $bus->messages[0]->correlationId);
        $this->assertSame([], $emitted);
    }

    public function testEmitsProtocolErrorWhenRunIdMissing(): void
    {
        $bus = new TestMessageBus();
        $handler = new McpRefreshHandler(
            new McpSessionLifecycleDispatcher($bus, new TestLogger()),
            Validation::createValidator(),
            new TestLogger(),
        );

        $emitted = [];
        $emit = static function (RuntimeEvent $event) use (&$emitted): void {
            $emitted[] = $event;
        };

        $handler(new ControllerCommandEvent(
            new RuntimeCommand(id: 'cmd_mcp_2', type: 'mcp_refresh', runId: ''),
            $emit,
        ));

        $this->assertSame([], $bus->messages);
        $this->assertCount(1, $emitted);
        $this->assertSame(RuntimeEventTypeEnum::ProtocolError->value, $emitted[0]->type);
        $this->assertStringContainsString('mcp_refresh requires runId', (string) ($emitted[0]->payload['error'] ?? ''));
    }

    #[DataProvider('malformedPayloads')]
    public function testRejectsMalformedServerName(array $payload): void
    {
        $bus = new TestMessageBus();
        $handler = new McpRefreshHandler(
            new McpSessionLifecycleDispatcher($bus, new TestLogger()),
            Validation::createValidator(),
            new TestLogger(),
        );

        $emitted = [];
        $emit = static function (RuntimeEvent $event) use (&$emitted): void {
            $emitted[] = $event;
        };

        $handler(new ControllerCommandEvent(
            new RuntimeCommand(id: 'cmd_mcp_2', type: 'mcp_refresh', runId: 'run-42', payload: $payload),
            $emit,
        ));

        $this->assertSame([], $bus->messages);
        $this->assertCount(1, $emitted);
        $this->assertSame(RuntimeEventTypeEnum::ProtocolError->value, $emitted[0]->type);
        $this->assertStringContainsString('mcp_refresh', (string) ($emitted[0]->payload['error'] ?? ''));
    }

    public static function malformedPayloads(): iterable
    {
        yield 'wrong type' => [['serverName' => 42]];
        yield 'wrong key' => [['server_name' => 'browser']];
        yield 'list' => [['browser']];
    }
}
