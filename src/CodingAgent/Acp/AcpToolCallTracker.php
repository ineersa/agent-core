<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Acp;

use Ineersa\AcpSdk\Schema\ContentBlock\Text;
use Ineersa\AcpSdk\Schema\SessionUpdate\ToolCall;
use Ineersa\AcpSdk\Schema\SessionUpdate\ToolCallUpdate;
use Ineersa\AcpSdk\Schema\ToolCallContent\Content;
use Ineersa\AcpSdk\Schema\ToolCallStatus;
use Ineersa\AcpSdk\Schema\ToolKind;

/**
 * Per-turn state of the tool calls announced to the ACP client.
 *
 * A tool call is announced once and its arguments are sent once; every later event for the same
 * tool_call_id updates the announced call instead of repeating it.
 *
 * A tool call can end by asking the user, as ask_human does: its result is the question, and the answer
 * comes later as human_input.answered. Such a call is the one the answer completes.
 */
final class AcpToolCallTracker
{
    private const array PATH_ARGUMENT_TOOLS = ['edit' => true, 'read' => true, 'write' => true];
    private const string COMMAND_ARGUMENT_TOOL = 'bash';
    private const int TITLE_LIMIT = 200;

    /** @var array<string, true> */
    private array $announced = [];

    /** @var array<string, true> */
    private array $inputSent = [];

    /** @var array<string, string> Text streamed by tool_execution.output_delta, per tool call */
    private array $output = [];

    /** @var array<string, string> question_id => tool_call_id of the tool calls that ended by asking it */
    private array $asking = [];

    public function reset(): void
    {
        $this->announced = [];
        $this->inputSent = [];
        $this->output = [];
        $this->asking = [];
    }

    /** The update announcing a tool call, or null when this turn already announced it. */
    public function announce(string $toolCallId, string $toolName): ?ToolCall
    {
        if ('' === $toolCallId || isset($this->announced[$toolCallId])) {
            return null;
        }
        $this->announced[$toolCallId] = true;

        return new ToolCall(
            toolCallId: $toolCallId,
            title: $toolName,
            kind: self::kind($toolName),
            status: ToolCallStatus::Pending,
        );
    }

    /** The update carrying a tool call's decoded arguments, or null when they are no object or were already sent. */
    public function arguments(string $toolCallId, string $toolName, mixed $arguments): ?ToolCallUpdate
    {
        if ('' === $toolCallId || !\is_array($arguments) || isset($this->inputSent[$toolCallId])) {
            return null;
        }
        $this->inputSent[$toolCallId] = true;

        return new ToolCallUpdate(
            toolCallId: $toolCallId,
            title: self::title($toolName, $arguments),
            rawInput: self::rawInput($arguments),
        );
    }

    /**
     * Decoded tool arguments as the wire carries them: an object. Arguments that are empty decode to an empty
     * array, which would be encoded as an empty list.
     *
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>|\stdClass
     */
    public static function rawInput(array $arguments): array|\stdClass
    {
        return [] === $arguments ? new \stdClass() : $arguments;
    }

    /** Records streamed output and returns everything streamed for the tool call so far. */
    public function appendOutput(string $toolCallId, string $delta): string
    {
        return $this->output[$toolCallId] = ($this->output[$toolCallId] ?? '').$delta;
    }

    /** Text streamed for a tool call, used as its result when the end event carries none. */
    public function output(string $toolCallId): string
    {
        return $this->output[$toolCallId] ?? '';
    }

    /** Remembers the tool call that ended by asking its question: its answer is what completes it. */
    public function asked(string $toolCallId, string $questionId): void
    {
        $this->asking[$questionId] = $toolCallId;
    }

    /** @return list<string> The tool calls that ended by asking a question nobody answered yet */
    public function waitingForAnswer(): array
    {
        return array_values($this->asking);
    }

    /** The update completing the tool call that asked the question, with the answer as its result; null when none did. */
    public function answered(string $questionId, mixed $answer): ?ToolCallUpdate
    {
        $toolCallId = $this->asking[$questionId] ?? null;
        if (null === $toolCallId) {
            return null;
        }
        unset($this->asking[$questionId]);

        return new ToolCallUpdate(
            toolCallId: $toolCallId,
            status: ToolCallStatus::Completed,
            content: [new Content(content: new Text(self::answerText($answer)))],
        );
    }

    public static function kind(string $toolName): ToolKind
    {
        $name = strtolower($toolName);

        return match (true) {
            'bash' === $name, 'exec' === $name, 'shell' === $name => ToolKind::Execute,
            'read' === $name, 'view_image' === $name => ToolKind::Read,
            'edit' === $name, 'write' === $name => ToolKind::Edit,
            'delete' === $name, 'remove' === $name => ToolKind::Delete,
            'move' === $name, 'rename' === $name => ToolKind::Move,
            str_contains($name, 'search'), str_contains($name, 'grep'), str_contains($name, 'glob'),
            str_contains($name, 'find') => ToolKind::Search,
            'fetch' === $name, str_contains($name, 'websearch') => ToolKind::Fetch,
            default => ToolKind::Other,
        };
    }

    /**
     * The tool name, followed by the command or path it acts on when the arguments carry one.
     *
     * @param array<string, mixed> $arguments
     */
    public static function title(string $toolName, array $arguments): string
    {
        $detail = match (true) {
            self::COMMAND_ARGUMENT_TOOL === $toolName => $arguments['command'] ?? null,
            isset(self::PATH_ARGUMENT_TOOLS[$toolName]) => $arguments['path'] ?? null,
            default => null,
        };
        if (!\is_string($detail) || '' === trim($detail)) {
            return $toolName;
        }

        $detail = trim(preg_replace('/\s+/u', ' ', $detail) ?? $detail);

        return $toolName.': '.(
            mb_strlen($detail) > self::TITLE_LIMIT ? mb_substr($detail, 0, self::TITLE_LIMIT).'…' : $detail
        );
    }

    /** The answer as the text a client shows: a boolean, a number or a string as it is, anything else as JSON. */
    private static function answerText(mixed $answer): string
    {
        return match (true) {
            \is_bool($answer) => $answer ? 'true' : 'false',
            \is_string($answer) => $answer,
            \is_int($answer), \is_float($answer) => (string) $answer,
            default => (string) json_encode($answer),
        };
    }
}
