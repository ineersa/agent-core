<?php

declare(strict_types=1);

namespace Ineersa\Hatfield\ExtensionApi\Session\Event;

/**
 * A chat prompt submitted locally in the interactive session, not an injected message.
 * Includes the prompt given on the command line at startup; a launcher's initial prompt
 * is indistinguishable from the user's.
 */
final readonly class UserPromptSubmittedEvent
{
    public function __construct(public string $sessionId, public string $text)
    {
    }
}
