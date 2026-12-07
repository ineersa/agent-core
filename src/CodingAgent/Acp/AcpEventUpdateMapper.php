<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Acp;

use Ineersa\AcpSdk\Schema\ContentBlock\Text;
use Ineersa\AcpSdk\Schema\Error;
use Ineersa\AcpSdk\Schema\ErrorCode;
use Ineersa\AcpSdk\Schema\NoticeSeverity;
use Ineersa\AcpSdk\Schema\SessionUpdate;
use Ineersa\AcpSdk\Schema\SessionUpdate\AgentMessageChunk;
use Ineersa\AcpSdk\Schema\SessionUpdate\AgentThoughtChunk;
use Ineersa\AcpSdk\Schema\SessionUpdate\Notice;
use Ineersa\AcpSdk\Schema\SessionUpdate\ToolCallUpdate;
use Ineersa\AcpSdk\Schema\StopReason;
use Ineersa\AcpSdk\Schema\ToolCallContent\Content;
use Ineersa\AcpSdk\Schema\ToolCallStatus;
use Ineersa\AgentCore\Domain\Event\AgentCommandKindEnum;
use Ineersa\AgentCore\Domain\Event\RunEventTypeEnum;
use Ineersa\CodingAgent\Acp\DTO\AcpEventMappingResult;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEvent;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventTypeEnum;

/**
 * Maps the runtime events of a session to ACP session updates.
 *
 * A prompt turn ends on the terminal run event only: run.completed, run.failed or run.cancelled.
 * turn.completed and turn.failed have no producer, and turn.cancelled only reports the aborted LLM
 * step that precedes run.cancelled.
 *
 * Events of no ACP concern (compaction, model notifications, child runs, background work, status
 * traffic) map to nothing.
 */
final class AcpEventUpdateMapper
{
    private const string RAW_TYPE_KEY = 'debug.raw_type';
    private const string RAW_PAYLOAD_KEY = 'debug.raw_payload';

