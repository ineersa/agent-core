<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Acp\DTO;

/**
 * The system prompt an ACP client gave a session, as read from its request. Client content: never logged.
 */
final readonly class AcpClientSystemPromptDTO
{
    public function __construct(
        /** The text of the blocks, joined by newlines. */
        public string $text,
        /** Override mode: the text replaces Hatfield's context and the session is isolated. */
        public bool $override,
    ) {
    }
}
