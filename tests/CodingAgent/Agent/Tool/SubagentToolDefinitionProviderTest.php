<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Agent\Tool;

use Ineersa\AgentCore\Application\Tool\StackToolExecutionContextAccessor;
use Ineersa\AgentCore\Domain\Tool\ToolExecutionMode;
use Ineersa\CodingAgent\Agent\Tool\SubagentToolDefinitionProvider;
use Ineersa\CodingAgent\Agent\Tool\SubagentToolHandler;
use Ineersa\CodingAgent\Tool\ToolRuntime;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ServiceLocator;

final class SubagentToolDefinitionProviderTest extends TestCase
{
    public function testDefinitionDescribesSingleChildCallsWithoutToolExecutorTimeout(): void
    {
        $accessor = new StackToolExecutionContextAccessor();
        $handler = new SubagentToolHandler($accessor, new ToolRuntime($accessor), new ServiceLocator([]));
        $def = (new SubagentToolDefinitionProvider($handler))->definition();

        $this->assertNull($def->timeoutSeconds);
        $this->assertSame($handler, $def->handler);
        $this->assertNull($def->parametersJsonSchema);
        $this->assertSame(ToolExecutionMode::Parallel, $def->executionMode);
        $this->assertSame('Launch one child from an agent definition. Results identify its actual model and reasoning level.', $def->description);
        $this->assertSame([], $def->promptGuidelines);
    }
}
