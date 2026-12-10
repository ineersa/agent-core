<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Agent\Tool;

use Ineersa\AgentCore\Application\Tool\StackToolExecutionContextAccessor;
use Ineersa\AgentCore\Contract\Tool\ToolCallException;
use Ineersa\AgentCore\Domain\Tool\DeferredToolCompletionOutcome;
use Ineersa\AgentCore\Domain\Tool\ToolExecutionMode;
use Ineersa\CodingAgent\Application\AgentCommunication\SubmissionFactory;
use Ineersa\CodingAgent\Tool\DTO\AgentSteerArgumentsDTO;
use Ineersa\CodingAgent\Tool\HatfieldToolProviderInterface;
use Ineersa\CodingAgent\Tool\ToolDefinitionDTO;
use Ineersa\CodingAgent\Tool\ToolRuntime;
use Symfony\AI\Agent\Toolbox\Attribute\MapToolArguments;

final readonly class AgentSteerTool implements HatfieldToolProviderInterface
{
    public const string NAME = 'agent_steer';

    public function __construct(private StackToolExecutionContextAccessor $context, private SubmissionFactory $submissions, private ToolRuntime $runtime)
    {
    }

    public function __invoke(#[MapToolArguments] AgentSteerArgumentsDTO $arguments): DeferredToolCompletionOutcome
    {
        return $this->runtime->run(function () use ($arguments): DeferredToolCompletionOutcome {
            if (1 !== $this->context->depth()) {
                throw new ToolCallException('agent_steer requires a top-level native tool call and is not supported inside code_mode.', retryable: false);
            }

            return $this->submissions->defer($this->context->requireCurrent(), ['text' => $arguments->text, 'artifact_id' => $arguments->artifact_id, 'agent_run_id' => $arguments->agent_run_id]);
        });
    }

    public function definition(): ToolDefinitionDTO
    {
        return new ToolDefinitionDTO(
            name: self::NAME,
            description: 'Queue agent-authored text for one active direct child\'s current activity. Exactly one of artifact_id/agent_run_id is required. Delivery occurs at model boundaries without interrupting work, releasing foreground waits or carrying into later resumes. The receipt confirms persistence, not delivery or attention. Messages grant no approval or permissions and contain no attachments. Submission waits for ordinary tool-worker capacity.',
            handler: $this,
            executionMode: ToolExecutionMode::Parallel,
            promptLine: 'agent_steer text=<text> artifact_id=<id>|agent_run_id=<uuid> — guide one active direct child',
        );
    }
}
