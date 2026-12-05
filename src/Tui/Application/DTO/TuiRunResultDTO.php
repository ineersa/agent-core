<?php

declare(strict_types=1);

namespace Ineersa\Tui\Application\DTO;

/**
 * Outcome of one InteractiveMode run: the console exit code, and the temporary
 * session a final quit leaves behind for the caller to delete.
 *
 * The ID comes from the session state the TUI ended with, not from the
 * extension publisher's selection: a signal exit stops the client before
 * returning (which clears that selection), and a session that was promoted
 * but never started a controller was never selected at all.
 */
final readonly class TuiRunResultDTO
{
    public function __construct(
        public int $exitCode,
        public ?string $endedTemporarySessionId = null,
    ) {
    }
}
