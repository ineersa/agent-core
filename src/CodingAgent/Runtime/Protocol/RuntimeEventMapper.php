<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Runtime\Protocol;

use Ineersa\AgentCore\Application\Pipeline\ToolExecutionEndPayloadCodec;
use Ineersa\AgentCore\Domain\Event\AgentCommandKindEnum;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Domain\Event\RunEventTypeEnum;
use Ineersa\AgentCore\Domain\Message\MessageContentText;
use Ineersa\AgentCore\Domain\Message\ToolCallResult;
use Ineersa\AgentCore\Domain\Notification\ModelNotificationCodec;
use Ineersa\AgentCore\Domain\Notification\ModelNotificationDTO;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Component\Yaml\Yaml;

/**
 * Translates AgentCore RunEvent domain events into stable RuntimeEvent DTOs.
 *
 * Replaces the previous Symfony EventDispatcher subscriber chain with an
 * explicit dispatch table. Each AgentCore event type maps to a closure that
 * produces the corresponding RuntimeEvent (or null to drop it).
 *
 * The HITL-vs-cancel priority for 'agent_command_applied' events is now an
 * explicit if/else in onAgentCommandApplied() rather than Symfony subscriber
 * priority ordering.
 *
 * Path A approval resume is handled inside the tool worker via
 * ExtensionToolHookEventSubscriber when the exact ExecuteToolCall is
 * re-dispatched with a typed internal answer (canonical WaitingHuman).
 * The event_dispatcher is still passed for potential extension subscribers.
 */
final class RuntimeEventMapper
{
    private const string DEBUG_RAW_TYPE = 'debug.raw_type';
    private const string DEBUG_RAW_PAYLOAD = 'debug.raw_payload';

    /** @var array<string, \Closure(RunEvent): ?RuntimeEvent> */
    private readonly array $dispatchTable;

    /**
     * @param EventDispatcherInterface $eventDispatcher Dispatcher for extension subscribers
     *                                                  that observe the mapping flow.
     *                                                  Each translated RunEvent is dispatched by its type string so
     *                                                  observers continue to receive events.
     */
    public function __construct(
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly ToolExecutionEndPayloadCodec $toolExecutionEndPayloadCodec,
        private readonly NormalizerInterface $normalizer,
    ) {
        $this->dispatchTable = [
            // Lifecycle
            RunEventTypeEnum::RunStarted->value => $this->onRunStarted(...),
            RunEventTypeEnum::TurnAdvanced->value => $this->onTurnStarted(...),
            RunEventTypeEnum::AgentEnd->value => $this->onAgentEnd(...),
            // Assistant stream
            RunEventTypeEnum::LlmStepCompleted->value => $this->onLlmStepCompleted(...),
            RunEventTypeEnum::LlmStepFailed->value => $this->onLlmStepFailed(...),
            RunEventTypeEnum::LlmStepAborted->value => $this->onLlmStepAborted(...),
            // Tool execution
            RunEventTypeEnum::ToolExecutionStart->value => $this->onToolExecutionStarted(...),
            RunEventTypeEnum::ToolExecutionUpdate->value => $this->onToolExecutionUpdate(...),
            RunEventTypeEnum::ToolCallAcknowledged->value => $this->onToolExecutionEnded(...),
            RunEventTypeEnum::ToolExecutionEnd->value => $this->onToolExecutionEnded(...),
            // Model notification
            RunEventTypeEnum::ModelNotification->value => $this->onModelNotification(...),
            // HITL
            RunEventTypeEnum::WaitingHuman->value => $this->onWaitingHuman(...),
            // Shared: agent_command_applied — explicit priority resolution
            RunEventTypeEnum::AgentCommandApplied->value => $this->onAgentCommandApplied(...),
            // Cancel / fallback
            RunEventTypeEnum::AgentCommandRejected->value => $this->onAgentCommandRejected(...),
            // Compaction
            RunEventTypeEnum::ContextCompactionStarted->value => $this->onCompactionStarted(...),
            RunEventTypeEnum::ContextCompacted->value => $this->onCompactionCompleted(...),
            RunEventTypeEnum::ContextCompactionFailed->value => $this->onCompactionFailed(...),
            // Drop (internal bookkeeping)
            RunEventTypeEnum::ToolBatchCommitted->value => $this->drop(...),
            RunEventTypeEnum::ContextRefreshed->value => $this->drop(...),
            RunEventTypeEnum::AgentCommandQueued->value => $this->onAgentCommandQueued(...),
            // Drop (history metadata — not user-visible; run.history_position_changed is emitted by selection handlers)
            RunEventTypeEnum::HistoryPositionSet->value => $this->drop(...),
            RunEventTypeEnum::HistoryTailDiscarded->value => $this->drop(...),
        ];
    }

