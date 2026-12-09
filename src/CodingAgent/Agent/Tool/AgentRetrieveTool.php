<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Agent\Tool;

use HelgeSverre\Toon\Toon;
use Ineersa\AgentCore\Application\Tool\StackToolExecutionContextAccessor;
use Ineersa\AgentCore\Contract\Tool\ToolCallException;
use Ineersa\AgentCore\Domain\Tool\ToolExecutionMode;
use Ineersa\AgentCore\Domain\Tool\ToolResult;
use Ineersa\CodingAgent\Agent\Artifact\AgentArtifactRetrievalService;
use Ineersa\CodingAgent\Agent\Artifact\AgentRetrieveArgumentsDTO;
use Ineersa\CodingAgent\Tool\HatfieldToolProviderInterface;
use Ineersa\CodingAgent\Tool\ToolDefinitionDTO;
use Ineersa\CodingAgent\Tool\ToolRuntime;
use Symfony\AI\Agent\Toolbox\Attribute\MapToolArguments;

/**
 * Model-visible `agent_retrieve` tool for parent-scoped subagent artifacts.
 */
final class AgentRetrieveTool implements HatfieldToolProviderInterface
{
    public const string NAME = 'agent_retrieve';

    public const string DESCRIPTION = 'Retrieve a completed or failed subagent artifact handoff, metadata, or bounded event/history summary from the current parent session.';

    public function __construct(
        private readonly AgentArtifactRetrievalService $retrievalService,
        private readonly StackToolExecutionContextAccessor $contextAccessor,
        private readonly ToolRuntime $toolRuntime,
    ) {
    }

    public function __invoke(
        #[MapToolArguments]
        AgentRetrieveArgumentsDTO $arguments,
    ): ToolResult {
        return $this->toolRuntime->run(function () use ($arguments): ToolResult {
            $context = $this->contextAccessor->current();
            if (null === $context) {
                throw new ToolCallException('The agent_retrieve tool requires an active parent run context.', retryable: false);
            }

            $parentRunId = $context->runId();
            if ('' === $parentRunId) {
                throw new ToolCallException('agent_retrieve requires a valid parent run ID.', retryable: false);
            }

            $retrieval = $this->retrievalService->retrieve($parentRunId, $arguments);

            return new ToolResult($context->toolCallId(), $context->toolName(), [['type' => 'text', 'text' => Toon::encode($retrieval)]], structuredContent: $retrieval);
        });
    }

    public function definition(): ToolDefinitionDTO
    {
        return new ToolDefinitionDTO(
            name: self::NAME,
            description: self::DESCRIPTION,
            handler: $this,
            executionMode: ToolExecutionMode::Sequential,
            promptLine: 'agent_retrieve artifact_id=<id>|agent_run_id=<uuid> [mode] [limit=N] — retrieve a subagent artifact',
            promptGuidelines: [
                'Returns omitted handoffs, failure details, metadata, events and history for this session\'s children.',
                'Provide artifact_id and/or agent_run_id from the current parent session only; cross-parent retrieval is rejected.',
                'metadata: status, timestamps and counts, without raw message or tool output.',
                'events and history: bounded summaries; payloads and prompts are omitted by default.',
                'mode=handoff_history lists prior handoffs; handoff_id=<uuid> fetches one body. mode=handoff is the latest handoff only.',
                'debug takes relative artifact paths, not absolute filesystem paths.',
            ],
        );
    }
}
