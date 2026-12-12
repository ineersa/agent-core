<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Agent\Tool;

use HelgeSverre\Toon\Toon;
use Ineersa\AgentCore\Application\Tool\StackToolExecutionContextAccessor;
use Ineersa\AgentCore\Contract\Tool\ToolCallException;
use Ineersa\AgentCore\Domain\Tool\ToolExecutionMode;
use Ineersa\AgentCore\Domain\Tool\ToolResult;
use Ineersa\CodingAgent\Agent\Artifact\AgentArtifactRetrievalService;
use Ineersa\CodingAgent\Agent\Artifact\AgentArtifactStatusEnum;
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

    public const string DESCRIPTION = 'Retrieve this parent session\'s child artifacts. Background handoffs arrive automatically; do not poll for completion. Requires artifact_id and/or agent_run_id; both must identify the same child.';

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

            $text = Toon::encode($retrieval);
            if ('' === ($retrieval['handoff'] ?? null) && \in_array($retrieval['status'], [AgentArtifactStatusEnum::Pending->value, AgentArtifactStatusEnum::Running->value], true)) {
                $text .= "\nNo handoff yet. Background results arrive automatically. Do not poll; use mode=history only if you need a progress summary now.";
            }

            return new ToolResult($context->toolCallId(), $context->toolName(), [['type' => 'text', 'text' => $text]], structuredContent: $retrieval);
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
        );
    }
}