    /**
     * Translate a single AgentCore RunEvent into a RuntimeEvent DTO.
     *
     * Returns null when the event should be dropped from the runtime stream
     * (e.g. internal bookkeeping events like tool_batch_committed).
     * Unknown event types fall through to status.updated with debug metadata.
     */
    public function toRuntimeEvent(RunEvent $runEvent): ?RuntimeEvent
    {
        $type = $runEvent->type;

        // Dispatch to extension subscribers that observe the mapping flow.
        // Path A approval resume is applied in the tool worker on exact-call redispatch,
        // not through this mapping dispatcher.
        $this->eventDispatcher->dispatch($runEvent, $type);

        if (isset($this->dispatchTable[$type])) {
            return $this->dispatchTable[$type]($runEvent);
        }

        // Unknown event type → status.updated with debug metadata.
        return new RuntimeEvent(
            type: RuntimeEventTypeEnum::StatusUpdated->value,
            runId: $runEvent->runId,
            seq: $runEvent->seq,
            payload: [
                self::DEBUG_RAW_TYPE => $runEvent->type,
                self::DEBUG_RAW_PAYLOAD => $runEvent->payload,
            ],
        );
    }

    private static function agentEndType(mixed $reason): RuntimeEventTypeEnum
    {
        return match ($reason) {
            'cancelled' => RuntimeEventTypeEnum::RunCancelled,
            'failed' => RuntimeEventTypeEnum::RunFailed,
            default => RuntimeEventTypeEnum::RunCompleted,
        };
    }

    // ── Lifecycle ──────────────────────────────────────────────────────────

    private function onRunStarted(RunEvent $runEvent): RuntimeEvent
    {
        $p = $runEvent->payload;
        $userMessages = $this->extractUserMessages($runEvent);

        $payload = ['step_id' => (string) ($p['step_id'] ?? '')];
        if ($runEvent->hasTimestamp) {
            $payload['started_at'] = $runEvent->createdAt->getTimestamp();
        }
        if ([] !== $userMessages) {
            $payload['user_messages'] = $userMessages;
        }

        return new RuntimeEvent(
            type: RuntimeEventTypeEnum::RunStarted->value,
            runId: $runEvent->runId,
            seq: $runEvent->seq,
            payload: $payload,
        );
    }

    private function onTurnStarted(RunEvent $runEvent): RuntimeEvent
    {
        $p = $runEvent->payload;
        $identity = $p['input_consumption_metadata']['background_completion']['identity'] ?? null;
        $scheduled = \is_string($identity) && str_starts_with($identity, 'schedule:');

        return new RuntimeEvent(
            type: RuntimeEventTypeEnum::TurnStarted->value,
            runId: $runEvent->runId,
            seq: $runEvent->seq,
            payload: [
                'turn_no' => (int) ($p['turn_no'] ?? 0),
                ...$runEvent->hasTimestamp ? ['started_at' => $runEvent->createdAt->getTimestamp()] : [],
                ...$scheduled ? ['trigger' => 'schedule'] : [],
            ],
        );
    }

    private function onAgentEnd(RunEvent $runEvent): RuntimeEvent
    {
        $p = $runEvent->payload;
        $reason = (string) ($p['reason'] ?? '');

        return new RuntimeEvent(
            type: self::agentEndType($reason)->value,
            runId: $runEvent->runId,
            seq: $runEvent->seq,
            payload: [
                ...$runEvent->hasTimestamp ? ['ended_at' => $runEvent->createdAt->getTimestamp()] : [],
                'reason' => '' !== $reason ? $reason : 'completed',
                'error' => (string) ($p['error'] ?? ''),
                'message_type' => (string) ($p['message_type'] ?? ''),
            ],
        );
    }

    // ── Assistant stream ───────────────────────────────────────────────────

