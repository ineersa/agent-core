<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Mcp\Handler;

use Ineersa\AgentCore\Contract\RunOperationalStatusReaderInterface;
use Ineersa\AgentCore\Domain\Notification\ModelNotificationCodec;
use Ineersa\AgentCore\Domain\Notification\ModelNotificationDTO;
use Ineersa\CodingAgent\Application\Message\DTO\RefreshCodeModeRuntimeContextDTO;
use Ineersa\CodingAgent\Mcp\Catalog\McpToolCatalogBuilder;
use Ineersa\CodingAgent\Mcp\Catalog\McpToolCatalogDTO;
use Ineersa\CodingAgent\Mcp\Catalog\McpToolCatalogStoreInterface;
use Ineersa\CodingAgent\Mcp\Client\McpConnectionManager;
use Ineersa\CodingAgent\Mcp\Client\McpConnectionManagerInterface;
use Ineersa\CodingAgent\Mcp\Config\McpConfigDTO;
use Ineersa\CodingAgent\Mcp\Config\McpConfigLoader;
use Ineersa\CodingAgent\Mcp\Config\McpServerDefinitionDTO;
use Ineersa\CodingAgent\Mcp\Exception\McpRefreshRefusedException;
use Ineersa\CodingAgent\Mcp\Message\McpDisconnectSessionCommand;
use Ineersa\CodingAgent\Mcp\Message\McpInitializeSessionCommand;
use Ineersa\CodingAgent\Mcp\Message\McpRefreshCatalogCommand;
use Ineersa\CodingAgent\Runtime\Contract\RuntimeEventSinkInterface;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEvent;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventTypeEnum;
use Ineersa\CodingAgent\Runtime\Stream\StdoutRuntimeEventSink;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Handles MCP lifecycle commands on agent.command.bus.
 *
 * Initializes and refreshes catalog snapshots, and owns session client teardown
 * through the connection manager.
 *
 * This handler runs in the mcp consumer (controller mode, Doctrine
 * transport) or inline on the command bus (TUI/sync mode).  In TUI/sync
 * mode, discovery runs synchronously — acceptable for the local session.
 */
#[AsMessageHandler(bus: 'agent.command.bus')]
final class McpInitializeSessionHandler
{
    /**
     * @param McpConnectionManagerInterface $connectionManager abstraction for
     *                                                         broker-owned client lifecycle; the concrete implementation
     *                                                         is {@see McpConnectionManager}
     */
    public function __construct(
        private readonly McpConfigLoader $configLoader,
        private readonly McpConnectionManagerInterface $connectionManager,
        private readonly McpToolCatalogStoreInterface $catalogStore,
        private readonly LoggerInterface $logger,
        private readonly McpToolCatalogBuilder $catalogBuilder,
        private readonly RuntimeEventSinkInterface $sink,
        private readonly StdoutRuntimeEventSink $stdoutSink,
        private readonly NormalizerInterface $normalizer,
        private readonly RunOperationalStatusReaderInterface $statuses,
        #[Autowire(service: 'agent.command.bus')]
        private readonly MessageBusInterface $commands,
        #[Autowire('%env(bool:HATFIELD_CONSUMER_STDOUT_EVENTS)%')]
        private readonly bool $consumerStdoutEvents = false,
    ) {
    }

