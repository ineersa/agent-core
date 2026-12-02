<?php

declare(strict_types=1);

namespace Ineersa\Tui\Listener;

use Ineersa\Tui\Command\CommandResult;
use Ineersa\Tui\Command\McpReconnectAction;
use Ineersa\Tui\Command\NoOp;
use Ineersa\Tui\Command\SlashCommand;
use Ineersa\Tui\Command\SlashCommandHandler;
use Ineersa\Tui\Command\TranscriptMessage;
use Ineersa\Tui\Picker\McpPickerController;

/** @internal Registered by McpCommandRegistrar */
final class McpCommandHandler implements SlashCommandHandler
{
    public function __construct(
        private readonly McpPickerController $picker,
        private readonly McpReconnectAction $reconnect,
    ) {
    }

    public function handle(SlashCommand $command): CommandResult
    {
        $args = trim($command->args);
        if ('' === $args) {
            $this->picker->open();

            return new NoOp();
        }

        if (preg_match('/^reconnect(?:\s+(.+))?$/D', $args, $matches)) {
            return ($this->reconnect)($matches[1] ?? null);
        }

        return new TranscriptMessage(
            "Usage:\n- `/mcp` — open the MCP server manager\n- `/mcp reconnect [server]` — reconnect one named server or all servers",
            'system',
            'markdown',
        );
    }
}