    private function onLlmStepCompleted(RunEvent $runEvent): RuntimeEvent
    {
        $p = $runEvent->payload;

        $assistantMessage = $p['assistant_message'] ?? null;
        $content = \is_array($assistantMessage)
            ? AssistantMessageContentMapper::map($assistantMessage, $runEvent->runId, (string) ($p['step_id'] ?? ''))
            : null;

        $payload = [
            'message_id' => (string) ($p['step_id'] ?? ''),
            'text' => null === $content ? $this->extractAssistantText($assistantMessage) : '',
            'stop_reason' => (string) ($p['stop_reason'] ?? ''),
            'model' => (string) ($p['model'] ?? ''),
            'reasoning' => (string) ($p['reasoning'] ?? ''),
        ];
        if (null !== $content) {
            $payload['content'] = $content;
        }

        if (isset($p['usage'])) {
            $payload['usage'] = $p['usage'];
        }

        // Include canonical thinking details for replay/reconstruction of
        // non-streaming AssistantThinking blocks on resume.
        if (\is_array($assistantMessage)) {
            $thinking = (string) ($assistantMessage['details']['thinking'] ?? '');
            if ('' !== $thinking) {
                $payload['details'] = ['thinking' => $thinking];
            }

            // Keep canonical tool-call data for replay annotations even when ordered
            // native content owns block reconstruction (for example, skill reads).
            $toolCalls = $assistantMessage['tool_calls'] ?? null;
            if (\is_array($toolCalls) && [] !== $toolCalls) {
                $payload['tool_calls'] = $toolCalls;
            }
        }

        return new RuntimeEvent(
            type: RuntimeEventTypeEnum::AssistantMessageCompleted->value,
            runId: $runEvent->runId,
            seq: $runEvent->seq,
            payload: $payload,
        );
    }

    private function onLlmStepFailed(RunEvent $runEvent): RuntimeEvent
    {
        $p = $runEvent->payload;
        $error = $p['error'] ?? [];

        // Prefer sanitized user_message from the error classifier when available.
        $errorText = \is_array($error) && isset($error['user_message'])
            ? (string) $error['user_message']
            : (\is_array($error) && isset($error['message'])
                ? (string) $error['message']
                : 'LLM step failed');

        $payload = [
            'message_id' => (string) ($p['step_id'] ?? ''),
            'text' => $errorText,
            'stop_reason' => 'error',
        ];

        // Pass through safe structured diagnostics for projection/TUI context.
        if (\is_array($error)) {
            foreach (['retryable', 'error_category', 'http_status_code', 'response_error_code', 'response_error_type', 'response_error_param'] as $key) {
                if (\array_key_exists($key, $error)) {
                    $payload[$key] = $error[$key];
                }
            }
        }

        return new RuntimeEvent(
            type: RuntimeEventTypeEnum::AssistantMessageFailed->value,
            runId: $runEvent->runId,
            seq: $runEvent->seq,
            payload: $payload,
        );
    }

    private function onLlmStepAborted(RunEvent $runEvent): RuntimeEvent
    {
        $p = $runEvent->payload;

        return new RuntimeEvent(
            type: RuntimeEventTypeEnum::TurnCancelled->value,
            runId: $runEvent->runId,
            seq: $runEvent->seq,
            payload: ['reason' => (string) ($p['stop_reason'] ?? 'aborted')],
        );
    }

    // ── Tool execution ─────────────────────────────────────────────────────

    private function onToolExecutionStarted(RunEvent $runEvent): RuntimeEvent
    {
        $p = $runEvent->payload;
        $payload = [
            ...$runEvent->hasTimestamp ? ['started_at' => $runEvent->createdAt->format('Y-m-d\TH:i:s.uP')] : [],
            'tool_call_id' => (string) ($p['tool_call_id'] ?? ''),
            'tool_name' => (string) ($p['tool_name'] ?? ''),
            'order_index' => (int) ($p['order_index'] ?? 0),
        ];
        // Optional: direct-shell and other non-streamed starts may carry args so
        // projection can synthesize a ToolCall card without tool_call.* events.
        $arguments = $p['arguments'] ?? null;
        if (\is_array($arguments)) {
            $payload['arguments'] = $arguments;
        }

        return new RuntimeEvent(
            type: RuntimeEventTypeEnum::ToolExecutionStarted->value,
            runId: $runEvent->runId,
            seq: $runEvent->seq,
            payload: $payload,
        );
    }