    /**
     * Handle MCP session initialization.
     *
     * Loads MCP config, connects to each enabled server, discovers
     * tools, and writes the session catalog snapshot.
     *
     * Config loading / server discovery failures are intentionally
     * caught and logged as warnings — MCP is optional infrastructure
     * and must not disrupt normal agent sessions.
     *
     * On config failure, an empty catalog is written to invalidate
     * any stale previous catalog for this run.
     */
    public function __invoke(McpInitializeSessionCommand $message): void
    {
        $logContext = [
            'component' => 'mcp',
            'event_type' => 'session.initialize',
            'mcp_event' => 'session.initialize',
            'run_id' => $message->runId,
            'session_id' => $message->runId,
            'reason' => $message->reason,
            'correlation_id' => '' !== $message->correlationId ? $message->correlationId : null,
        ];

        try {
            $config = $this->configLoader->load();
            // The servers the client of the session gave are this run's alone, beside the configured ones.
            $clientServers = $this->clientServersOf($message, $config);
            $config = new McpConfigDTO(servers: [...$config->servers, ...$clientServers]);
            $enabledCount = \count($config->servers);
            $configHash = $this->catalogBuilder->computeConfigHash($config);
            $previous = $this->catalogStore->read($message->runId);
            $nextGeneration = (null !== $previous ? $previous->generation : 0) + 1;

            $this->logger->info('MCP session initialize', [
                ...$logContext,
                'enabled_server_count' => $enabledCount,
            ]);

            $catalog = $this->discoverCatalog($message->runId, $config, $configHash, $nextGeneration, $clientServers);

            $this->catalogStore->write($message->runId, $catalog);
            $this->requestContextRefresh($message->runId);

            $this->logger->info('MCP catalog written', [
                'component' => 'mcp',
                'event_type' => 'catalog.written',
                'mcp_event' => 'catalog.written',
                'run_id' => $message->runId,
                'session_id' => $message->runId,
                'server_count' => \count($catalog->servers),
                'tool_count' => $this->countTools($catalog),
                'generation' => $catalog->generation,
            ]);
        } catch (\Throwable $e) {
            // Config loading / validation / interpolation / discovery
            // failure is non-fatal. Write an empty catalog to invalidate
            // any previously-discovered tools, then log a warning with
            // the exception class and message only — never dump raw
            // config, env values, headers, or tokens.
            // Bump generation so readers observe the invalidation write.
            $previous = $this->catalogStore->read($message->runId);
            $failedGeneration = (null !== $previous ? $previous->generation : 0) + 1;
            $this->writeEmptyCatalogDiagnostic($message->runId, $failedGeneration);
            $this->requestContextRefresh($message->runId);

            $this->logger->warning('MCP initialize failed — config or discovery error, continuing without MCP', [
                ...$logContext,
                'error_class' => $e::class,
                'error_message' => $this->sanitizeErrorMsg($e),
            ]);
        }
    }

    #[AsMessageHandler(bus: 'agent.command.bus')]
    public function onRefreshCatalog(McpRefreshCatalogCommand $message): void
    {
        $logContext = [
            'component' => 'mcp',
            'event_type' => 'catalog.refresh',
            'mcp_event' => 'catalog.refresh',
            'run_id' => $message->runId,
            'session_id' => $message->runId,
            'correlation_id' => '' !== $message->correlationId ? $message->correlationId : null,
        ];

        try {
            $status = $this->statuses->findOperationalStatus($message->runId)?->status;
            if (null === $status) {
                throw new McpRefreshRefusedException('Cannot reconnect MCP without an existing run.');
            }
            if (!$status->isTerminal()) {
                throw new McpRefreshRefusedException('Cannot reconnect MCP while a run is active.');
            }
        } catch (McpRefreshRefusedException $e) {
            $this->logRefreshFailure($message, $e, 'mcp_refresh_refused', $logContext);

            return;
        } catch (\Throwable $e) {
            // An unavailable status projection cannot safely admit a reconnect.
            $this->logRefreshFailure($message, $e, 'mcp_refresh_failed', $logContext);

            return;
        }

        try {
            $serverName = $message->serverName;
            if (null === $serverName) {
                // Reconnect-all also drops clients removed from the configuration.
                $this->connectionManager->disconnectAll($message->runId);
            }
            $config = $this->configLoader->load();
            if (null !== $serverName && !isset($config->servers[$serverName])) {
                throw McpRefreshRefusedException::unknownServer($serverName);
            }

            $configHash = $this->catalogBuilder->computeConfigHash($config);
            $previous = $this->catalogStore->read($message->runId);
            $nextGeneration = ($previous->generation ?? 0) + 1;
            $catalog = null !== $serverName && null !== $previous
                ? $this->discoverTarget($message->runId, $config, $configHash, $nextGeneration, $previous, $serverName)
                : $this->discoverCatalog($message->runId, $config, $configHash, $nextGeneration);

            $this->catalogStore->write($message->runId, $catalog);
            $this->requestContextRefresh($message->runId);

            $this->logger->info('MCP catalog refreshed', [
                ...$logContext,
                'server_count' => \count($catalog->servers),
                'tool_count' => $this->countTools($catalog),
                'generation' => $catalog->generation,
            ]);
        } catch (McpRefreshRefusedException $e) {
            $this->logRefreshFailure($message, $e, 'mcp_refresh_refused', $logContext);
        } catch (\Throwable $e) {
            if (null !== $message->serverName) {
                // Do not invalidate peers or retry later, when a new run may be active.
                $this->logRefreshFailure($message, $e, 'mcp_refresh_failed', $logContext);

                return;
            }

            // Refresh failure — invalidate stale tools by writing an empty
            // catalog so readers never see previously-discovered tools that
            // may no longer be valid (config changed, server unreachable).
            // Bump generation so catalog readers observe the invalidation.
            $previous = $this->catalogStore->read($message->runId);
            $failedGeneration = (null !== $previous ? $previous->generation : 0) + 1;
            $this->writeEmptyCatalogDiagnostic($message->runId, $failedGeneration);
            $this->requestContextRefresh($message->runId);

            $this->logger->warning('MCP catalog refresh failed — catalog invalidated', [
                ...$logContext,
                'error_class' => $e::class,
                'error_message' => $this->sanitizeErrorMsg($e),
            ]);
            $this->notifyRefreshFailure($message, $e, 'mcp_refresh_failed');
        }
    }

