<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tool;

use Ineersa\AgentCore\Application\Tool\StackToolExecutionContextAccessor;
use Ineersa\CodingAgent\Session\Goal\DTO\GoalObjectiveDTO;
use Ineersa\CodingAgent\Session\Goal\GoalFollowUpHookSubscriber;
use Ineersa\CodingAgent\Session\Goal\SessionGoalService;
use Symfony\AI\Agent\Toolbox\Attribute\MapToolArguments;

final readonly class SetGoalTool implements HatfieldToolProviderInterface
{
    public function __construct(private SessionGoalService $goals, private StackToolExecutionContextAccessor $context, private ToolRuntime $runtime)
    {
    }

    /** @return array{goal: ?string, pursuit_instructions?: string} */
    public function __invoke(#[MapToolArguments] GoalObjectiveDTO $arguments): array
    {
        return $this->runtime->run(function () use ($arguments): array {
            $runId = $this->context->current()?->runId() ?? '';
            $goal = $this->goals->set($runId, $arguments->objective);

            return ['goal' => $goal, ...($this->goals->isPaused($runId) ? [] : ['pursuit_instructions' => GoalFollowUpHookSubscriber::PURSUIT_RULES])];
        });
    }

    public function definition(): ToolDefinitionDTO
    {
        return new ToolDefinitionDTO(
            name: 'set_goal',
            description: 'Set or replace the persistent main-session goal only on an explicit user request. Do not invent goals from ordinary tasks.',
            handler: $this,
            promptLine: 'set_goal objective — set the main-session goal only when explicitly requested by the user',
            mainOnly: true,
        );
    }
}