    /**
     * Map domain ToolExecutionUpdate → runtime tool_execution.output_delta.
     *
     * Used to push inline progress updates
     * from child agent runs into the parent's transcript tool result block.
     */
    private function onToolExecutionUpdate(RunEvent $runEvent): RuntimeEvent
    {
        $p = $runEvent->payload;

        $payload = [
            'tool_call_id' => (string) ($p['tool_call_id'] ?? ''),
            'delta' => (string) ($p['delta'] ?? ''),
            'order_index' => (int) ($p['order_index'] ?? 0),
        ];
        if (isset($p['tool_name']) && \is_string($p['tool_name']) && '' !== $p['tool_name']) {
            $payload['tool_name'] = $p['tool_name'];
        }
        if (isset($p['subagent_progress']) && \is_array($p['subagent_progress'])) {
            $payload['subagent_progress'] = $p['subagent_progress'];
        }

        return new RuntimeEvent(
            type: RuntimeEventTypeEnum::ToolExecutionOutputDelta->value,
            runId: $runEvent->runId,
            seq: $runEvent->seq,
            payload: $payload,
        );
    }

    private function onToolExecutionEnded(RunEvent $runEvent): RuntimeEvent
    {
        $p = $runEvent->payload;
        $typedResult = $this->toolExecutionEndPayloadCodec->fromEventPayload($p);
        $isError = $typedResult->isError;
        $resultText = $this->toolResultText($typedResult);
        $toolCallId = $typedResult->toolCallId;
        $orderIndex = $typedResult->orderIndex;

        $payload = [
            ...$runEvent->hasTimestamp ? ['ended_at' => $runEvent->createdAt->format('Y-m-d\TH:i:s.uP')] : [],
            'tool_call_id' => $toolCallId,
            'is_error' => $isError,
            'order_index' => $orderIndex,
        ];
        if (true === ($typedResult->result['standalone'] ?? false)) {
            $payload['standalone'] = true;
        }
        if (\is_string($typedResult->result['tool_name'] ?? null)) {
            $payload['tool_name'] = $typedResult->result['tool_name'];
        }

        // Pass through result text when present (e.g. shell command output
        // injected directly via EventStore, bypassing the normal pipeline).
        if ('' !== $resultText) {
            $payload['result'] = $resultText;
        }

        $details = $typedResult->result['details'] ?? [];
        if (true === ($details['backgrounded'] ?? false)) {
            $payload['backgrounded'] = true;
        }
        if (true === ($details['refused'] ?? false)) {
            $payload['refused'] = true;
        }
        if (\is_array($details['subagent_progress'] ?? null)) {
            $payload['subagent_progress'] = $details['subagent_progress'];
        }

        if (isset($p['duration_ms']) && \is_int($p['duration_ms'])) {
            $payload['duration_ms'] = $p['duration_ms'];
        }

        $isUserCancelled = $isError && 'cancelled' === ($typedResult->error['type'] ?? null);
        if (!$isUserCancelled && [] !== ($display = $this->toolDisplayDetails($typedResult))) {
            $payload['details'] = $display;
        }

        $type = match (true) {
            $runEvent->type === RunEventTypeEnum::ToolCallAcknowledged->value => RuntimeEventTypeEnum::ToolCallAcknowledged->value,
            $isUserCancelled => RuntimeEventTypeEnum::ToolExecutionCancelled->value,
            $isError => RuntimeEventTypeEnum::ToolExecutionFailed->value,
            default => RuntimeEventTypeEnum::ToolExecutionCompleted->value,
        };

        return new RuntimeEvent(
            type: $type,
            runId: $runEvent->runId,
            seq: $runEvent->seq,
            payload: $payload,
        );
    }

    private function toolResultText(ToolCallResult $result): string
    {
        $content = $result->result['content'] ?? null;
        $text = MessageContentText::join(\is_array($content) ? $content : [], textPartsOnly: true);
        if (!$result->isError) {
            $structured = $result->result['structuredContent'] ?? null;
            if ('' !== $text || null === $structured) {
                return $text;
            }

            return [] === $structured ? '{}' : trim(Yaml::dump($structured, 8, 2, Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK));
        }

        $error = $result->error['message'] ?? null;
        if (\is_string($error) && '' !== $error && !str_contains($text, $error)) {
            return '' === $text ? $error : $text."\n".$error;
        }

        return '' !== $text ? $text : (string) ($result->error['type'] ?? 'Tool error');
    }

