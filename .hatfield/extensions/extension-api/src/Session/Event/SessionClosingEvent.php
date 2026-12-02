<?php

declare(strict_types=1);

namespace Ineersa\Hatfield\ExtensionApi\Session\Event;

/** Final graceful quit or fatal failure of the selected session. Not dispatched for reload or session switch. */
final readonly class SessionClosingEvent
{
    /** @param 'graceful'|'failure'|null $reason */
    public function __construct(public string $sessionId, public ?string $reason = null, public ?string $lastError = null)
    {
    }
}
