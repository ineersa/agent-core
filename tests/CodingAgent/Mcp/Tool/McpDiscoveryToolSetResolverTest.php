<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Mcp\Tool;

use Ineersa\AgentCore\Contract\Tool\ActiveToolSet;
use Ineersa\AgentCore\Contract\Tool\ToolSetResolverInterface;
use Ineersa\CodingAgent\Mcp\Tool\McpDiscoveryToolSetResolver;
use PHPUnit\Framework\TestCase;

final class McpDiscoveryToolSetResolverTest extends TestCase
{
    public function testCodeModeShowsOnlyDirectToolsAndKeepsAuthorization(): void
    {
        $all = ['read', 'code_mode', 'ask_human', 'schedule', 'session_store', 'fixture_echo', 'subagent', 'memory_search'];
        $active = new ActiveToolSet($all, $all, ['read' => 'parallel'], ['fixture_echo' => 5]);
        $switched = new McpDiscoveryToolSetResolver($this->inner($active))->resolve('registered', 3, 'run');

        $this->assertSame(['code_mode', 'ask_human', 'schedule', 'subagent'], $switched->toolNames);
        $this->assertSame($all, $switched->allowListNames);
        $this->assertSame($active->executionModes, $switched->executionModes);
        $this->assertSame($active->timeoutSeconds, $switched->timeoutSeconds);
    }

    public function testWithoutCodeModeTheSurfaceIsUnchanged(): void
    {
        $withoutCodeMode = new ActiveToolSet(['read', 'fixture_echo'], ['read', 'fixture_echo']);
        $this->assertSame($withoutCodeMode, new McpDiscoveryToolSetResolver($this->inner($withoutCodeMode))->resolve('registered'));

        // A child scope that denies code_mode keeps its normal surface too.
        $denied = new ActiveToolSet(['read', 'code_mode'], ['read']);
        $this->assertSame($denied, new McpDiscoveryToolSetResolver($this->inner($denied))->resolve('registered'));
    }

    private function inner(ActiveToolSet $active): ToolSetResolverInterface
    {
        $inner = $this->createStub(ToolSetResolverInterface::class);
        $inner->method('resolve')->willReturn($active);

        return $inner;
    }
}