    /** @return array<string, mixed> */
    private function toolDisplayDetails(ToolCallResult $result): array
    {
        $details = $result->result['details'] ?? [];
        $display = [];
        if (\is_string($details['handoff_markdown'] ?? null)) {
            $display['handoff_markdown'] = $details['handoff_markdown'];
            if (\is_string($details['handoff_summary'] ?? null)) {
                $display['handoff_summary'] = $details['handoff_summary'];
            }
        }
        $log = $details['retained_log'] ?? null;
        if (\is_string($log['path'] ?? null) && \is_string($log['tail'] ?? null) && \is_int($log['exit_code'] ?? null)) {
            $display['retained_log'] = [
                'path' => $log['path'],
                'tail' => $log['tail'],
                'exit_code' => $log['exit_code'],
                ...\is_string($log['expanded_tail'] ?? null) ? ['expanded_tail' => $log['expanded_tail']] : [],
            ];
        }

        // Attachments are display facts, never the tool's raw data or script value.
        $raw = $details['raw_result'] ?? [];
        $attachments = $raw['attachments'] ?? $raw['attachment_refs'] ?? [];
        foreach (\is_array($attachments) ? $attachments : [] as $attachment) {
            if (!\is_string($attachment['path'] ?? null) || !\is_string($attachment['media_type'] ?? null)) {
                continue;
            }
            $metadata = ['path' => $attachment['path'], 'media_type' => $attachment['media_type']];
            foreach (['width', 'height', 'bytes'] as $key) {
                if (\is_int($attachment[$key] ?? null)) {
                    $metadata[$key] = $attachment[$key];
                }
            }
            // A single attachment can also carry processing facts on its parent result.
            $source = $attachment['path'] === ($raw['path'] ?? null) ? $raw : $attachment;
            if (true === ($source['processed_dimensions'] ?? false)) {
                $metadata['processed_dimensions'] = true;
            }
            if (\is_string($source['warning'] ?? null)) {
                $metadata['warning'] = $source['warning'];
            }
            $display['attachments'][] = $metadata;
        }

        return $display;
    }

    // ── Model notification ────────────────────────────────────────────────

    private function onModelNotification(RunEvent $runEvent): RuntimeEvent
    {
        $p = $runEvent->payload;

        // Pass through the entire notification payload as-is so the
        // projection subscriber receives the exact structured data.
        return new RuntimeEvent(
            type: RuntimeEventTypeEnum::ModelNotification->value,
            runId: $runEvent->runId,
            seq: $runEvent->seq,
            payload: $p,
        );
    }

    // ── HITL ───────────────────────────────────────────────────────────────

    /**
     * Generic passthrough from waiting_human to human_input.requested.
     *
     * Starts from the full upstream payload, preserving every key generically.
     * Only the three core fields (question_id, prompt, schema) receive typed
     * fallbacks; all other interrupt fields pass through unchanged. This mirrors
     * the generic-passthrough pattern established in ToolCallExtractor (QH-05).
     */
    private function onWaitingHuman(RunEvent $runEvent): RuntimeEvent
    {
        $p = $runEvent->payload;

        // Generic passthrough: carry whatever the upstream interrupt produced.
        $payload = $p;

        $payload['question_id'] = \is_string($payload['question_id'] ?? null)
            ? $payload['question_id']
            : '';
        $payload['prompt'] = \is_string($payload['prompt'] ?? null)
            ? $payload['prompt']
            : 'Human input required.';
        $payload['schema'] = \is_array($payload['schema'] ?? null)
            ? $payload['schema']
            : ['type' => 'string'];

        return new RuntimeEvent(
            type: RuntimeEventTypeEnum::HumanInputRequested->value,
            runId: $runEvent->runId,
            seq: $runEvent->seq,
            payload: $payload,
        );
    }

    // ── Shared: agent_command_applied ──────────────────────────────────────

