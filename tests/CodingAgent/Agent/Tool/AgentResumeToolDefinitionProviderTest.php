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
use Symfony\Component\DependencyInjection\ServiceLocator;

#[CoversClass(AgentResumeToolDefinitionProvider::class)]
final class AgentResumeToolDefinitionProviderTest extends TestCase
{
    public function testDefinitionMentionsSubagentResumeWithoutWorkflowRequirements(): void
    {
        $accessor = new StackToolExecutionContextAccessor();
        $handler = new AgentResumeToolHandler($accessor, new ToolRuntime($accessor), new ServiceLocator([]));
        $definition = (new AgentResumeToolDefinitionProvider($handler))->definition();

        $this->assertSame(AgentResumeToolHandler::NAME, $definition->name);
        $this->assertStringContainsString('terminal subagent', $definition->description);
        $this->assertStringContainsString('with backgrounded=true returns at once and the handoff arrives when the child finishes.', $definition->description);
        $this->assertStringContainsString('terminal subagent', $definition->promptLine);
        $guidelines = implode("\n", $definition->promptGuidelines);
        $this->assertStringNotContainsString('checkout ownership', $guidelines);
        $this->assertStringNotContainsString('update_task', $guidelines);
    }

    public function testResumeOffersNoModelOrReasoningChoice(): void
    {
        $accessor = new StackToolExecutionContextAccessor();
        $handler = new AgentResumeToolHandler($accessor, new ToolRuntime($accessor), new ServiceLocator([]));

        $properties = NativeToolSchemaProbe::for(new AgentResumeToolDefinitionProvider($handler))['properties'];

        // A resumed child keeps the model and level it ran on.
        $this->assertArrayNotHasKey('model', $properties);
        $this->assertArrayNotHasKey('reasoning', $properties);
    }
}