    /**
     * Handle session disconnect — disconnect broker-owned clients.
     */
    #[AsMessageHandler(bus: 'agent.command.bus')]
    public function onDisconnectSession(McpDisconnectSessionCommand $message): void
    {
        $this->logger->debug('MCP session disconnect — closing broker clients', [
            'component' => 'mcp',
            'event_type' => 'session.disconnect',
            'mcp_event' => 'session.disconnect',
            'run_id' => $message->runId,
            'session_id' => $message->runId,
            'correlation_id' => '' !== $message->correlationId ? $message->correlationId : null,
        ]);

        $this->connectionManager->disconnectAll($message->runId);
    }

    private function discoverTarget(string $runId, McpConfigDTO $config, string $configHash, int $nextGeneration, McpToolCatalogDTO $previous, string $serverName): McpToolCatalogDTO
    {
        $servers = $previous->servers;
        $otherServers = $servers;
        unset($otherServers[$serverName]);
        $result = $this->connectionManager->discoverServer($runId, $config->servers[$serverName]);
        // Keep declaration order stable even if listTools returns the
        // same tools in a different order. New names follow existing ones.
        $priorOrder = array_flip(array_column($servers[$serverName]->tools ?? [], 'mcpName'));
        usort($result['tools'], static fn (array $a, array $b): int => ($priorOrder[$a['name']] ?? \PHP_INT_MAX) <=> ($priorOrder[$b['name']] ?? \PHP_INT_MAX));
        $entry = $this->catalogBuilder->build(
            $config,
            $runId,
            $configHash,
            [$serverName => $result],
            $nextGeneration,
            $otherServers,
        );
        // Assignment replaces an existing key without moving it. Do not
        // rebuild unchanged entries or claim every entry uses the new config.
        $servers[$serverName] = $entry->servers[$serverName];

        return new McpToolCatalogDTO(
            schemaVersion: $previous->schemaVersion,
            runId: $runId,
            generatedAt: $entry->generatedAt,
            generation: $nextGeneration,
            configHash: $previous->configHash,
            servers: $servers,
        );
    }

    /**
     * @param array<string, McpServerDefinitionDTO> $clientServers The servers the client of the session gave, connected after the configured ones
     */
    private function discoverCatalog(string $runId, McpConfigDTO $config, string $configHash, int $nextGeneration, array $clientServers = []): McpToolCatalogDTO
    {
        if ([] === $config->servers) {
            return McpToolCatalogDTO::empty($runId, $nextGeneration, $configHash);
        }

        // Every write marks the client's servers, partial ones too: which servers are the client's is known only here.
        $clientServerNames = array_map(strval(...), array_keys($clientServers));
        // Publish each partial catalog so successes are visible before slow/failing servers finish.
        $onServerDiscovered = function (array $cumulativeResults) use ($runId, $config, $configHash, $nextGeneration, $clientServerNames): void {
            $partial = $this->catalogBuilder->build($config, $runId, $configHash, $cumulativeResults, $nextGeneration, clientServers: $clientServerNames);
            $this->catalogStore->write($runId, $partial);

            $this->logger->debug('MCP partial catalog written', [
                'component' => 'mcp',
                'event_type' => 'catalog.partial_written',
                'mcp_event' => 'catalog.partial_written',
                'run_id' => $runId,
                'session_id' => $runId,
                'server_count' => \count($partial->servers),
                'tool_count' => $this->countTools($partial),
                'generation' => $partial->generation,
            ]);
        };
        $results = $this->connectionManager->discover($runId, $onServerDiscovered, $clientServers);

        return $this->catalogBuilder->build($config, $runId, $configHash, $results, $nextGeneration, clientServers: $clientServerNames);
    }

