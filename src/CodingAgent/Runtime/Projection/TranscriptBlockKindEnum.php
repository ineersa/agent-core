<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Runtime\Projection;

/**
 * Kinds of transcript blocks produced by the transcript projector.
 *
 * Each block in the transcript has a kind that determines how it is rendered
 * and what metadata it carries. This enum is the stable contract between
 * runtime projection and TUI rendering.
 */
enum TranscriptBlockKindEnum: string
{
    /** A user-submitted message. */
    case UserMessage = 'user_message';

    /** A completed assistant message (final text). */
    case AssistantMessage = 'assistant_message';

    case AssistantThinking = 'assistant_thinking';

    /** A tool call (arguments, in-progress or completed). */
    case ToolCall = 'tool_call';

    /** A tool execution result or error. */
    case ToolResult = 'tool_result';

    case Progress = 'progress';

    /** A question or approval requiring human input (AgentCore HITL). */
    case Question = 'question';

    case Cancelled = 'cancelled';

    case Error = 'error';

    /** A system message or notification. */
    case System = 'system';
}
