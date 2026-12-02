<?php

declare(strict_types=1);

namespace Ineersa\Tui\Command;

use Ineersa\CodingAgent\Runtime\Contract\AgentSessionClient;
use Ineersa\Tui\CompactHeader\McpStatusSnapshot;
use Ineersa\Tui\CompactHeader\McpStatusSnapshotProvider;
use Ineersa\Tui\Runtime\TuiSessionState;
use Ineersa\Tui\Utility\ThrowableMessage;
use Psr\Log\LoggerInterface;

final readonly class McpReconnectAction
{
    public function __construct(
        private McpStatusSnapshotProvider $statusProvider,
        private AgentSessionClient $client,
        private TuiSessionState $state,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(?string $serverName, ?McpStatusSnapshot $snapshot = null): TranscriptMessage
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

            return new TranscriptMessage('MCP reconnect failed to dispatch: '.('' !== $e->getMessage() ? $e->getMessage() : $e::class), 'system', 'error');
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