    /**
     * Resolve agent_command_applied with explicit priority:
     * authored agent communication → model.notification,
     * steer / follow_up / append_message / shell_command → user.message_submitted,
     * human_response → human_input.answered,
     * cancel → cancellation.requested,
     * everything else → status.updated.
     */
    private function onAgentCommandApplied(RunEvent $runEvent): RuntimeEvent
    {
        $p = $runEvent->payload;
        $kind = (string) ($p['kind'] ?? '');

        if ('human_response' === $kind) {
            return new RuntimeEvent(
                type: RuntimeEventTypeEnum::HumanInputAnswered->value,
                runId: $runEvent->runId,
                seq: $runEvent->seq,
                payload: [
                    'question_id' => (string) ($p['question_id'] ?? ''),
                    'answer' => $p['answer'] ?? null,
                ],
            );
        }

        if (AgentCommandKindEnum::Cancel->value === $kind) {
            return new RuntimeEvent(
                type: RuntimeEventTypeEnum::CancellationRequested->value,
                runId: $runEvent->runId,
                seq: $runEvent->seq,
                payload: ['kind' => $kind, 'reason' => 'user_cancelled'],
            );
        }

        if (AgentCommandKindEnum::ShellCommand->value === $kind) {
            $idempotencyKey = (string) ($p['idempotency_key'] ?? '');

            return new RuntimeEvent(
                type: RuntimeEventTypeEnum::UserMessageSubmitted->value,
                runId: $runEvent->runId,
                seq: $runEvent->seq,
                payload: [
                    'message_id' => \sprintf('user_%s_%d_%s', $runEvent->runId, $runEvent->seq, $idempotencyKey),
                    'text' => (string) ($p['text'] ?? ''),
                    'idempotency_key' => $idempotencyKey,
                ],
            );
        }

        if (true === AgentCommandKindEnum::fromPayload($kind)?->appendsMessage()) {
            // Extract message text from the serialized message payload
            // included by CommandMailboxPolicy. Preserve non-empty message
            // metadata for presentation provenance (opaque to AgentCore).
            $messagePayload = $p['message'] ?? [];
            $text = \is_string($p['text'] ?? null) ? $p['text'] : '';
            if ('' === $text && \is_array($messagePayload)) {
                $text = $this->extractTextFromContent($messagePayload['content'] ?? []);
            }
            $idempotencyKey = (string) ($p['idempotency_key'] ?? '');
            $payload = [
                'message_id' => \sprintf('user_%s_%d_%s', $runEvent->runId, $runEvent->seq, $idempotencyKey),
                'text' => $text,
                'idempotency_key' => $idempotencyKey,
            ];
            $metadata = \is_array($messagePayload) ? ($messagePayload['metadata'] ?? null) : null;
            if (\is_array($metadata) && \is_array($metadata['background_completion'] ?? null)) {
                $origin = $metadata['background_completion'];
                $notification = new ModelNotificationDTO($origin['identity'], 'background_completion', 'completion', 'info', 'message', $text, ['background_completion' => $origin]);

                return new RuntimeEvent(RuntimeEventTypeEnum::ModelNotification->value, $runEvent->runId, $runEvent->seq, ModelNotificationCodec::toEventSpecs($this->normalizer, [$notification])[0]['payload']);
            }
            if (AgentCommandKindEnum::AppendMessage->value === $kind && 'agent_communication' === ($messagePayload['role'] ?? null)
                && \is_array($metadata) && \is_array($metadata['agent_communication'] ?? null)) {
                // System transcript blocks are presentation, not system-role
                // authority. Keep the canonical custom-role message unchanged
                // and never announce agent traffic as human activity.
                $provenance = $metadata['agent_communication'];
                $notification = new ModelNotificationDTO(
                    id: $provenance['identity'],
                    source: 'agent_communication',
                    kind: $provenance['tool_name'],
                    severity: 'info',
                    delivery: 'message',
                    text: $text,
                    metadata: ['agent_communication' => $provenance],
                );

                return new RuntimeEvent(
                    type: RuntimeEventTypeEnum::ModelNotification->value,
                    runId: $runEvent->runId,
                    seq: $runEvent->seq,
                    payload: ModelNotificationCodec::toEventSpecs($this->normalizer, [$notification])[0]['payload'],
                );
            }
            if (\is_array($metadata) && [] !== $metadata) {
                $payload['metadata'] = $metadata;
            }

            return new RuntimeEvent(
                type: RuntimeEventTypeEnum::UserMessageSubmitted->value,
                runId: $runEvent->runId,
                seq: $runEvent->seq,
                payload: $payload,
            );
        }

        return $this->statusUpdatedEvent($runEvent);
    }

