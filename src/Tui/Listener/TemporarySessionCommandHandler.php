<?php

declare(strict_types=1);

namespace Ineersa\Tui\Listener;

use Ineersa\Tui\Command\CommandResult;
use Ineersa\Tui\Command\NoOp;
use Ineersa\Tui\Command\SlashCommand;
use Ineersa\Tui\Command\SlashCommandHandler;
use Ineersa\Tui\Runtime\Contract\TuiSessionSwitchServiceInterface;

/**
 * Handles the /temporary slash command.
 *
 * Same switch as /new, but the fresh draft is a temporary session: it is
 * deleted when it ends and never appears in listings or resume.
 */
final class TemporarySessionCommandHandler implements SlashCommandHandler
{
    public function __construct(
        private readonly TuiSessionSwitchServiceInterface $switch,
    ) {
    }

    public function handle(SlashCommand $command): CommandResult
    {
        $this->switch->requestNewDraft(temporary: true);

        return new NoOp();
    }
}
