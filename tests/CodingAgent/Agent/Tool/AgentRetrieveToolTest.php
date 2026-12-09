<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Agent\Tool;

use Ineersa\AgentCore\Contract\Tool\ToolCallException;
use Ineersa\AgentCore\Domain\Tool\ToolExecutionMode;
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
            'agent_retrieve artifact_id=<id>|agent_run_id=<uuid> [mode] [limit=N] — retrieve a subagent artifact',
            $def->promptLine,
        );
        $this->assertSame(
            [
                'Returns omitted handoffs, failure details, metadata, events and history for this session\'s children.',
                'Provide artifact_id and/or agent_run_id from the current parent session only; cross-parent retrieval is rejected.',
                'metadata: status, timestamps and counts, without raw message or tool output.',
                'events and history: bounded summaries; payloads and prompts are omitted by default.',
                'mode=handoff_history lists prior handoffs; handoff_id=<uuid> fetches one body. mode=handoff is the latest handoff only.',
                'debug takes relative artifact paths, not absolute filesystem paths.',
            ],
            $def->promptGuidelines,
        );
        $this->assertSame(ToolExecutionMode::Sequential, $def->executionMode);
    }

    public function testInvokeRejectsWithoutToolContext(): void
    {
        $tool = self::getContainer()->get(AgentRetrieveTool::class);

        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('requires an active parent run context');
        $tool->__invoke(new AgentRetrieveArgumentsDTO(artifact_id: 'agent_x'));
    }
}