    private function onAgentCommandQueued(RunEvent $runEvent): ?RuntimeEvent
    {
        $p = $runEvent->payload;
        $kind = (string) ($p['kind'] ?? '');

        // Automatic traffic remains in the mailbox, not the human steering
        // display. Read only host provenance, never the message role or text.
        $metadata = $p['message']['metadata'] ?? [];
        if (\is_array($p['agent_communication'] ?? null)
            || \is_array($p['background_completion'] ?? null)
            || (\is_array($metadata) && (
                \is_array($metadata['agent_communication'] ?? null)
                || \is_array($metadata['background_completion'] ?? null)
                || \is_array($metadata['agent_task'] ?? null)
                || \is_array($metadata['extension_message'] ?? null)
                || true === ($metadata['system_reminder'] ?? null)
            ))) {
            return null;
        }

        if (true !== AgentCommandKindEnum::fromPayload($kind)?->appendsMessage()) {
            return null;
        }

        // Idle follow_up commands apply immediately (AdvanceRun on queue drain) and
        // project as a canonical ❯ user message moments later. Emitting
        // user.message_queued for follow_up only causes a brief ⏳ flicker with no
        // user value. Steer/append_message while the run is active still need the
        // pending-queue affordance until agent_command_applied arrives.
        if (AgentCommandKindEnum::FollowUp->value === $kind) {
            return null;
        }

        $text = \is_string($p['text'] ?? null) ? $p['text'] : '';
        if ('' === $text) {
            $text = $this->extractTextFromContent($p['message']['content'] ?? []);
        }

        $idempotencyKey = (string) ($p['idempotency_key'] ?? '');

        return new RuntimeEvent(
            type: RuntimeEventTypeEnum::UserMessageQueued->value,
            runId: $runEvent->runId,
            seq: $runEvent->seq,
            payload: [
                'text' => $text,
                'idempotency_key' => $idempotencyKey,
            ],
        );
    }

    // ── Cancel / fallback ──────────────────────────────────────────────────

    private function onAgentCommandRejected(RunEvent $runEvent): RuntimeEvent
    {
        if ('compact' === ($runEvent->payload['kind'] ?? null)) {
            return new RuntimeEvent(
                type: RuntimeEventTypeEnum::CommandRejected->value,
                runId: $runEvent->runId,
                seq: $runEvent->seq,
                payload: [
                    'commandType' => 'compact',
                    'reason' => $runEvent->payload['reason'],
                ],
            );
        }

        return $this->statusUpdatedEvent($runEvent);
    }

    private function statusUpdatedEvent(RunEvent $runEvent): RuntimeEvent
    {
        return new RuntimeEvent(
            type: RuntimeEventTypeEnum::StatusUpdated->value,
            runId: $runEvent->runId,
            seq: $runEvent->seq,
            payload: [
                self::DEBUG_RAW_TYPE => $runEvent->type,
                self::DEBUG_RAW_PAYLOAD => $runEvent->payload,
            ],
        );
    }

    // ── Compaction ────────────────────────────────────────────────────────

    private function onCompactionStarted(RunEvent $runEvent): RuntimeEvent
    {
        $p = $runEvent->payload;

        // CompactRunHandler emits 'estimated_tokens' (singular).
        // Normalise to 'estimated_tokens_before' for downstream consumers.
        $estimatedTokens = $p['estimated_tokens'] ?? $p['estimated_tokens_before'] ?? null;

        return new RuntimeEvent(
            type: RuntimeEventTypeEnum::CompactionStarted->value,
            runId: $runEvent->runId,
            seq: $runEvent->seq,
            payload: [
                'estimated_tokens_before' => $estimatedTokens,
                'trigger' => $p['trigger'] ?? null,
            ],
        );
    }

    private function onCompactionCompleted(RunEvent $runEvent): RuntimeEvent
    {
        $p = $runEvent->payload;

        return new RuntimeEvent(
            type: RuntimeEventTypeEnum::CompactionCompleted->value,
            runId: $runEvent->runId,
            seq: $runEvent->seq,
            payload: [
                'estimated_tokens_before' => $p['estimated_tokens_before'] ?? null,
                'estimated_tokens_after' => $p['estimated_tokens_after'] ?? null,
                'messages_before' => $p['messages_before'] ?? null,
                'messages_after' => $p['messages_after'] ?? null,
            ],
        );
    }

    private function onCompactionFailed(RunEvent $runEvent): RuntimeEvent
    {
        $p = $runEvent->payload;
        $reason = (string) ($p['reason'] ?? 'Compaction failed.');

        // The handlers write the text for the user into message. Events
        // without one get the text of their internal reason string, whose
        // wording mirrors CompactRunHandler::failureReasonToMessage()
        // for prep-not-ready structural failures.
        //
        // model_error prefers the sanitised user_message from the error
        // classifier (produced by CompactionStepResultHandler).
        $message = \is_string($p['message'] ?? null) ? trim($p['message']) : '';
        $userMessage = '' !== $message && 'model_error' !== $reason ? $message : match ($reason) {
            'too_few_messages' => 'Compaction failed: there are not enough messages to compact.',
            'below_keep_recent_tokens' => 'Compaction failed: there is no older context outside the retained tail to summarize.',
            'no_boundary' => 'Compaction failed: could not determine a boundary for the retained tail.',
            'no_safe_boundary' => 'Compaction failed: no safe boundary found without splitting tool-call results.',
            'empty_summary' => 'Compaction failed: The model returned an empty summary.',
            'ineffective_compaction' => 'Compaction failed: the compacted context was not smaller than the original.',
            'model_error' => $this->compactionModelErrorMessage($p),
            'stale_result' => 'Compaction result is no longer relevant — the conversation has moved on.',
            default => \sprintf('Compaction failed: %s', $reason),
        };

        return new RuntimeEvent(
            type: RuntimeEventTypeEnum::CompactionFailed->value,
            runId: $runEvent->runId,
            seq: $runEvent->seq,
            payload: [
                'reason' => $reason,
                'error' => $userMessage,
            ],
        );
    }

