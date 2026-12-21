<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Tool;

use Ineersa\AgentCore\Contract\Tool\ActiveToolSet;
use Ineersa\AgentCore\Domain\Tool\ToolExecutionMode;
use Ineersa\CodingAgent\Tool\CodingAgentToolSetResolver;
use Ineersa\CodingAgent\Tool\ToolRegistry;
use PHPUnit\Framework\TestCase;

final class CodingAgentToolSetResolverTest extends TestCase
{
    public function testResolveReturnsAllToolNamesFromRegistry(): void
    {
        $resolver = new CodingAgentToolSetResolver($this->registry('read', 'write', 'bash'));
        $result = $resolver->resolve('toolset:run:abc:turn:1');

        $this->assertInstanceOf(ActiveToolSet::class, $result);
        $this->assertSame(['read', 'write', 'bash'], $result->toolNames);
        $this->assertSame(['read', 'write', 'bash'], $result->allowListNames);
        $this->assertSame(
            ['read' => 'sequential', 'write' => 'sequential', 'bash' => 'sequential'],
            $result->executionModes,
        );
    }

    public function testResolveReturnsEmptySetWhenNoToolsRegistered(): void
    {
        $resolver = new CodingAgentToolSetResolver(new ToolRegistry());
        $result = $resolver->resolve('toolset:run:abc:turn:1');

        $this->assertSame([], $result->toolNames);
        $this->assertSame([], $result->allowListNames);
        $this->assertSame([], $result->executionModes);
    }

    public function testResolveIgnoresTurnNoAndRunId(): void
    {
        $resolver = new CodingAgentToolSetResolver($this->registry('read'));
        $result = $resolver->resolve('toolset:run:x:turn:5', turnNo: 5, runId: 'x');

        $this->assertSame(['read'], $result->toolNames);
    }

    public function testResolveWithDifferentToolsRefStillReturnsSameSnapshot(): void
    {
        $resolver = new CodingAgentToolSetResolver($this->registry('read'));

        $result1 = $resolver->resolve('toolset:run:a:turn:1');
        $result2 = $resolver->resolve('toolset:run:b:turn:2');

        $this->assertSame(['read'], $result1->toolNames);
        $this->assertSame($result1->toolNames, $result2->toolNames);
    }

    public function testResolveIncludesExecutionModesFromToolDefinitions(): void
    {
        $registry = new ToolRegistry();
        $registry->registerTool(name: 'seq_tool', description: 'Sequential tool', handler: $this->dummyHandler(), promptLine: 'seq_tool: Sequential', parametersJsonSchema: []);
        $registry->registerTool(name: 'par_tool', description: 'Parallel tool', handler: $this->dummyHandler(), promptLine: 'par_tool: Parallel', parametersJsonSchema: [], executionMode: ToolExecutionMode::Parallel);

        $resolver = new CodingAgentToolSetResolver($registry);
        $result = $resolver->resolve('toolset:run:abc:turn:1');

        $this->assertSame(
            ['seq_tool' => 'sequential', 'par_tool' => 'parallel'],
            $result->executionModes,
        );
    }

    public function testResolveIncludesTimeoutSecondsFromToolDefinitions(): void
    {
        $registry = new ToolRegistry();
        $registry->registerTool(name: 'timed_tool', description: 'Timed', handler: $this->dummyHandler(), promptLine: 'timed_tool: Timed', parametersJsonSchema: [], timeoutSeconds: 75);
        $registry->registerTool(name: 'untimed_tool', description: 'Untimed', handler: $this->dummyHandler(), promptLine: 'untimed_tool: Untimed', parametersJsonSchema: []);

        $resolver = new CodingAgentToolSetResolver($registry);
        $result = $resolver->resolve('toolset:run:abc:turn:1');

        $this->assertSame(['timed_tool' => 75], $result->timeoutSeconds);
    }

    private function registry(string ...$names): ToolRegistry
    {
        $registry = new ToolRegistry();
        foreach ($names as $name) {
            $registry->registerTool(name: $name, description: $name, handler: $this->dummyHandler(), promptLine: $name.': '.$name, parametersJsonSchema: []);
        }

        return $registry;
    }

    private function dummyHandler(): object
    {
        return new class {
            public function __invoke(array $arguments = []): string
            {
                return 'handler result';
            }
        };
    }
}
