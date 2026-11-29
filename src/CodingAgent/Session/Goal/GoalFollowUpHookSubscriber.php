<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Session\Goal;

use Ineersa\AgentCore\Contract\CommandConsumptionPolicyInterface;
use Ineersa\AgentCore\Contract\Extension\EssentialAfterTurnHookInterface;
use Ineersa\AgentCore\Domain\Command\CoreCommandKind;
use Ineersa\AgentCore\Domain\Command\DTO\CommandConsumptionDecisionDTO;
use Ineersa\AgentCore\Domain\Command\PendingCommand;
use Ineersa\AgentCore\Domain\Coordination\DispatchCoordinationMessageDTO;
use Ineersa\AgentCore\Domain\Event\RunEventTypeEnum;
use Ineersa\AgentCore\Domain\Extension\AfterTurnCommitHookContext;
use Ineersa\AgentCore\Domain\Message\ApplyCommand;
use Ineersa\AgentCore\Domain\Run\RunState;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\CodingAgent\Entity\BackgroundCompletionReceiptRepository;
use Ineersa\CodingAgent\Entity\HatfieldSessionRepository;
use Ineersa\CodingAgent\Runtime\InProcess\InMemoryRuntimeEventSink;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEvent;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventTypeEnum;
use Ineersa\CodingAgent\Runtime\Stream\StdoutRuntimeEventSink;
use Ineersa\CodingAgent\Session\Event\RunEventPublishedEvent;
use Ineersa\CodingAgent\Session\SessionRunEventStore;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/** Use the existing durable follow-up path, only at a real main exchange end. */
final class GoalFollowUpHookSubscriber implements EssentialAfterTurnHookInterface, CommandConsumptionPolicyInterface
{
    public const string FOLLOW_UP = 'A session goal remains. Call get_goal first: if it has been cleared, stop; if changed, use the current objective. Verify the entire current goal against current evidence. If achieved, call clear_goal with the exact verified objective and report the evidence; if cleared is false, re-evaluate the current goal. Otherwise continue the necessary work with the existing tools and follow-up/completion facilities. A final answer alone is not goal completion. Do not invent a replacement goal.';
    public const string PURSUIT_RULES = 'ask_human is unavailable. You must continue without clarification interruptions: do not ask questions in final responses or merely wait for user input. Inspect available evidence, choose reasonable implementation details within existing authorization, and pursue other unblocked goal work. Do not assume new authorization, expand scope, bypass approval, or claim false completion. Do not repeatedly restate blockers or reread the goal without doing work.';

    private const EMPTY_ACTIVITY = ['streak' => 0, 'automatic' => false, 'manual' => false, 'otherTool' => false, 'llm' => false];

    /** @var array<string, array{streak: int, automatic: bool, manual: bool, otherTool: bool, llm: bool}> */
    private array $activity = [];

    public function __construct(
        private readonly HatfieldSessionRepository $sessions,
        private readonly BackgroundCompletionReceiptRepository $backgroundCompletions,
        private readonly SessionRunEventStore $events,
        private readonly InMemoryRuntimeEventSink $sink,
        private readonly StdoutRuntimeEventSink $stdoutSink,
        #[Autowire('%env(bool:HATFIELD_CONSUMER_STDOUT_EVENTS)%')]
        private readonly bool $consumerStdoutEvents,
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
            if ($this->isReadOnlyAutomatic($activity) && $activity['streak'] >= 2) {
                return [];
            }

            return [new DispatchCoordinationMessageDTO(new ApplyCommand(
                runId: $context->runId, turnNo: 0, stepId: $stepId, attempt: 1,
                idempotencyKey: hash('sha256', $context->runId.'|'.$stepId),
                kind: CoreCommandKind::FollowUp,
                payload: ['message' => [
                    'role' => 'user',
                    'content' => [['type' => 'text', 'text' => self::FOLLOW_UP.' '.self::PURSUIT_RULES]],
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
        if (null === $goal || $goal['paused'] || $this->backgroundCompletions->hasOutstandingWork($event->runId)
            || !$this->sessions->pauseGoal($event->runId, $goal['objective'])) {
            return;
        }
        $notice = new RuntimeEvent(RuntimeEventTypeEnum::ModelNotification->value, $event->runId, 0, [
            'id' => 'goal-paused-'.$event->runId.'-'.$event->seq,
            'source' => 'runtime',
            'kind' => 'goal_paused',
            'severity' => 'info',
            'delivery' => 'transcript',
            'text' => 'Session goal paused after three automatic continuations without work beyond reading the goal. Use /goal resume to continue.',
            'metadata' => [],
        ]);
        ($this->consumerStdoutEvents ? $this->stdoutSink : $this->sink)->emit($notice);
    }

    public function prepare(RunState $state, PendingCommand $command): ?CommandConsumptionDecisionDTO
    {
        if (!self::isAutomatic($command->kind, $command->payload)) {
            return null;
        }
        $goal = $this->sessions->goalState($state->runId);
        if (null === $goal || $goal['paused']) {
            return new CommandConsumptionDecisionDTO('Goal continuation is no longer applicable.');
        }
        if ([] !== $state->pendingHumanInputRequests || $this->events->hasForwardTail($state->runId, $state->turnNo)) {
            return new CommandConsumptionDecisionDTO(defer: true);
        }

        return null;
    }

    /** @param array<string, mixed> $payload */
    public static function isAutomatic(string $kind, array $payload): bool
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
