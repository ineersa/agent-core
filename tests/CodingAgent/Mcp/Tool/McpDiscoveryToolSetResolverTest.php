<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Mcp\Tool;

use Ineersa\AgentCore\Application\Tool\StackToolExecutionContextAccessor;
use Ineersa\AgentCore\Contract\Tool\ActiveToolSet;
use Ineersa\AgentCore\Contract\Tool\ToolSetResolverInterface;
use Ineersa\CodingAgent\Extension\ChildRunExtensionAllowlistReaderInterface;
use Ineersa\CodingAgent\Extension\ExtensionToolHandlerAdapter;
use Ineersa\CodingAgent\Mcp\Tool\McpDiscoveryToolSetResolver;
use Ineersa\CodingAgent\Mcp\Tool\McpToolHandlerFactory;
use Ineersa\CodingAgent\Mcp\Tool\McpToolInvoker;
use Ineersa\CodingAgent\Tool\ToolRegistry;
use Ineersa\Hatfield\ExtensionApi\Tool\ExtensionToolHandlerInterface;
use PHPUnit\Framework\TestCase;

final class McpDiscoveryToolSetResolverTest extends TestCase
{
    private const array ALL = ['read', 'edit', 'code_mode', 'ask_human', 'schedule', 'session_store', 'fixture_echo', 'fixture_extension', 'subagent', 'memory_search'];

    public function testCodeModeShowsOnlyDirectToolsAndAllowsOnlyToolsWithARole(): void
    {
        $active = new ActiveToolSet(self::ALL, self::ALL, ['read' => 'parallel'], ['fixture_echo' => 5]);
        $switched = new McpDiscoveryToolSetResolver($this->inner($active), $this->registry())->resolve('toolset:run:7:turn:3', 3, '7');

        $this->assertSame(['code_mode', 'ask_human', 'schedule', 'subagent'], $switched->toolNames);
        // Direct tools, tools with a function and MCP tools stay executable, and extension
        // tools for their extensions; edit, a built-in with no role in code mode, does not.
        $this->assertSame(['read', 'code_mode', 'ask_human', 'schedule', 'session_store', 'fixture_echo', 'fixture_extension', 'subagent', 'memory_search'], $switched->allowListNames);
        $this->assertSame($active->executionModes, $switched->executionModes);
        $this->assertSame($active->timeoutSeconds, $switched->timeoutSeconds);
    }

    /** An extension's own invocation resolves 'registered': it keeps every tool of the run, edit included. */
    public function testAnExtensionInvocationKeepsEveryToolWhileCodeModeIsOn(): void
    {
        $active = new ActiveToolSet(self::ALL, self::ALL);
        $registered = new McpDiscoveryToolSetResolver($this->inner($active), $this->registry())->resolve('registered', 3, '7');

        $this->assertSame(self::ALL, $registered->allowListNames);
        $this->assertSame(['code_mode', 'ask_human', 'schedule', 'subagent'], $registered->toolNames, 'The surface still switches.');
    }

    public function testWithoutCodeModeTheSurfaceAndAllowlistAreUnchanged(): void
    {
        $withoutCodeMode = new ActiveToolSet(['read', 'edit', 'fixture_extension'], ['read', 'edit', 'fixture_extension']);
        $this->assertSame($withoutCodeMode, new McpDiscoveryToolSetResolver($this->inner($withoutCodeMode), $this->registry())->resolve('registered'));

        // A child scope that denies code_mode keeps its normal surface too.
        $denied = new ActiveToolSet(['read', 'edit', 'code_mode'], ['read', 'edit']);
        $this->assertSame($denied, new McpDiscoveryToolSetResolver($this->inner($denied), $this->registry())->resolve('registered'));
    }

    private function registry(): ToolRegistry
    {
        $registry = new ToolRegistry();
        $handler = new \stdClass();
        foreach (['read', 'session_store', 'memory_search'] as $name) {
            $registry->registerTool($name, 'Fixture.', $handler, $name, runtimeDefinition: 'function '.$name.'() ');
        }
        foreach (['edit', 'code_mode', 'ask_human', 'schedule', 'subagent'] as $name) {
            $registry->registerTool($name, 'Fixture.', $handler, $name);
        }
        $extension = new ExtensionToolHandlerAdapter($this->createStub(ExtensionToolHandlerInterface::class), new StackToolExecutionContextAccessor(), $this->createStub(ChildRunExtensionAllowlistReaderInterface::class));
        $registry->registerTool('fixture_extension', 'Fixture.', $extension, 'fixture_extension');
        $invoker = (new \ReflectionClass(McpToolInvoker::class))->newInstanceWithoutConstructor();
        $registry->addDynamicTool('fixture_echo', 'Fixture.', (new McpToolHandlerFactory($invoker))->create('fixture', 'echo'), ['type' => 'object']);

        return $registry;
    }

    private function inner(ActiveToolSet $active): ToolSetResolverInterface
    {
        $inner = $this->createStub(ToolSetResolverInterface::class);
        $inner->method('resolve')->willReturn($active);

        return $inner;
    }
}
