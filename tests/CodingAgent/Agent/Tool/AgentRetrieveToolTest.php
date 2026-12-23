<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Agent\Tool;

use Ineersa\AgentCore\Application\Tool\StackToolExecutionContextAccessor;
use Ineersa\AgentCore\Application\Tool\ToolContext;
use Ineersa\AgentCore\Contract\Hook\NullCancellationToken;
use Ineersa\AgentCore\Contract\Tool\ToolCallException;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\AgentCore\Domain\Tool\ToolExecutionMode;
use Ineersa\CodingAgent\Agent\Artifact\AgentArtifactStatusEnum;
use Ineersa\CodingAgent\Agent\Artifact\AgentRetrieveArgumentsDTO;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Launch\DeferredSubagentBatchChildIntentDTO;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Deferred\DeferredChildRunLifecycleProjectionDTO;
use Ineersa\CodingAgent\Agent\Tool\AgentRetrieveTool;
use Ineersa\CodingAgent\Entity\DeferredSubagentBatchRepository;
use Ineersa\CodingAgent\Tests\Support\ChildRunFixture;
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
        $agentId = ChildRunFixture::create($c, 'retrieve-parent', 'agent_busy', 'retrieve-child')->agentId;
        $batches = $c->get(DeferredSubagentBatchRepository::class);
        $batch = $batches->findLatestOfChild('retrieve-child');
        $batches->applyBatchChildLifecycleProjection($batch->lifecycleId, new DeferredChildRunLifecycleProjectionDTO(RunStatus::Running, 1, 1, 'model', 'medium'), 1, 1);
        $context = new ToolContext('retrieve-parent', 1, 'retrieve', AgentRetrieveTool::NAME, new NullCancellationToken(), null);
        $tool = $c->get(AgentRetrieveTool::class);
        $this->assertNotNull($agentId);
        $retrieve = static fn () => $c->get(StackToolExecutionContextAccessor::class)->with($context, static fn () => $tool(new AgentRetrieveArgumentsDTO(agent_id: $agentId)));
        $pending = $retrieve();
        $this->assertSame('', $pending->structuredContent['handoff']);
        $this->assertStringContainsString('Do not poll', $pending->content[0]['text']);
        ChildRunFixture::settle($c, 'retrieve-child', AgentArtifactStatusEnum::Completed, 'Previous result');
        $this->assertStringNotContainsString('Do not poll', $retrieve()->content[0]['text']);
        $batches->reserveBatch('resume', 'retrieve-parent', 2, 'resume', 0, new \DateTimeImmutable('+1 hour'), new DeferredSubagentBatchChildIntentDTO('retrieve-child', 'agent_busy', 'scout', 'more', 'model', 'medium', resumeAfterSequence: 1));
        $running = $retrieve();
        $this->assertSame('running', $running->structuredContent['status']);
        $this->assertStringContainsString('Previous result', $running->content[0]['text']);
    }

    public function testInvokeRejectsWithoutToolContext(): void
    {
        $tool = self::getContainer()->get(AgentRetrieveTool::class);

        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('requires an active parent run context');
        $tool->__invoke(new AgentRetrieveArgumentsDTO(agent_id: 'otter-0001'));
    }
}
