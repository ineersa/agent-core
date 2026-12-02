<?php

declare(strict_types=1);

namespace Ineersa\Hatfield\ExtensionApi\Session\Event;

/** A chat prompt submitted locally in the interactive session, not an injected message. */
final readonly class UserPromptSubmittedEvent
{
    public function __construct(public string $sessionId, public string $text)
    {
    }
}
