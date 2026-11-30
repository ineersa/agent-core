<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Mcp\Client;

use Ineersa\AgentCore\Contract\Hook\CancellationTokenInterface;
use Mcp\Client\CancellationTokenInterface as SdkCancellationTokenInterface;
use Mcp\Client\Client as SdkClient;
use Mcp\Client\Exception\ConnectionException as SdkConnectionException;
use Mcp\Client\Exception\RequestCancelledException as SdkRequestCancelledException;
use Mcp\Client\Exception\TimeoutException as SdkTimeoutException;
use Mcp\Client\Transport\TransportInterface;
use Mcp\Schema\Result\CallToolResult;

/**
 * Hatfield adapter wrapping the official PHP MCP SDK client.
 *
 * Translates the vendor client API to the Hatfield {@see McpClientInterface}
 * contract, preserving native tool results.
 */
final class McpSdkClientAdapter implements McpClientInterface
{
    /**
     * @param SdkClient          $client    Pre-built SDK client (from McpSdkClientFactory)
     * @param TransportInterface $transport Pre-built transport (from McpSdkClientFactory)
     */
    public function __construct(
        private readonly SdkClient $client,
        private readonly TransportInterface $transport,
        private readonly ?float $serverTimeoutSeconds = null,
    ) {
    }

    public function connect(): void
    {
        try {
            $this->client->connect($this->transport);
        } catch (SdkConnectionException $e) {
            throw new McpClientConnectionException($e->getMessage(), $e->getCode(), $e);
        }
    }

    public function disconnect(): void
    {
        $this->client->disconnect();
    }

    public function isConnected(): bool
    {
        return $this->client->isConnected();
    }

    /**
     * @return list<array{name: string, description?: string|null, inputSchema: array<string, mixed>, outputSchema?: array<string, mixed>}>
     */
    public function listTools(): array
    {
        $tools = [];
        $seenCursors = [];
        $cursor = null;

        do {
            $result = $this->client->listTools($cursor);

            foreach ($result->tools as $tool) {
                $definition = [
                    'name' => $tool->name,
                    'description' => $tool->description,
                    'inputSchema' => $tool->inputSchema,
                ];
                if (null !== $tool->outputSchema) {
                    $definition['outputSchema'] = $tool->outputSchema;
                }
                $tools[] = $definition;
            }

            $cursor = $result->nextCursor;
            if (null !== $cursor) {
                // Fail discovery instead of returning a partial catalog from a looping server.
                if (isset($seenCursors[$cursor])) {
                    throw new \RuntimeException('MCP tools/list repeated cursor.');
                }

                $seenCursors[$cursor] = true;
            }
        } while (null !== $cursor);

        return $tools;
    }

    public function callTool(string $name, array $arguments = [], ?CancellationTokenInterface $cancellationToken = null, ?int $timeoutSeconds = null): CallToolResult
    {
        $sdkToken = null === $cancellationToken ? null : new class($cancellationToken) implements SdkCancellationTokenInterface {
            public function __construct(private readonly CancellationTokenInterface $token)
            {
            }

            public function isCancellationRequested(): bool
            {
                return $this->token->isCancellationRequested();
            }
        };

        $effectiveTimeout = match (true) {
            null === $timeoutSeconds => $this->serverTimeoutSeconds,
            null === $this->serverTimeoutSeconds => (float) $timeoutSeconds,
            default => min($this->serverTimeoutSeconds, (float) $timeoutSeconds),
        };

        try {
            $result = $this->client->callTool($name, $arguments, cancellation: $sdkToken, timeoutSeconds: $effectiveTimeout);
        } catch (SdkRequestCancelledException|SdkTimeoutException $e) {
            throw new McpClientInterruptedException($e->getMessage(), (int) $e->getCode(), $e);
        } catch (SdkConnectionException $e) {
            throw new McpClientInvocationException($e->getMessage(), (int) $e->getCode(), $e);
        }

        return $result;
    }
}
