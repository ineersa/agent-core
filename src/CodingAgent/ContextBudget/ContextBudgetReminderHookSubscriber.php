<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\ContextBudget;

use Ineersa\AgentCore\Contract\EventStoreInterface;
use Ineersa\AgentCore\Contract\Extension\EssentialAfterTurnHookInterface;
use Ineersa\AgentCore\Domain\Command\CoreCommandKind;
use Ineersa\AgentCore\Domain\Coordination\DispatchCoordinationMessageDTO;
use Ineersa\AgentCore\Domain\Event\RunEventTypeEnum;
use Ineersa\AgentCore\Domain\Extension\AfterTurnCommitEventSummary;
use Ineersa\AgentCore\Domain\Extension\AfterTurnCommitHookContext;
use Ineersa\AgentCore\Domain\Message\ApplyCommand;
use Ineersa\CodingAgent\Agent\Execution\RunStartedMetadataReader;
use Ineersa\CodingAgent\Config\Ai\HatfieldModelCatalog;
use Ineersa\CodingAgent\Config\AppConfig;
use Ineersa\CodingAgent\Config\ContextBudgetReminderConfig;
use Ineersa\CodingAgent\Extension\ChildRun\Metadata\RunStartedMetadataDTO;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Symfony\Component\Uid\Uuid;

/**
 * After-turn hook: queue one-shot wrap-up append messages when committed LLM
 * usage crosses context-budget thresholds.
 *
 * Uses only existing AgentCore surfaces (AfterTurnCommit, EventStore,
 * prepared ApplyCommand descriptors). No AgentCore reminder DTOs, markers, or
 * provider-injection fields.
 */