    public function map(RuntimeEvent $event, AcpToolCallTracker $toolCalls): AcpEventMappingResult
    {
        $payload = $event->payload;
        $toolCallId = self::text($payload, 'tool_call_id');

        return match ($event->type) {
            RuntimeEventTypeEnum::AssistantTextStarted->value, RuntimeEventTypeEnum::AssistantTextDelta->value => self::messageChunk(
                self::text($payload, 'text'),
            ),
            RuntimeEventTypeEnum::AssistantThinkingDelta->value => self::updates(
                new AgentThoughtChunk(new Text(self::text($payload, 'thinking'))),
            ),
            RuntimeEventTypeEnum::AssistantMessageFailed->value => self::updates(
                new Notice(NoticeSeverity::Error, 'Assistant message failed', self::text($payload, 'text')),
            ),
            RuntimeEventTypeEnum::ToolCallStarted->value => self::optional(
                $toolCalls->announce($toolCallId, self::text($payload, 'tool_name')),
            ),
            RuntimeEventTypeEnum::ToolCallArgumentsCompleted->value => self::optional(
                $toolCalls->arguments($toolCallId, self::text($payload, 'tool_name'), $payload['arguments'] ?? null),
            ),
            RuntimeEventTypeEnum::ToolExecutionStarted->value => $this->executionStarted($toolCalls, $payload),
            RuntimeEventTypeEnum::ToolExecutionOutputDelta->value => $this->toolUpdate(
                $toolCalls,
                $payload,
                new ToolCallUpdate(
                    toolCallId: $toolCallId,
                    content: self::content($toolCalls->appendOutput($toolCallId, self::text($payload, 'delta'))),
                ),
            ),
            RuntimeEventTypeEnum::ToolCallAcknowledged->value => $this->ended($toolCalls, $payload, ToolCallStatus::Completed),
            RuntimeEventTypeEnum::ToolExecutionCompleted->value => $this->completed($toolCalls, $payload),
            RuntimeEventTypeEnum::HumanInputAnswered->value => self::optional(
                $toolCalls->answered(self::text($payload, 'question_id'), $payload['answer'] ?? null),
            ),
            RuntimeEventTypeEnum::ToolExecutionCancelled->value, RuntimeEventTypeEnum::ToolExecutionFailed->value => $this->ended(
                $toolCalls,
                $payload,
                ToolCallStatus::Failed,
            ),
            RuntimeEventTypeEnum::RunCompleted->value => new AcpEventMappingResult(stopReason: StopReason::EndTurn),
            RuntimeEventTypeEnum::RunCancelled->value => new AcpEventMappingResult(stopReason: StopReason::Cancelled),
            RuntimeEventTypeEnum::RunFailed->value => self::failure(
                self::text($payload, 'error'),
                'Run failed: '.self::text($payload, 'reason'),
            ),
            RuntimeEventTypeEnum::LlmRequestRetrying->value => self::updates(
                new Notice(NoticeSeverity::Warning, 'Retrying LLM request', self::text($payload, 'reason')),
            ),
            RuntimeEventTypeEnum::ProtocolError->value => $event->isFatalProtocolError()
                ? self::failure(self::text($payload, 'error'), 'Fatal protocol error.')
                : self::updates(new Notice(NoticeSeverity::Error, 'Protocol error', self::text($payload, 'error'))),
            RuntimeEventTypeEnum::StatusUpdated->value => $this->commandRejected($payload),
            default => new AcpEventMappingResult(),
        };
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function executionStarted(AcpToolCallTracker $toolCalls, array $payload): AcpEventMappingResult
    {
        $toolCallId = self::text($payload, 'tool_call_id');
        $arguments = $toolCalls->arguments($toolCallId, self::text($payload, 'tool_name'), $payload['arguments'] ?? null);
        $started = $this->toolUpdate(
            $toolCalls,
            $payload,
            new ToolCallUpdate(toolCallId: $toolCallId, status: ToolCallStatus::InProgress),
        );

        // A start without streamed tool_call events may carry the arguments: they follow the announcement.
        return null === $arguments ? $started : new AcpEventMappingResult([...$started->updates, $arguments]);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function ended(AcpToolCallTracker $toolCalls, array $payload, ToolCallStatus $status): AcpEventMappingResult
    {
        $toolCallId = self::text($payload, 'tool_call_id');
        $result = self::text($payload, 'result');
        if ('' === $result) {
            $result = $toolCalls->output($toolCallId);
        }

        return $this->toolUpdate(
            $toolCalls,
            $payload,
            new ToolCallUpdate(
                toolCallId: $toolCallId,
                status: $status,
                content: self::content($result),
                rawOutput: '' === $result ? null : $result,
            ),
        );
    }

    /**
     * A tool call that ended by asking the user is reported as still running: its question goes to the client
     * as a human_input.requested event, and the answer that follows (human_input.answered) is its result.
     *
     * @param array<string, mixed> $payload
     */
    private function completed(AcpToolCallTracker $toolCalls, array $payload): AcpEventMappingResult
    {
        $question = json_decode(self::text($payload, 'result'), true);
        if (\is_array($question) && 'interrupt' === ($question['kind'] ?? null) && \is_string($question['question_id'] ?? null)) {
            $toolCallId = self::text($payload, 'tool_call_id');
            $toolCalls->asked($toolCallId, $question['question_id']);

            return $this->toolUpdate($toolCalls, $payload, new ToolCallUpdate(toolCallId: $toolCallId, status: ToolCallStatus::InProgress));
        }

        return $this->ended($toolCalls, $payload, ToolCallStatus::Completed);
    }

    /**
     * Updates a tool call the tracker announces first when this turn has not seen it yet.
     *
     * @param array<string, mixed> $payload
     */
    private function toolUpdate(AcpToolCallTracker $toolCalls, array $payload, ToolCallUpdate $update): AcpEventMappingResult
    {
        if ('' === $update->toolCallId) {
            return new AcpEventMappingResult();
        }
        $call = $toolCalls->announce($update->toolCallId, self::text($payload, 'tool_name'));

        return new AcpEventMappingResult(null === $call ? [$update] : [$call, $update]);
    }

    /**
     * A command the runtime refused reaches the session as a status update carrying the raw rejection.
     * Only a refused prompt, which the runtime receives as a follow-up, is reported here: other rejected
     * commands (compaction, background continuation) do not decide the prompt turn.
     *
     * @param array<string, mixed> $payload
     */
    private function commandRejected(array $payload): AcpEventMappingResult
    {
        $rejection = $payload[self::RAW_PAYLOAD_KEY] ?? null;
        if (RunEventTypeEnum::AgentCommandRejected->value !== ($payload[self::RAW_TYPE_KEY] ?? null)
            || !\is_array($rejection)
            || AgentCommandKindEnum::FollowUp->value !== ($rejection['kind'] ?? null)) {
            return new AcpEventMappingResult();
        }

        return self::failure(self::text($rejection, 'reason'), 'The prompt was rejected.');
    }

    /**
     * @param array<string, mixed> $payload
     */
    private static function text(array $payload, string $key): string
    {
        $value = $payload[$key] ?? null;

        return \is_string($value) ? $value : (\is_int($value) || \is_float($value) ? (string) $value : '');
    }

    /**
     * A chunk of assistant text. The first text of a message arrives in assistant.text_started when the
     * provider's first chunk carries content, so both events are read and an empty one reports nothing.
     */
    private static function messageChunk(string $text): AcpEventMappingResult
    {
        return '' === $text ? new AcpEventMappingResult() : self::updates(new AgentMessageChunk(new Text($text)));
    }

    /**
     * A tool result as the text content of its tool call; null when there is no text.
     *
     * @return list<Content>|null
     */
    private static function content(string $text): ?array
    {
        return '' === $text ? null : [new Content(content: new Text($text))];
    }

    private static function optional(?SessionUpdate $update): AcpEventMappingResult
    {
        return new AcpEventMappingResult(null === $update ? [] : [$update]);
    }

    private static function updates(SessionUpdate ...$updates): AcpEventMappingResult
    {
        return new AcpEventMappingResult(array_values($updates));
    }

    private static function failure(string $message, string $fallback): AcpEventMappingResult
    {
        return new AcpEventMappingResult(failure: new Error(ErrorCode::InternalError, '' === $message ? $fallback : $message));
    }
}
