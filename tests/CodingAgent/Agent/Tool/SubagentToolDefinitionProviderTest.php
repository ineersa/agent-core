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
        $this->assertStringContainsString('The call waits and returns its handoff', $def->description);

        $this->assertNull($def->parametersJsonSchema);
        $this->assertSame(ToolExecutionMode::Parallel, $def->executionMode);
        $this->assertStringContainsString('one subagent with agent and task', $def->description);
        $this->assertStringNotContainsString('"tasks"', $def->description);
        $this->assertStringContainsString('with backgrounded=true returns at once and the handoff arrives when the child finishes.', $def->description);
        $this->assertStringContainsString('agent_retrieve', $def->description);

        $this->assertSame([
            '{"agent":"...","task":"..."} launches one child; separate subagent calls in one turn run concurrently.',
            '"model" (provider/model) and "reasoning" override the agent definition\'s; a level the model lacks runs at its nearest supported level, and the result shows the model and level the child ran at.',
            'Children share the filesystem; concurrent writers to the same file or worktree can overwrite each other.',
            'Foreground calls return the handoff inline; background calls deliver it automatically. Responses over 50,000 characters return artifact references instead. agent_retrieve reads omitted handoffs, failures, metadata and history by Artifact ID.',
        ], $def->promptGuidelines);
    }
}
