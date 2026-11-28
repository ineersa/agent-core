<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Session\Goal;

use Ineersa\AgentCore\Contract\Extension\EssentialAfterTurnHookInterface;
use Ineersa\AgentCore\Domain\Command\CoreCommandKind;
use Ineersa\AgentCore\Domain\Coordination\DispatchCoordinationMessageDTO;
use Ineersa\AgentCore\Domain\Coordination\DTO\DispatchLocalMetadataMessageDTO;
use Ineersa\AgentCore\Domain\Event\RunEventTypeEnum;
use Ineersa\AgentCore\Domain\Extension\AfterTurnCommitHookContext;
use Ineersa\AgentCore\Domain\Message\ApplyCommand;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\CodingAgent\Entity\BackgroundCompletionReceiptRepository;
use Ineersa\CodingAgent\Entity\HatfieldSessionRepository;
use Ineersa\CodingAgent\Session\Goal\DTO\PauseStalledGoalDTO;
use Ineersa\CodingAgent\Session\SessionRunEventStore;

/** Use the existing durable follow-up path, only at a real main exchange end. */
final readonly class GoalFollowUpHookSubscriber implements EssentialAfterTurnHookInterface
{
    public const string FOLLOW_UP = 'A session goal remains. Call get_goal first: if it has been cleared, stop; if changed, use the current objective. Verify the entire current goal against current evidence. If achieved, call clear_goal with the exact verified objective and report the evidence; if cleared is false, re-evaluate the current goal. Otherwise continue the necessary work with the existing tools and follow-up/completion facilities. A final answer alone is not goal completion. Do not invent a replacement goal.';
    public const string PURSUIT_RULES = 'ask_human is unavailable. You must continue without clarification interruptions: do not ask questions in final responses or merely wait for user input. Inspect available evidence, choose reasonable implementation details within existing authorization, and pursue other unblocked goal work. Do not assume new authorization, expand scope, bypass approval, or claim false completion. Do not repeatedly restate blockers or reread the goal without doing work.';

    public function __construct(
        private HatfieldSessionRepository $sessions,
        private BackgroundCompletionReceiptRepository $backgroundCompletions,
        private SessionRunEventStore $events,
    ) {
    }

    public function prepareAfterTurnCommit(AfterTurnCommitHookContext $context, int $predecessorSequence): array
    {
        if (null !== $context->runState->parentRunId || RunStatus::Completed->value !== $context->status) {
            return [];
        }
        // Standalone !shell commands also emit agent_end(completed), but are
        // not LLM exchanges and must not start goal pursuit.
        if (!\in_array(RunEventTypeEnum::LlmStepCompleted->value, array_column($context->events, 'type'), true)) {
            return [];
        }
        foreach ($context->events as $index => $event) {
            if (RunEventTypeEnum::AgentEnd->value !== $event->type || 'completed' !== ($event->payload['reason'] ?? null)) {
                continue;
            }
            if (null === ($goal = $this->sessions->goalState($context->runId)) || $goal['paused']) {
                return [];
            }
            // Ending an exchange can mean yielding to delegated work, not being
            // idle. Its native completion will wake main; do not compete with it.
            if ($this->backgroundCompletions->hasOutstandingWork($context->runId)) {
                return [];
            }
            // Prepared summaries have no assigned sequence yet. Derive the final
            // position from the verified predecessor and this batch's offset.
            $sequence = $predecessorSequence + $index + 1;
            $stepId = 'goal-follow-up-'.$sequence;
            $streak = $this->readOnlyStreak($context, $index, $predecessorSequence, $goal['objective']);
            if ($streak >= 3) {
                return [new DispatchLocalMetadataMessageDTO(new PauseStalledGoalDTO($context->runId, $goal['objective'], $index))];
            }

            return [new DispatchCoordinationMessageDTO(new ApplyCommand(
                runId: $context->runId, turnNo: 0, stepId: $stepId, attempt: 1,
                idempotencyKey: hash('sha256', $context->runId.'|'.$stepId),
                kind: CoreCommandKind::FollowUp,
                payload: ['message' => [
                    'role' => 'user',
                    'content' => [['type' => 'text', 'text' => self::FOLLOW_UP.' '.self::PURSUIT_RULES]],
                    'metadata' => ['system_reminder' => true, 'goal_objective' => $goal['objective'], 'goal_read_only_streak' => $streak],
                ]],
            ))];
        }

        return [];
    }

    private function readOnlyStreak(AfterTurnCommitHookContext $context, int $endIndex, int $predecessor, string $objective): int
    {
        $streak = 0;
        $events = function () use ($context, $endIndex, $predecessor): iterable {
            yield from array_reverse(\array_slice($context->events, 0, $endIndex));
            foreach ($this->events->reverseFor($context->runId) as $event) {
                if ($event->seq <= $predecessor) {
                    yield $event;
                }
            }
        };
        // Scan the whole exchange, not just its final LLM step. The admitted
        // reminder carries the preceding streak in canonical input evidence.
        foreach ($events() as $event) {
            if (\in_array($event->type, [RunEventTypeEnum::AgentEnd->value, RunEventTypeEnum::RunStarted->value, RunEventTypeEnum::HistoryTailDiscarded->value], true)) {
                break;
            }
            if (RunEventTypeEnum::ToolExecutionStart->value === $event->type && 'get_goal' !== ($event->payload['tool_name'] ?? null)) {
                return 0;
            }
            if (RunEventTypeEnum::AgentCommandApplied->value !== $event->type) {
                continue;
            }
            $message = $event->payload['message'] ?? null;
            if (null === $message && CoreCommandKind::HumanResponse !== ($event->payload['kind'] ?? null)) {
                continue;
            }
            $metadata = $message['metadata'] ?? [];
            if (CoreCommandKind::AppendMessage === ($event->payload['kind'] ?? null) && true === ($metadata['system_reminder'] ?? null)) {
                continue;
            }
            $previous = $metadata['goal_read_only_streak'] ?? null;
            if (0 !== $streak || $objective !== ($metadata['goal_objective'] ?? null) || !\is_int($previous) || $previous < 0 || $previous > 2) {
                return 0;
            }
            $streak = 1 + $previous;
        }

        return $streak;
    }
}
