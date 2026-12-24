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
use Ineersa\AgentCore\Domain\Command\CoreCommandKind;
use Ineersa\AgentCore\Domain\Event\AgentCommandKindEnum;
use Ineersa\AgentCore\Domain\Event\RunEventTypeEnum;
use Ineersa\CodingAgent\Acp\DTO\AcpEventMappingResult;
use Ineersa\CodingAgent\Runtime\Contract\UserCommandTypeEnum;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEvent;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventTypeEnum;
use Ineersa\CodingAgent\Tool\AskHumanTool;

/**
 * Maps the runtime events of a session to ACP session updates.
 *
 * A prompt turn ends on the terminal run event only: run.completed, run.failed or run.cancelled.
 * turn.cancelled only reports the aborted LLM step that precedes run.cancelled.
 *
 * What the assistant streams goes out as it comes, and a completion (of a block, then of its
 * message) goes out with the part of it that did not stream: the runtime reports complete text
 * again, and what buffers its events on the way may keep a completion after dropping the pieces
 * that preceded it.
 *
 * Events of no ACP concern (compaction, model notifications, child runs, background work, status
 * traffic) map to nothing.
 */
final class AcpEventUpdateMapper
{
    private const string RAW_TYPE_KEY = 'debug.raw_type';
    private const string RAW_PAYLOAD_KEY = 'debug.raw_payload';

    private const string RUNTIME_RESTARTED = 'The runtime of this session restarted during the turn, so the turn is not reported to its end. Load the session again to continue.';

    /**
     * What a turn is made of, by the type the controller knows the commands as: those the client hands to
     * it without waiting for their outcome. The run of a new session is started by the client itself, which
     * fails on its own when the controller does not start it.
     */
    private const array TURN_COMMANDS = [UserCommandTypeEnum::FollowUp->value, UserCommandTypeEnum::AnswerHuman->value];

