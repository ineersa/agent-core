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
 * Decision rules belong in promptGuidelines; the schema is generated from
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
            promptGuidelines: [
                '{"agent":"...","task":"..."} launches one child; separate subagent calls in one turn run concurrently.',
                '"model" (provider/model) and "reasoning" override the agent definition\'s; a level the model lacks runs at its nearest supported level, and the result shows the model and level the child ran at.',
                'Children share the filesystem; concurrent writers to the same file or worktree can overwrite each other.',
                'Foreground calls return the handoff inline; background calls deliver it automatically. Responses over 50,000 characters return artifact references instead. agent_retrieve reads omitted handoffs, failures, metadata and history by Artifact ID.',
            ],
        );
    }
}