final readonly class ContextBudgetReminderHookSubscriber implements EssentialAfterTurnHookInterface
{
    public const string EARLY_TEXT = 'Context usage is already very high. Stop further exploration and do not start new delegated work. Finish now with the best concise final answer or handoff, including concrete findings, incomplete work, and next steps.';
    public const string URGENT_TEXT = 'Context is nearly exhausted. Stop further exploration and do not start new delegated work. Finish now with the best concise final answer or handoff, including concrete findings, incomplete work, and next steps.';

    public function __construct(
        private EventStoreInterface $eventStore,
        private ContextBudgetReminderConfig $config,
        private AppConfig $appConfig,
        private RunStartedMetadataReader $metadataReader,
        private HatfieldSessionStore $sessions,
    ) {
    }

    public function prepareAfterTurnCommit(AfterTurnCommitHookContext $context, int $predecessorSequence): array
    {
        if (null === $context->runState->parentRunId && $this->config->disableForMain) {
            return [];
        }
        // An isolated session's model receives the client's text and the prompt alone, never a reminder.
        if ($this->sessions->isIsolated($context->runId)) {
            return [];
        }

        $completion = $this->latestLlmStepCompletedInBatch($context->events);
        if (null === $completion) {
            return [];
        }

        $inputTokens = $this->positivePromptInputTokens($completion->payload['usage'] ?? null);
        if (null === $inputTokens) {
            return [];
        }

        $runStarted = $this->metadataReader->readRunStartedMetadata($context->runId);
        if ($this->remindersDisabledForRun($runStarted)) {
            return [];
        }

        $contextWindow = $this->resolveContextWindow($context, $runStarted);
        if (null === $contextWindow) {
            return [];
        }

        $remaining = $contextWindow - $inputTokens;
        if ($inputTokens < $this->config->earlyInputTokens
            && $remaining >= $this->config->urgentRemainingTokens) {
            return [];
        }

        $issued = $this->issuedReminderKeysAfterLatestCompaction($context->runId, $remaining < $this->config->urgentRemainingTokens);

        $earlyEligible = $inputTokens >= $this->config->earlyInputTokens
            && !\in_array('early', $issued, true)
            && !\in_array('urgent', $issued, true);

        $urgentEligible = $remaining < $this->config->urgentRemainingTokens
            && !\in_array('urgent', $issued, true);

        if (!$earlyEligible && !$urgentEligible) {
            return [];
        }

        // Both eligible on one response: send only urgent prose.
        $text = $urgentEligible ? self::URGENT_TEXT : self::EARLY_TEXT;
        $wrapped = self::wrapSystemReminder($text);

        $stepId = 'append_message-'.Uuid::v7()->toRfc4122();

        return [new DispatchCoordinationMessageDTO(
            new ApplyCommand(
                runId: $context->runId, turnNo: 0, stepId: $stepId, attempt: 1,
                idempotencyKey: hash('sha256', $context->runId.'|'.$stepId),
                kind: CoreCommandKind::AppendMessage,
                payload: ['message' => ['role' => 'user', 'content' => [['type' => 'text', 'text' => $wrapped]], 'metadata' => ['system_reminder' => true]]],
            ),
        )];
    }

    public static function wrapSystemReminder(string $text): string
    {
        return "<system-reminder>\n".trim($text)."\n</system-reminder>";
    }

    /**
     * @param list<AfterTurnCommitEventSummary> $events
     */
    private function latestLlmStepCompletedInBatch(array $events): ?AfterTurnCommitEventSummary
    {
        $found = null;
        foreach ($events as $event) {
            if (RunEventTypeEnum::LlmStepCompleted->value === $event->type) {
                $found = $event;
            }
        }

        return $found;
    }

    private function positivePromptInputTokens(mixed $usage): ?int
    {
        if (!\is_array($usage)) {
            return null;
        }

        $tokens = $usage['input_tokens'] ?? $usage['prompt_tokens'] ?? null;
        if (\is_int($tokens) && $tokens > 0) {
            return $tokens;
        }

        return null;
    }

    /**
     * Detect already queued/applied reminder messages after the latest successful
     * compaction barrier by exact wrapped text in generic command payloads.
     *
     * @return list<string>
     */
    private function issuedReminderKeysAfterLatestCompaction(string $runId, bool $urgentEligible): array
    {
        $earlyWrapped = self::wrapSystemReminder(self::EARLY_TEXT);
        $urgentWrapped = self::wrapSystemReminder(self::URGENT_TEXT);
        $keys = [];

        foreach ($this->eventStore->reverseFor($runId) as $event) {
            if (RunEventTypeEnum::ContextCompacted->value === $event->type) {
                break;
            }

            if (
                RunEventTypeEnum::AgentCommandQueued->value !== $event->type
                && RunEventTypeEnum::AgentCommandApplied->value !== $event->type
            ) {
                continue;
            }

            $text = $this->commandEventMessageText($event->payload);
            if ($text === $urgentWrapped) {
                $keys[] = 'urgent';
                break;
            }
            if ($text === $earlyWrapped && !\in_array('early', $keys, true)) {
                $keys[] = 'early';
                // Early is decisive only when this completion cannot escalate.
                // Otherwise an older urgent reminder may already suppress it.
                if (!$urgentEligible) {
                    break;
                }
            }
        }

        return $keys;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function commandEventMessageText(array $payload): string
    {
        if (isset($payload['text']) && \is_string($payload['text']) && '' !== $payload['text']) {
            return $payload['text'];
        }

        $message = $payload['message'] ?? null;
        if (!\is_array($message)) {
            return '';
        }

        $content = $message['content'] ?? null;
        if (!\is_array($content)) {
            return '';
        }

        $parts = [];
        foreach ($content as $block) {
            if (\is_array($block) && isset($block['text']) && ('text' === ($block['type'] ?? null))) {
                $parts[] = (string) $block['text'];
            }
        }

        return implode('', $parts);
    }

    private function remindersDisabledForRun(?RunStartedMetadataDTO $metadata): bool
    {
        return true === $metadata?->isAgentChild()
            ? $this->config->disableForSubagents
            : $this->config->disableForMain;
    }

    private function resolveContextWindow(AfterTurnCommitHookContext $context, ?RunStartedMetadataDTO $runStarted): ?int
    {
        $fromRun = $runStarted?->contextWindow;
        if (null !== $fromRun && $fromRun > 0) {
            return $fromRun;
        }

        $model = null !== $context->runState->model ? trim($context->runState->model) : '';

        return $this->contextWindowFromCatalog('' !== $model ? $model : null);
    }

    private function contextWindowFromCatalog(?string $activeModel): ?int
    {
        if (null === $activeModel || '' === trim($activeModel)) {
            return null;
        }

        $catalog = $this->appConfig->catalog;
        if (!$catalog instanceof HatfieldModelCatalog) {
            return null;
        }

        $model = $catalog->getModel(trim($activeModel));
        if (null === $model || null === $model->contextWindow || $model->contextWindow <= 0) {
            return null;
        }

        return $model->contextWindow;
    }
}
