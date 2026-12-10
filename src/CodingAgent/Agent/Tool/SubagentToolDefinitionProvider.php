<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Agent\Tool;

use Ineersa\AgentCore\Domain\Tool\ToolExecutionMode;
use Ineersa\CodingAgent\Tool\HatfieldToolProviderInterface;
use Ineersa\CodingAgent\Tool\ToolDefinitionDTO;

/**
 * Lightweight permanent-tool provider for `subagent`.
 *
 * Does not depend on SubagentExecutionService or the prompt/policy stack,
 * so ToolRegistry can seed definitions without a compile-time DI cycle.
 *
 * The description states the contract; the schema is generated from
 * SubagentArgumentsDTO. Both affect provider request cassette signatures.
 */
final class SubagentToolDefinitionProvider implements HatfieldToolProviderInterface
{
    public function __construct(
        private readonly SubagentToolHandler $handler,
    ) {
    }

    public function definition(): ToolDefinitionDTO
    {
        return new ToolDefinitionDTO(
            name: SubagentToolHandler::NAME,
            description: SubagentToolHandler::DESCRIPTION,
            handler: $this->handler,
            executionMode: ToolExecutionMode::Parallel,
            timeoutSeconds: null,
            promptLine: 'subagent — launch one interactive subagent; oversized handoffs return artifact references',
        );
    }
}
