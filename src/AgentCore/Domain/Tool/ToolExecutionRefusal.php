<?php

declare(strict_types=1);

namespace Ineersa\AgentCore\Domain\Tool;

/**
 * Typed toolbox outcome: a hook stopped the call and answers it with {@see self::$result}.
 *
 * The executor renders the result exactly as it would render it set bare, so the model and every reader of the
 * result see the refusal as the hook wrote it, and marks the result `details.refused`. The mark is what tells a
 * refusal from what a call that ran answers: its text alone never does, since a file that was read may hold the
 * very document a hook writes. The call did not run, so the result is reported as an error: `isError` is true.
 */
final readonly class ToolExecutionRefusal
{
    public function __construct(
        public mixed $result,
    ) {
    }
}