    /**
     * The servers the client gave this session, by name, validated as configured ones are. One that cannot be
     * taken is logged with the reason and left out, as a configured server that fails is, and the run keeps the
     * others. A name a configured server has is not taken even though the agent that read the declarations refuses
     * it already: a configured server is never replaced from outside.
     *
     * @return array<string, McpServerDefinitionDTO>
     */
    private function clientServersOf(McpInitializeSessionCommand $message, McpConfigDTO $config): array
    {
        $servers = [];
        foreach ($message->clientServers as $data) {
            $name = \is_string($data['name'] ?? null) ? $data['name'] : '';
            try {
                if (isset($config->servers[$name])) {
                    throw new \RuntimeException(\sprintf('MCP server "%s": a server of this name is configured for this project; the configured one is used.', $name));
                }
                $servers[$name] = $this->configLoader->hydrateClientServer($name, $data);
            } catch (\RuntimeException $e) {
                // Logged with the reason, never with what the client sent: an env value or a header may be a secret.
                $this->logger->warning('MCP server of the client was not taken', [
                    'component' => 'mcp',
                    'event_type' => 'client_server.rejected',
                    'mcp_event' => 'client_server.rejected',
                    'run_id' => $message->runId,
                    'session_id' => $message->runId,
                    'server_name' => $name,
                    'error_class' => $e::class,
                    'error_message' => $this->sanitizeErrorMsg($e),
                ]);
            }
        }

        return $servers;
    }

    /** @param array<string, mixed> $logContext */
    private function logRefreshFailure(McpRefreshCatalogCommand $message, \Throwable $error, string $kind, array $logContext): void
    {
        $this->logger->warning('MCP catalog refresh did not complete', [
            ...$logContext,
            'event_type' => $kind,
            'error_class' => $error::class,
            'error_message' => $this->sanitizeErrorMsg($error),
        ]);
        $this->notifyRefreshFailure($message, $error, $kind);
    }

    private function notifyRefreshFailure(McpRefreshCatalogCommand $message, \Throwable $error, string $kind): void
    {
        $notification = new ModelNotificationDTO(
            id: '' !== trim($message->correlationId) ? $message->correlationId : Uuid::v7()->toRfc4122(),
            source: 'runtime', kind: $kind, severity: 'error', delivery: 'transcript',
            text: '' !== $error->getMessage() ? $error->getMessage() : $error::class,
            metadata: ['correlation_id' => $message->correlationId],
        );
        $payload = ModelNotificationCodec::toEventSpecs($this->normalizer, [$notification])[0]['payload'];
        ($this->consumerStdoutEvents ? $this->stdoutSink : $this->sink)->emit(new RuntimeEvent(RuntimeEventTypeEnum::ModelNotification->value, $message->runId, 0, $payload));
    }

    /**
     * After a final catalog write (never a partial one), the run's code mode functions may differ: its owner
     * refreshes the code_mode_runtime context between turns if they do.
     */
    private function requestContextRefresh(string $runId): void
    {
        try {
            $this->commands->dispatch(new RefreshCodeModeRuntimeContextDTO($runId));
        } catch (\Throwable $e) {
            // Intentional degradation: the catalog is written, and the listing catches up at the end of the next turn.
            $this->logger->warning('MCP code mode context refresh not requested', [
                'component' => 'mcp',
                'event_type' => 'catalog.context_refresh_failed',
                'mcp_event' => 'catalog.context_refresh_failed',
                'run_id' => $runId,
                'session_id' => $runId,
                'error_class' => $e::class,
                'error_message' => $this->sanitizeErrorMsg($e),
            ]);
        }
    }

    /**
     * Count total tools across all server entries in a catalog.
     */
    private function countTools(McpToolCatalogDTO $catalog): int
    {
        $count = 0;
        foreach ($catalog->servers as $entry) {
            $count += \count($entry->tools);
        }

        return $count;
    }

    /**
     * Write an empty catalog and log any inner write failure.
     *
     * Best-effort invalidation: if we cannot even write an empty catalog,
     * log the inner failure diagnostically so operators are aware that
     * stale tools may be visible to readers.
     */
    private function writeEmptyCatalogDiagnostic(string $runId, int $generation = 1): void
    {
        try {
            $this->catalogStore->write(
                $runId,
                McpToolCatalogDTO::empty($runId, max(1, $generation)),
            );
        } catch (\Throwable $inner) {
            $this->logger->warning('MCP catalog invalidation write also failed — stale tools may persist', [
                'component' => 'mcp',
                'event_type' => 'catalog.invalidation_failed',
                'mcp_event' => 'catalog.invalidation_failed',
                'run_id' => $runId,
                'session_id' => $runId,
                'error_class' => $inner::class,
                'error_message' => $this->sanitizeErrorMsg($inner),
            ]);
        }
    }

    /**
     * Produce a diagnostic-safe error message for log contexts.
     *
     * Delegates to {@see McpConnectionManager::sanitizeLogMessage()}
     * for consistent redaction. This is a thin pass-through to keep the
     * dependency direction clear (handler → connection manager static method).
     */
    private function sanitizeErrorMsg(\Throwable $e): string
    {
        return McpConnectionManager::sanitizeLogMessage($e->getMessage());
    }
}
