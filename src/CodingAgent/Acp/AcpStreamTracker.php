<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Acp;

/**
 * What a turn streamed to the ACP client, kept per block and per message of the assistant.
 *
 * The runtime reports a block again when it completes, and again with its whole message, with its
 * complete text each time. And what buffers the events on the way may deliver a block by its
 * completion only, without the pieces that were streamed before it. So the text a completion
 * carries is compared with what the client got already, and only what is missing from it goes out.
 *
 * The stream of a message and its completion travel by two routes whose order is not kept, so what
 * the stream printed can arrive after the completion. A message is closed once its completion was
 * reported: a piece of it, or the completion of one of its blocks, that arrives later reports nothing.
 */
final class AcpStreamTracker
{
    /** @var array<string, string> Text the client got, per block by its id */
    private array $textBlocks = [];

    /** @var array<string, string> Thinking the client got, per block by its id */
    private array $thinkingBlocks = [];

    /** @var array<string, string> Text the client got, per message by its id */
    private array $textMessages = [];

    /** @var array<string, string> Thinking the client got, per message by its id */
    private array $thinkingMessages = [];

    /** @var array<string, true> Messages whose completion was reported, by their id */
    private array $closedMessages = [];

    public function reset(): void
    {
        $this->textBlocks = [];
        $this->thinkingBlocks = [];
        $this->textMessages = [];
        $this->thinkingMessages = [];
        $this->closedMessages = [];
    }

    /** Notes a piece of the text of a block as streamed, and returns it: it is what the client got. */
    public function streamText(string $blockId, string $messageId, string $text): string
    {
        if (isset($this->closedMessages[$messageId])) {
            return '';
        }

        $this->textBlocks[$blockId] = ($this->textBlocks[$blockId] ?? '').$text;
        $this->textMessages[$messageId] = ($this->textMessages[$messageId] ?? '').$text;

        return $text;
    }

    /** Notes a piece of the thinking of a block as streamed, and returns it: it is what the client got. */
    public function streamThinking(string $blockId, string $messageId, string $thinking): string
    {
        if (isset($this->closedMessages[$messageId])) {
            return '';
        }

        $this->thinkingBlocks[$blockId] = ($this->thinkingBlocks[$blockId] ?? '').$thinking;
        $this->thinkingMessages[$messageId] = ($this->thinkingMessages[$messageId] ?? '').$thinking;

        return $thinking;
    }

    /** The text the client got so far of a message: that of all of its blocks together. */
    public function streamedText(string $messageId): string
    {
        return $this->textMessages[$messageId] ?? '';
    }

    /** The part of the complete text of a block the client did not get yet; empty when it got all of it. */
    public function completeText(string $blockId, string $messageId, string $text): string
    {
        if (isset($this->closedMessages[$messageId])) {
            return '';
        }

        $missing = self::missing($this->textBlocks[$blockId] ?? '', $text);
        if ('' !== $missing) {
            $this->textBlocks[$blockId] = ($this->textBlocks[$blockId] ?? '').$missing;
            $this->textMessages[$messageId] = ($this->textMessages[$messageId] ?? '').$missing;
        }

        return $missing;
    }

    /** The part of the complete thinking of a block the client did not get yet; empty when it got all of it. */
    public function completeThinking(string $blockId, string $messageId, string $thinking): string
    {
        if (isset($this->closedMessages[$messageId])) {
            return '';
        }

        $missing = self::missing($this->thinkingBlocks[$blockId] ?? '', $thinking);
        if ('' !== $missing) {
            $this->thinkingBlocks[$blockId] = ($this->thinkingBlocks[$blockId] ?? '').$missing;
            $this->thinkingMessages[$messageId] = ($this->thinkingMessages[$messageId] ?? '').$missing;
        }

        return $missing;
    }

    /**
     * Closes a message once its completion was reported, which is what delivers the rest of it. It is closed
     * after that, not before: the completion itself goes through the per-block completions.
     */
    public function closeMessage(string $messageId): void
    {
        if ('' !== $messageId) {
            $this->closedMessages[$messageId] = true;
        }
    }

    /**
     * The part of the complete thinking of a message the client did not get yet: a message reports its
     * thinking as a whole, which ends every block of it.
     */
    public function completeMessageThinking(string $messageId, string $thinking): string
    {
        return $this->completeMessage($this->thinkingMessages, $messageId, $thinking);
    }

    /** The part of the complete text of a message the client did not get yet, of a message that is one text. */
    public function completeMessageText(string $messageId, string $text): string
    {
        return $this->completeMessage($this->textMessages, $messageId, $text);
    }

    /**
     * @param array<string, string> $streamed What the client got, per message by its id
     */
    private function completeMessage(array &$streamed, string $messageId, string $complete): string
    {
        $missing = self::missing($streamed[$messageId] ?? '', $complete);
        if ('' !== $missing) {
            $streamed[$messageId] = ($streamed[$messageId] ?? '').$missing;
        }

        return $missing;
    }

    /**
     * What a completion adds to what was streamed: the rest of it when the client got its start, all of
     * it when the client got nothing, and nothing when the client got text that is not the start of the
     * complete one. A completion may replace what was streamed; that is not repaired here.
     */
    private static function missing(string $streamed, string $complete): string
    {
        if ('' === $complete || !str_starts_with($complete, $streamed)) {
            return '';
        }

        return substr($complete, \strlen($streamed));
    }
}
