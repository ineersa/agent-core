<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Mcp;

use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\AgentCore\Tests\Support\TestMessageBus;
use Ineersa\CodingAgent\Mcp\McpSessionLifecycleDispatcher;
use Ineersa\CodingAgent\Mcp\Message\McpInitializeSessionCommand;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(McpSessionLifecycleDispatcher::class)]
final class McpSessionLifecycleDispatcherTest extends TestCase
{
    private const array ECHO = [
        'name' => 'client-echo',
        'command' => 'php',
        'args' => ['server.php'],
        'env' => ['TOKEN' => 't'],
    ];

    /**
     * The MCP consumer that connected the servers a client gave can be replaced while the controller lives on. The
     * new process keeps nothing, and no file keeps them: the controller does, since it dispatched them, and
     * dispatches the initialize of each run that was given some again. A run that was given none is left alone.
     */
    public function testARunGivenServersIsInitializedAgainForAConsumerLaunchedInPlaceOfTheOneThatTookThem(): void
    {
        $bus = new TestMessageBus();
        $dispatcher = new McpSessionLifecycleDispatcher($bus, new TestLogger());

        $dispatcher->dispatchInitialize('run-with-servers', 'start_run', [self::ECHO]);
        $dispatcher->dispatchInitialize('run-without-servers', 'attach');

        $dispatcher->dispatchInitializeAgainForAReplacedConsumer();

        $this->assertSame([
            ['run-with-servers', 'start_run', [self::ECHO]],
            ['run-without-servers', 'attach', []],
            ['run-with-servers', 'worker_replaced', [self::ECHO]],
        ], array_map(
            static fn (McpInitializeSessionCommand $command): array => [$command->runId, $command->reason, $command->clientServers],
            $bus->messages,
        ));
    }
}
