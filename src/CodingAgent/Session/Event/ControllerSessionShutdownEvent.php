<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Session\Event;

use Symfony\Contracts\EventDispatcher\Event;

/**
 * Dispatched after controller consumers stop and before session ownership releases,
 * or before explicit session deletion removes canonical metadata and files.
 */
final class ControllerSessionShutdownEvent extends Event
{
    /** @var list<string> Captured before ownership metadata disappears; removed only after successful deletion. */
    public array $payloadDirectories = [];

    public function __construct(
        public readonly string $sessionId,
        public readonly bool $permanentDeletion = false,
        /** microtime(true) at which listeners must stop waiting for processes; null keeps their own grace. */
        public readonly ?float $deadline = null,
    ) {
        if ('' === $sessionId) {
            throw new \InvalidArgumentException('Controller session ID must not be empty.');
        }
    }
}