    // ── Drop ───────────────────────────────────────────────────────────────

    private function drop(RunEvent $runEvent): null
    {
        return null;
    }

    // ── Helpers ────────────────────────────────────────────────────────────

    /**
     * Extract initial user messages from the normalized StartRunPayload so
     * events.jsonl replay can project user message transcript blocks.
     *
     * Only role===user messages with non-empty text are included; system and
     * context messages are intentionally skipped to avoid leaking full prompts.
     *
     * @return list<array{message_id: string, text: string, metadata?: array<string, mixed>}>
     */
    private function extractUserMessages(RunEvent $runEvent): array
    {
        $normalizedPayload = $runEvent->payload['payload'] ?? [];
        $messages = $normalizedPayload['messages'] ?? [];
        if (!\is_array($messages)) {
            return [];
        }

        $userMessages = [];
        foreach ($messages as $msg) {
            $role = (string) ($msg['role'] ?? '');
            if ('user' !== $role) {
                continue;
            }
            $text = $this->extractTextFromContent($msg['content'] ?? []);
            if ('' !== $text) {
                $userMessages[] = [
                    'message_id' => \sprintf('initial_%s_%d', $runEvent->runId, \count($userMessages)),
                    'text' => $text,
                ];
                if (\is_array($msg['metadata'] ?? null) && [] !== $msg['metadata']) {
                    $userMessages[array_key_last($userMessages)]['metadata'] = $msg['metadata'];
                }
            }
        }

        return $userMessages;
    }

    /**
     * Extract text from the normalized assistant_message payload array produced
     * by AgentMessageNormalizer::assistantMessagePayload(). This is the normal
     * text path for providers that do not emit separate text events.
     *
     * @param mixed $assistantMessage Typically array{content: list<array{type: string, text: string}>}
     */
    private function extractAssistantText(mixed $assistantMessage): string
    {
        return \is_array($assistantMessage)
            ? $this->extractTextFromContent($assistantMessage['content'] ?? null)
            : '';
    }

    /**
     * Extract text content from a content array (list of typed content blocks).
     *
     * @param array<int, array<string, mixed>>|mixed $content
     */
    private function extractTextFromContent(mixed $content): string
    {
        return \is_array($content) ? MessageContentText::joinTextParts($content, '') : '';
    }

    /**
     * Build a user-visible error message for compaction model_error results.
     *
     * Prefers the sanitised user_message from the error classifier (stored
     * by CompactionStepResultHandler) when present and non-empty.  Falls
     * back to the raw producer message (capped by the worker), then to a
     * generic fallback.
     *
     * @param array<string, mixed> $p The raw context_compaction_failed payload
     */
    private function compactionModelErrorMessage(array $p): string
    {
        // Prefer sanitised user_message from the error classifier.
        // CompactionStepResultHandler stores this in the 'message' key
        // (not in a separate 'user_message' key — the compaction payload
        // is flat, unlike the LlmStepFailed->error array shape).
        // The value in 'message' is already the classifier's user_message
        // when available, or a capped raw message with generic wrapper when
        // the classifier was not run (worker catch path).
        $detail = \is_string($p['message'] ?? null) ? trim($p['message']) : '';

        if ('' !== $detail) {
            // The message is already a full display string from
            // CompactionStepResultHandler (classifier user_message or
            // worker fallback).  Use it verbatim.
            if (str_starts_with($detail, 'Compaction failed')) {
                return $detail;
            }

            // Bare diagnostic — prefix for display consistency.
            return \sprintf('Compaction failed: %s', $detail);
        }

        return 'Compaction failed: The summarization model returned an unexpected error.';
    }
}
