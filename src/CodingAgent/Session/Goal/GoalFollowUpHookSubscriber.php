<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Session\Goal;

use Ineersa\AgentCore\Contract\Extension\EssentialAfterTurnHookInterface;
use Ineersa\AgentCore\Domain\Command\CoreCommandKind;
use Ineersa\AgentCore\Domain\Coordination\DispatchCoordinationMessageDTO;
use Ineersa\AgentCore\Domain\Event\RunEventTypeEnum;
use Ineersa\AgentCore\Domain\Extension\AfterTurnCommitHookContext;
use Ineersa\AgentCore\Domain\Message\ApplyCommand;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\CodingAgent\Entity\BackgroundCompletionReceiptRepository;
use Ineersa\CodingAgent\Entity\HatfieldSessionRepository;
use Ineersa\CodingAgent\Session\Event\RunEventPublishedEvent;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/** Use the existing durable follow-up path, only at a real main exchange end. */
final class GoalFollowUpHookSubscriber implements EssentialAfterTurnHookInterface
{
    public const string FOLLOW_UP = 'A session goal remains. Call get_goal first: if it has been cleared, stop; if changed, use the current objective. Verify the entire current goal against current evidence. If achieved, call clear_goal with the exact verified objective and report the evidence; if cleared is false, re-evaluate the current goal. Otherwise continue the necessary work with the existing tools and follow-up/completion facilities. A final answer alone is not goal completion. Do not invent a replacement goal.';
    public const string PURSUIT_RULES = 'ask_human is unavailable. You must continue without clarification interruptions: do not ask questions in final responses or merely wait for user input. Inspect available evidence, choose reasonable implementation details within existing authorization, and pursue other unblocked goal work. Do not assume new authorization, expand scope, bypass approval, or claim false completion. Do not repeatedly restate blockers or reread the goal without doing work.';

    private const EMPTY_ACTIVITY = ['streak' => 0, 'automatic' => false, 'manual' => false, 'otherTool' => false, 'llm' => false];

    /** @var array<string, array{streak: int, automatic: bool, manual: bool, otherTool: bool, llm: bool}> */
    private array $activity = [];

    public function __construct(
        private readonly HatfieldSessionRepository $sessions,
        private readonly BackgroundCompletionReceiptRepository $backgroundCompletions,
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
        // Preview this batch without changing the summary of published activity.
        $activity = $this->activity[$context->runId] ?? self::EMPTY_ACTIVITY;
        foreach ($context->events as $index => $event) {
            if (RunEventTypeEnum::AgentEnd->value !== $event->type || 'completed' !== ($event->payload['reason'] ?? null)) {
                $activity = $this->observeActivity($activity, $event->type, $event->payload);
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
            // Stable command identity, not a prediction of the allocated sequence.
            $stepId = 'goal-follow-up-'.($predecessorSequence + $index + 1);
            $text = $this->isReadOnlyAutomatic($activity) && $activity['streak'] >= 2
                ? 'The session goal was paused after three automatic exchanges without progress. Stop pursuing the goal: do not call tools, clear the goal, or schedule more work for it. Wait for an explicit user resume before pursuing it again. ask_human is unavailable; do not ask a question.'
                : self::FOLLOW_UP.' '.self::PURSUIT_RULES;

            return [new DispatchCoordinationMessageDTO(new ApplyCommand(
                runId: $context->runId, turnNo: 0, stepId: $stepId, attempt: 1,
                idempotencyKey: hash('sha256', $context->runId.'|'.$stepId),
                kind: CoreCommandKind::FollowUp,
                payload: ['message' => [
                    'role' => 'user',
                    'content' => [['type' => 'text', 'text' => $text]],
                    'metadata' => ['system_reminder' => true],
                ]],
            ))];
        }

        return [];
    }

    #[AsEventListener]
    public function onPublished(RunEventPublishedEvent $published): void
    {
        $event = $published->event;
        // Persistent session IDs are numeric; child execution IDs are not.
        if (!ctype_digit($event->runId)) {
            return;
        }
        $previous = $this->activity[$event->runId] ?? self::EMPTY_ACTIVITY;
        $activity = $this->observeActivity($previous, $event->type, $event->payload);
        if (self::EMPTY_ACTIVITY === $activity) {
            unset($this->activity[$event->runId]);
        } else {
            $this->activity[$event->runId] = $activity;
        }

        if (RunEventTypeEnum::AgentEnd->value !== $event->type || 'completed' !== ($event->payload['reason'] ?? null)
            || $previous['streak'] < 2 || !$this->isReadOnlyAutomatic($previous)) {
            return;
        }
        $goal = $this->sessions->goalState($event->runId);
        if (null !== $goal && !$goal['paused'] && !$this->backgroundCompletions->hasOutstandingWork($event->runId)) {
            // Published events arrive after canonical commit and before the prepared follow-up is sent.
            $this->sessions->pauseGoal($event->runId, $goal['objective']);
        }
    }

    /** @param array<string, mixed> $payload */
    private static function isAutomatic(string $kind, array $payload): bool
    {
        return CoreCommandKind::FollowUp === $kind && true === ($payload['message']['metadata']['system_reminder'] ?? null);
    }

    /**
     * @param array{streak: int, automatic: bool, manual: bool, otherTool: bool, llm: bool} $activity
     * @param array<string, mixed>                                                          $payload
     *
     * @return array{streak: int, automatic: bool, manual: bool, otherTool: bool, llm: bool}
     */
    private function observeActivity(array $activity, string $type, array $payload): array
    {
        if (RunEventTypeEnum::RunStarted->value === $type || RunEventTypeEnum::HistoryTailDiscarded->value === $type
            || (RunEventTypeEnum::HistoryPositionSet->value === $type && 'continue' !== ($payload['reason'] ?? null))) {
            return self::EMPTY_ACTIVITY;
        }
        if (RunEventTypeEnum::AgentEnd->value === $type) {
            // A third strike is the end of this pursuit. No strike survives
            // an explicit resume, whose ordinary input also resets the count.
            $streak = 'completed' === ($payload['reason'] ?? null) && $this->isReadOnlyAutomatic($activity) && $activity['streak'] < 2
                ? $activity['streak'] + 1 : 0;

            return ['streak' => $streak] + self::EMPTY_ACTIVITY;
        }
        if (RunEventTypeEnum::LlmStepCompleted->value === $type) {
            $activity['llm'] = true;
        }
        if (RunEventTypeEnum::ToolExecutionStart->value === $type && 'get_goal' !== ($payload['tool_name'] ?? null)) {
            $activity['otherTool'] = true;
        }
        if (RunEventTypeEnum::AgentCommandApplied->value === $type) {
            $kind = $payload['kind'] ?? '';
            if (self::isAutomatic((string) $kind, $payload)) {
                $activity['automatic'] = true;
            } elseif (CoreCommandKind::HumanResponse === $kind || (isset($payload['message'])
                && !(CoreCommandKind::AppendMessage === $kind && true === ($payload['message']['metadata']['system_reminder'] ?? null)))) {
                $activity['manual'] = true;
                $activity['streak'] = 0;
            }
        }

        return $activity;
    }

    /** @param array{streak: int, automatic: bool, manual: bool, otherTool: bool, llm: bool} $activity */
    private function isReadOnlyAutomatic(array $activity): bool
    {
        return $activity['automatic'] && $activity['llm'] && !$activity['manual'] && !$activity['otherTool'];
    }
}
