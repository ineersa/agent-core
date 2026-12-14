<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Agent\Tool;

use Ineersa\AgentCore\Application\Tool\StackToolExecutionContextAccessor;
use Ineersa\AgentCore\Application\Tool\ToolContext;
use Ineersa\AgentCore\Contract\Hook\NullCancellationToken;
use Ineersa\AgentCore\Contract\Tool\ToolCallException;
use Ineersa\AgentCore\Domain\Tool\ToolExecutionMode;
use Ineersa\CodingAgent\Agent\Artifact\AgentArtifactRegistry;
use Ineersa\CodingAgent\Agent\Artifact\AgentArtifactStatusEnum;
use Ineersa\CodingAgent\Agent\Artifact\AgentRetrieveArgumentsDTO;
use Ineersa\CodingAgent\Agent\Tool\AgentRetrieveTool;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(AgentRetrieveTool::class)]
final class AgentRetrieveToolTest extends IsolatedKernelTestCase
{
    public function testDefinitionHasCorrectNameAndSchema(): void
    {
        $tool = self::getContainer()->get(AgentRetrieveTool::class);
        $def = $tool->definition();

        $this->assertSame('agent_retrieve', $def->name);
        // Typed DTO tool: schema is generated natively from
        // AgentRetrieveArgumentsDTO (parametersJsonSchema === null routes
        // through the native factory).
        $this->assertNull($def->parametersJsonSchema);
        $this->assertSame(
            'agent_retrieve agent_id=<agent_id> [mode] [limit=N] — retrieve a subagent artifact',
            $def->promptLine,
        );
        $this->assertSame([], $def->promptGuidelines);
        $this->assertSame(AgentRetrieveTool::DESCRIPTION, $def->description);
        $this->assertSame(ToolExecutionMode::Sequential, $def->executionMode);
    }

    public function testRunningChildWithNoHandoffExplainsAutomaticDeliveryWithoutReplacingArchivedContent(): void
    {
        $c = self::getContainer();
        $registry = $c->get(AgentArtifactRegistry::class);
        $registry->create('retrieve-parent', 'agent_busy', 'retrieve-child', 'scout');
        $registry->update('retrieve-parent', 'agent_busy', status: AgentArtifactStatusEnum::Running);
        $context = new ToolContext('retrieve-parent', 1, 'retrieve', AgentRetrieveTool::NAME, new NullCancellationToken(), null);
        $tool = $c->get(AgentRetrieveTool::class);
        $agentId = $registry->agentIdOf('retrieve-parent', 'agent_busy');
        $this->assertNotNull($agentId);
        $retrieve = static fn () => $c->get(StackToolExecutionContextAccessor::class)->with($context, static fn () => $tool(new AgentRetrieveArgumentsDTO(agent_id: $agentId)));
        $pending = $retrieve();
        $this->assertSame('', $pending->structuredContent['handoff']);
        $this->assertStringContainsString('Do not poll', $pending->content[0]['text']);
        $registry->update('retrieve-parent', 'agent_busy', status: AgentArtifactStatusEnum::Completed);
        $this->assertStringNotContainsString('Do not poll', $retrieve()->content[0]['text']);
        $registry->update('retrieve-parent', 'agent_busy', status: AgentArtifactStatusEnum::Running, handoffContent: 'Previous result');
        $this->assertStringContainsString('Previous result', $retrieve()->content[0]['text']);
    }

    public function testInvokeRejectsWithoutToolContext(): void
    {
        $tool = self::getContainer()->get(AgentRetrieveTool::class);

        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('requires an active parent run context');
        $tool->__invoke(new AgentRetrieveArgumentsDTO(agent_id: 'otter-0001'));
    }
}
