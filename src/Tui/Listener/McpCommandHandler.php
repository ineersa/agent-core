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

/** @internal Registered by BuiltInSlashCommandBinder */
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

        if (preg_match('/^auth\s+(.+)$/D', $args, $matches)) {
            $refusal = $this->picker->authenticate($matches[1]);

            return null === $refusal ? new NoOp() : new TranscriptMessage($refusal, 'system', 'error');
        }
        if (preg_match('/^logout\s+(.+)$/D', $args, $matches)) {
            $refusal = $this->picker->clearCredentials($matches[1]);

            return null === $refusal ? new NoOp() : new TranscriptMessage($refusal, 'system', 'error');
        }

        return new TranscriptMessage(
            "Usage:\n- `/mcp` — open the MCP server manager\n- `/mcp reconnect [server]` — reconnect one named server or all servers\n- `/mcp auth <server>` — authenticate a server\n- `/mcp logout <server>` — clear local server credentials",
            'system',
            'markdown',
        );
    }
}
