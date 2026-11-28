<?php

declare(strict_types=1);

namespace Ineersa\Tui\Command;

/** Explicit user request; the owner resumes only on mailbox admission. */
final readonly class DispatchGoalResume implements CommandResult
{
    public function __construct(public string $objective)
    {
    }
}
