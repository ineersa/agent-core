<?php

declare(strict_types=1);

namespace Ineersa\Tui\Listener;

use Ineersa\CodingAgent\Runtime\Contract\AgentSessionClient;
use Ineersa\Tui\Command\CommandResult;
use Ineersa\Tui\Command\NoOp;
use Ineersa\Tui\Command\SlashCommand;
use Ineersa\Tui\Command\SlashCommandHandler;
use Ineersa\Tui\Command\TranscriptMessage;
use Ineersa\Tui\CompactHeader\McpStatusSnapshot;
use Ineersa\Tui\CompactHeader\McpStatusSnapshotProvider;
use Ineersa\Tui\Picker\McpPickerController;
use Ineersa\Tui\Runtime\TuiSessionState;
use Ineersa\Tui\Screen\ChatScreen;
use Ineersa\Tui\Utility\ThrowableMessage;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Tui\Tui;

/** @internal Registered by McpCommandRegistrar */
final class McpCommandHandler implements SlashCommandHandler
{
    private readonly McpPickerController $picker;

    public function __construct(
        private readonly McpStatusSnapshotProvider $statusProvider,
        private readonly AgentSessionClient $client,
        private readonly TuiSessionState $state,
        ChatScreen $screen,
        Tui $tui,
        private readonly LoggerInterface $logger,
        ClockInterface $clock = new Clock(),
    ) {
        $this->picker = new McpPickerController($tui, $screen, $state, $statusProvider, fn (string $name, McpStatusSnapshot $snapshot): string => $this->handleReconnect($name, $snapshot)->text, $logger, $clock);
    }

    public function tick(): null
    {
        return $this->picker->tick();
    }

    public function handle(SlashCommand $command): CommandResult
    {
        $args = trim($command->args);
        if ('' === $args) {
            $this->picker->open();

            return new NoOp();
        }

        if (preg_match('/^reconnect(?:\s+(.+))?$/D', $args, $matches)) {
            return $this->handleReconnect($matches[1] ?? null);
        }

        return new TranscriptMessage(
            "Usage:\n- `/mcp` — open the MCP server manager\n- `/mcp reconnect [server]` — reconnect one named server or all servers",
            'system',
            'markdown',
        );
    }

    private function handleReconnect(?string $serverName, ?McpStatusSnapshot $snapshot = null): TranscriptMessage
    {
        if ($this->state->activity->isActive()) {
            return new TranscriptMessage(
                'Cannot reconnect MCP while a run is active — wait for it to finish or cancel it first.',
                'system',
                'error',
            );
        }

        $sessionId = $this->state->sessionId;
        if ($this->state->draft || '' === $sessionId) {
            return new TranscriptMessage(
                'Cannot reconnect MCP on a draft session — send a message first so a session exists.',
                'system',
                'error',
            );
        }

        $snapshot ??= $this->statusProvider->build($sessionId);
        if (null !== $serverName && null !== $snapshot->configError) {
            return new TranscriptMessage('Failed to load MCP config: '.$snapshot->configError, 'system', 'error');
        }
        if (null !== $serverName && !\in_array($serverName, array_column($snapshot->servers, 'name'), true)) {
            return new TranscriptMessage(\sprintf('Unknown or disabled MCP server "%s".', $serverName), 'system', 'error');
        }

        try {
            $this->client->refreshMcpCatalog($sessionId, $serverName);
        } catch (\Throwable $e) {
            $this->logger->warning('MCP reconnect dispatch failed', [
                'component' => 'McpCommandHandler',
                'event_type' => 'mcp_reconnect.dispatch_failed',
                'session_id' => $sessionId,
                'run_id' => $sessionId,
                'exception_class' => $e::class,
                'error_message' => ThrowableMessage::sanitize($e),
            ]);

            return new TranscriptMessage('MCP reconnect failed to dispatch: '.ThrowableMessage::sanitize($e), 'system', 'error');
        }

        if (null !== $snapshot->configError) {
            return new TranscriptMessage('Failed to load MCP config: '.$snapshot->configError, 'system', 'error');
        }

        return new TranscriptMessage(
            null === $serverName
                ? 'Sent reconnect request for all MCP servers. Open /mcp to check current status.'
                : \sprintf('Sent reconnect request for MCP server "%s". Check current status in /mcp.', $serverName),
        );
    }
}