    public function map(RuntimeEvent $event, AcpToolCallTracker $toolCalls, AcpStreamTracker $stream): AcpEventMappingResult
    {
        $payload = $event->payload;
        $toolCallId = self::text($payload, 'tool_call_id');

        return match ($event->type) {
            RuntimeEventTypeEnum::AssistantTextStarted->value, RuntimeEventTypeEnum::AssistantTextDelta->value => $this->textOfABlock(
                $stream,
                $payload,
            ),
            RuntimeEventTypeEnum::AssistantTextCompleted->value => $this->textOfABlock($stream, $payload, completed: true),
            RuntimeEventTypeEnum::AssistantThinkingStarted->value, RuntimeEventTypeEnum::AssistantThinkingDelta->value => $this->thinkingOfABlock(
                $stream,
                $payload,
            ),
            RuntimeEventTypeEnum::AssistantThinkingCompleted->value => $this->thinkingOfABlock($stream, $payload, completed: true),
            RuntimeEventTypeEnum::AssistantMessageCompleted->value => $this->messageCompleted($stream, $payload),
            RuntimeEventTypeEnum::AssistantMessageFailed->value => self::updates(
                new Notice(NoticeSeverity::Error, 'Assistant message failed', self::text($payload, 'text')),
            ),
            RuntimeEventTypeEnum::ToolCallStarted->value => self::optional(
                $toolCalls->announce($toolCallId, self::text($payload, 'tool_name')),
            ),
            RuntimeEventTypeEnum::ToolCallArgumentsCompleted->value => $this->argumentsCompleted($toolCalls, $payload),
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
     * The failure of the turn the runtime interrupted by restarting: its controller crashed and the
     * client started another, which reports the session again but never how the turn ended. Null for
     * every other event.
     */
    public function interruptedTurn(RuntimeEvent $event): ?Error
    {
        return RuntimeEventTypeEnum::SessionRestoring->value === $event->type
            ? new Error(ErrorCode::InternalError, self::RUNTIME_RESTARTED)
            : null;
    }

    /**
     * The failure of a turn when the controller refuses, at its own protocol level, a command the turn
     * waits on: the follow-up that started it, or the answer of a question it is asked. Nothing of the
     * turn follows such a refusal, so no end would come. The refusal of any other command decides nothing.
     */
    public function refusedTurnCommand(RuntimeEvent $event): ?Error
    {
        return RuntimeEventTypeEnum::CommandRejected->value === $event->type
            && \in_array($event->payload['commandType'] ?? null, self::TURN_COMMANDS, true)
            ? self::error(self::text($event->payload, 'reason'), 'The controller refused a command of the turn.')
            : null;
    }

    /**
     * The failure of a turn when the answer the session gave to the question of another run, a subagent's,
     * is refused: by the controller, at its own protocol level, or by the runtime, whose refusal reaches the
     * session as a status update carrying the raw rejection. That run keeps waiting for its answer, so
     * nothing else would end the turn. The refusal of any other command of that run decides nothing: a
     * prompt it was given is not the session's.
     */
    public function refusedAnswerOfAnotherRun(RuntimeEvent $event): ?Error
    {
        if (RuntimeEventTypeEnum::CommandRejected->value === $event->type) {
            return UserCommandTypeEnum::AnswerHuman->value === ($event->payload['commandType'] ?? null)
                ? self::error(self::text($event->payload, 'reason'), 'The controller refused a command of the turn.')
                : null;
        }

        if (RuntimeEventTypeEnum::StatusUpdated->value !== $event->type) {
            return null;
        }

        $result = $this->commandRejected($event->payload);

        // A refused prompt of that run is marked as such, and is no failure of this turn.
        return $result->refusedFollowUp ? null : $result->failure;
    }

    /**
     * The failure of a load: the runtime reported an error about the session while attaching it, or
     * refused the attach. Nothing else ends the load then, as the view it waits for never comes. A
     * fatal protocol error is mapped like any other, and an error about another run is not that of
     * the load.
     */
    public function attachFailure(RuntimeEvent $event): ?Error
    {
        return match ($event->type) {
            RuntimeEventTypeEnum::ProtocolError->value => '' !== $event->runId && !$event->isFatalProtocolError()
                ? self::error(self::text($event->payload, 'error'), 'The runtime failed while the session attached.')
                : null,
            RuntimeEventTypeEnum::CommandRejected->value => self::error(
                self::text($event->payload, 'reason'),
                'The runtime refused to attach the session.',
            ),
            default => null,
        };
    }

    /**
     * What a client that cannot show notices gets for one: what it says, as the text of the agent.
     */
    public static function noticeAsAgentText(Notice $notice): AgentMessageChunk
    {
        // The SDK types the description as one that may also hold a null that was written, which is no
        // description either: what the member holds decides, not whether it is null.
        $description = $notice->description;
        $text = \is_string($description) && '' !== $description ? $notice->title."\n".$description : $notice->title;

        return new AgentMessageChunk(new Text($text));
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
     * One that a hook or the client refused is reported as failed: the runtime completed it with the refusal
     * as its result and says so in `refused`: what a call that ran answers may be the very same text.
     *
     * @param array<string, mixed> $payload
     */
    private function completed(AcpToolCallTracker $toolCalls, array $payload): AcpEventMappingResult
    {
        $result = self::text($payload, 'result');
        // Only ask_human asks: the same array from any other tool is its data.
        $question = AskHumanTool::NAME === ($payload['tool_name'] ?? null) ? json_decode($result, true) : null;
        if (\is_array($question) && 'interrupt' === ($question['kind'] ?? null) && \is_string($question['question_id'] ?? null)) {
            $toolCallId = self::text($payload, 'tool_call_id');
            $toolCalls->asked($toolCallId, $question['question_id']);

            return $this->toolUpdate($toolCalls, $payload, new ToolCallUpdate(toolCallId: $toolCallId, status: ToolCallStatus::InProgress));
        }
        if (true === ($payload['refused'] ?? false)) {
            return $this->ended($toolCalls, $payload, ToolCallStatus::Failed);
        }

        return $this->ended($toolCalls, $payload, ToolCallStatus::Completed);
    }

    /**
     * The arguments of a tool call, after the announcement of the call when nothing announced it yet: the
     * client of the runtime drops the announcement of a call once its arguments complete it, so the
     * completion may be the first event of a call that a session reads.
     *
     * @param array<string, mixed> $payload
     */
    private function argumentsCompleted(AcpToolCallTracker $toolCalls, array $payload): AcpEventMappingResult
    {
        $update = $toolCalls->arguments(self::text($payload, 'tool_call_id'), self::text($payload, 'tool_name'), $payload['arguments'] ?? null);

        return null === $update ? new AcpEventMappingResult() : $this->toolUpdate($toolCalls, $payload, $update);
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
     * A piece of the text of a block as it streams, or the part of its complete text that did not stream
     * when it completes. The first text of a message arrives in assistant.text_started when the provider's
     * first chunk carries content, so a start is read like any other piece, and an empty one reports nothing.
     *
     * @param array<string, mixed> $payload
     */
    private function textOfABlock(AcpStreamTracker $stream, array $payload, bool $completed = false): AcpEventMappingResult
    {
        $text = self::text($payload, 'text');
        $blockId = self::text($payload, 'block_id');
        $messageId = self::text($payload, 'step_id');
        $delivered = $completed
            ? $stream->completeText($blockId, $messageId, $text)
            : $stream->streamText($blockId, $messageId, $text);

        return '' === $delivered ? new AcpEventMappingResult() : self::updates(new AgentMessageChunk(new Text($delivered)));
    }

    /**
     * A piece of the thinking of a block as it streams, or the part of its complete thinking that did not
     * stream when it completes. A start carries no thinking.
     *
     * @param array<string, mixed> $payload
     */
    private function thinkingOfABlock(AcpStreamTracker $stream, array $payload, bool $completed = false): AcpEventMappingResult
    {
        $thinking = self::text($payload, 'thinking');
        $blockId = self::text($payload, 'block_id');
        $messageId = self::text($payload, 'step_id');
        $delivered = $completed
            ? $stream->completeThinking($blockId, $messageId, $thinking)
            : $stream->streamThinking($blockId, $messageId, $thinking);

        return '' === $delivered ? new AcpEventMappingResult() : self::updates(new AgentThoughtChunk(new Text($delivered)));
    }

    /**
     * A completed message is the last report of its thinking and of its text: the part of them that did not
     * stream goes out here, the thinking first as it came first.
     *
     * @param array<string, mixed> $payload
     */
    private function messageCompleted(AcpStreamTracker $stream, array $payload): AcpEventMappingResult
    {
        $messageId = self::text($payload, 'message_id');
        $updates = [];

        $thinking = $stream->completeMessageThinking($messageId, self::text($payload['details'] ?? [], 'thinking'));
        if ('' !== $thinking) {
            $updates[] = new AgentThoughtChunk(new Text($thinking));
        }

        $content = $payload['content'] ?? null;
        $text = \is_array($content)
            ? $this->unstreamedText($stream, $messageId, $content)
            : $stream->completeMessageText($messageId, self::text($payload, 'text'));
        if ('' !== $text) {
            $updates[] = new AgentMessageChunk(new Text($text));
        }

        // Closed after the completion reported what the stream did not: from here on the message's own
        // stream, which may still arrive, reports nothing.
        $stream->closeMessage($messageId);

        return self::updates(...$updates);
    }

    /**
     * The text of the parts of a message that did not stream, by the block of each part. A message whose
     * parts all streamed is left alone, whatever block ids they streamed under: nothing of it is repeated.
     *
     * @param array<string, mixed> $content The ordered parts of the message
     */
    private function unstreamedText(AcpStreamTracker $stream, string $messageId, array $content): string
    {
        $texts = [];
        foreach ($content as $index => $part) {
            if (\is_array($part) && 'text' === ($part['type'] ?? null)) {
                $blockId = self::text($part, 'block_id');
                $texts['' === $blockId ? 'part-'.$index : $blockId] = self::text($part, 'text');
            }
        }
        if (\strlen($stream->streamedText($messageId)) >= \strlen(implode('', $texts))) {
            return '';
        }

        $missing = '';
        foreach ($texts as $blockId => $text) {
            $missing .= $stream->completeText($blockId, $messageId, $text);
        }

        return $missing;
    }

    /**
     * A command the runtime refused reaches the session as a status update carrying the raw rejection.
     * A refused prompt, which the runtime receives as a follow-up, and a refused answer decide the
     * prompt turn: the runtime keeps waiting for the command it wanted, so nothing else would end it.
     * Other rejected commands (compaction, background continuation) do not. A refused follow-up is marked as
     * such: the session asks when a cancel of its own makes that refusal expected.
     *
     * @param array<string, mixed> $payload
     */
    private function commandRejected(array $payload): AcpEventMappingResult
    {
        $rejection = $payload[self::RAW_PAYLOAD_KEY] ?? null;
        if (RunEventTypeEnum::AgentCommandRejected->value !== ($payload[self::RAW_TYPE_KEY] ?? null) || !\is_array($rejection)) {
            return new AcpEventMappingResult();
        }

        return match ($rejection['kind'] ?? null) {
            AgentCommandKindEnum::FollowUp->value => new AcpEventMappingResult(
                failure: self::error(self::text($rejection, 'reason'), 'The prompt was rejected.'),
                refusedFollowUp: true,
            ),
            CoreCommandKind::HumanResponse => self::failure(self::text($rejection, 'reason'), 'The answer was rejected.'),
            default => new AcpEventMappingResult(),
        };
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
        return new AcpEventMappingResult(failure: self::error($message, $fallback));
    }

    /** The error with its original message, or a generic one where the runtime gave none. */
    private static function error(string $message, string $fallback): Error
    {
        return new Error(ErrorCode::InternalError, '' === $message ? $fallback : $message);
    }
}
