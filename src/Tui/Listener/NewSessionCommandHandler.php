<?php

declare(strict_types=1);

namespace Ineersa\Tui\Listener;

use Ineersa\Tui\Application\TuiSessionSwitchService;
use Ineersa\Tui\Command\CommandResult;
use Ineersa\Tui\Command\NoOp;
use Ineersa\Tui\Command\SlashCommand;
use Ineersa\Tui\Command\SlashCommandHandler;

/**
 * Handles the /new slash command.
 *
 * Requests a switch to a fresh draft session via
 * {@see TuiSessionSwitchService::requestNewDraft()}.
 * The draft row is allocated on activation and promoted on first
 * normal message submission.
 */
final class NewSessionCommandHandler implements SlashCommandHandler
{
    public function __construct(
        private readonly TuiSessionSwitchService $switch,
    ) {
    }

    public function handle(SlashCommand $command): CommandResult
    {
        $this->switch->requestNewDraft();

        return new NoOp();
    }
}
