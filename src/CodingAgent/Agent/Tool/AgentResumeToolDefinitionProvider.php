<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Agent\Tool;

use Ineersa\AgentCore\Domain\Tool\ToolExecutionMode;
use Ineersa\CodingAgent\Tool\HatfieldToolProviderInterface;
use Ineersa\CodingAgent\Tool\ToolDefinitionDTO;

/**
 * Lightweight permanent-tool provider for `agent_resume`.
 */
final class AgentResumeToolDefinitionProvider implements HatfieldToolProviderInterface
{
    public function __construct(
        private readonly AgentResumeToolHandler $handler,
    ) {
    }

    public function definition(): ToolDefinitionDTO
    {
        return new ToolDefinitionDTO(
            name: AgentResumeToolHandler::NAME,
            description: AgentResumeToolHandler::DESCRIPTION_TEMPLATE,
            handler: $this->handler,
            executionMode: ToolExecutionMode::Parallel,
            timeoutSeconds: null,
            promptLine: 'agent_resume artifact_id=<id>|agent_run_id=<uuid> task=<text> — continue an existing terminal subagent',
        );
    }
}
