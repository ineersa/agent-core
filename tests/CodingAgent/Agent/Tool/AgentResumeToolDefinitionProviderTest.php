<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Agent\Tool;

use Ineersa\AgentCore\Application\Tool\StackToolExecutionContextAccessor;
use Ineersa\CodingAgent\Agent\Tool\AgentResumeToolDefinitionProvider;
use Ineersa\CodingAgent\Agent\Tool\AgentResumeToolHandler;
use Ineersa\CodingAgent\Tests\Tool\Support\NativeToolSchemaProbe;
use Ineersa\CodingAgent\Tool\ToolRuntime;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(AgentResumeToolDefinitionProvider::class)]
final class AgentResumeToolDefinitionProviderTest extends TestCase
{
    public function testDefinitionMentionsSubagentResumeWithoutWorkflowRequirements(): void
    {
        $accessor = new StackToolExecutionContextAccessor();
        $handler = new AgentResumeToolHandler($accessor, new ToolRuntime($accessor), static fn (): never => throw new \LogicException('Execution service is not used here.'));
        $definition = (new AgentResumeToolDefinitionProvider($handler))->definition();

        $this->assertSame(AgentResumeToolHandler::NAME, $definition->name);
        $this->assertStringContainsString('Resume a completed, failed or cancelled child', $definition->description);
        $this->assertStringContainsString('terminal subagent', $definition->promptLine);
        $this->assertSame([], $definition->promptGuidelines);
        $this->assertStringNotContainsString('update_task', $definition->description);
    }

    public function testResumeOffersNoModelOrReasoningChoice(): void
    {
        $accessor = new StackToolExecutionContextAccessor();
        $handler = new AgentResumeToolHandler($accessor, new ToolRuntime($accessor), static fn (): never => throw new \LogicException('Execution service is not used here.'));

        $properties = NativeToolSchemaProbe::for(new AgentResumeToolDefinitionProvider($handler))['properties'];

        // A resumed child keeps the model and level it ran on.
        $this->assertArrayNotHasKey('model', $properties);
        $this->assertArrayNotHasKey('reasoning', $properties);
    }
}
