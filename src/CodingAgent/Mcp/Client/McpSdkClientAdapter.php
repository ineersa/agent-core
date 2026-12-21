<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Mcp\Client;

use Ineersa\AgentCore\Contract\Hook\CancellationTokenInterface;
use Ineersa\AgentCore\Contract\Tool\DiagnosticMessageSanitizer;
use Ineersa\CodingAgent\Mcp\Auth\McpOAuthDiagnostic;
use Ineersa\CodingAgent\Mcp\Exception\McpInteractionRequiredException;
use Mcp\Client\CancellationTokenInterface as SdkCancellationTokenInterface;
use Mcp\Client\Client as SdkClient;
use Mcp\Client\Exception\AuthorizationException as SdkAuthorizationException;
use Mcp\Client\Exception\ConnectionException as SdkConnectionException;
use Mcp\Client\Exception\RequestCancelledException as SdkRequestCancelledException;
use Mcp\Client\Exception\RequestException as SdkRequestException;
use Mcp\Client\Exception\TimeoutException as SdkTimeoutException;
use Mcp\Client\Transport\TransportInterface;
use Mcp\Schema\Content\Content;
use Mcp\Schema\Content\EmbeddedResource;
use Mcp\Schema\Content\TextContent;
use Mcp\Schema\Content\TextResourceContents;
use Mcp\Schema\JsonRpc\Error as SdkError;

/**
 * Hatfield adapter wrapping the official PHP MCP SDK client.
 *
 * Translates the vendor client API to Hatfield-owned or PHP-native types, so no
 * `Mcp\*` vendor type leaks to callers and SDK churn stays inside this class.
 * Output-schema validation separately reuses the SDK validator in Hatfield's
 * MCP result mapper.
 */
final class McpSdkClientAdapter
{
    /**
     * @param SdkClient          $client    Pre-built SDK client (from McpSdkClientFactory)
     * @param TransportInterface $transport Pre-built transport (from McpSdkClientFactory)
     */
    public function __construct(
        private readonly SdkClient $client,
        private readonly TransportInterface $transport,
        private readonly ?McpOAuthDiagnostic $diagnostic,
        private readonly ?float $serverTimeoutSeconds = null,
    ) {
    }

    /**
     * Connect to the configured MCP server transport.
     *
     * @throws McpClientConnectionException if connection or initialization fails
     */
    public function connect(): void
    {
        try {
            $this->client->connect($this->transport);
        } catch (SdkConnectionException $e) {
            if ($e->getPrevious() instanceof McpInteractionRequiredException) {
                throw $this->safeFailure($e->getPrevious());
            }
            if ($e->getPrevious() instanceof SdkAuthorizationException) {
                throw $this->safeFailure($e->getPrevious());
            }

            throw new McpClientConnectionException($this->safeMessage($e), $e->getCode(), $this->safePrevious($e));
        } catch (\Throwable $e) {
            throw $this->safeFailure($e);
        }
    }

    public function disconnect(): void
    {
        try {
            $this->client->disconnect();
        } catch (\Throwable $e) {
            throw $this->safeFailure($e);
        }
    }

    public function isConnected(): bool
    {
        return $this->client->isConnected();
    }

    /**
     * List the tools of the connected server.
     *
     * @return list<array{name: string, description?: string|null, inputSchema: array<string, mixed>, outputSchema?: array<string, mixed>}>
     */
    public function listTools(): array
    {
        $tools = [];
        $seenCursors = [];
        $cursor = null;

        do {
            try {
                $result = $this->client->listTools($cursor);
            } catch (\Throwable $e) {
                throw $this->safeFailure($e);
            }

            foreach ($result->tools as $tool) {
                $definition = [
                    'name' => $tool->name,
                    'description' => $tool->description,
                    'inputSchema' => $tool->inputSchema,
                ];
                if (null !== $tool->outputSchema) {
                    $definition['outputSchema'] = $tool->outputSchema;
                }
                if (null !== $this->diagnostic && $this->diagnostic->containsObservedSensitiveMaterial($definition)) {
                    throw new McpClientInvocationException('MCP server returned tool metadata containing OAuth credentials or an authorization URL.');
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

    /**
     * Call a tool on the connected MCP server.
     *
     * @param array<string, mixed> $arguments Tool arguments
     *
     * @return array{content: list<array<string, mixed>>, isError: bool, structuredContent?: mixed}
     */
    public function callTool(string $name, array $arguments = [], ?CancellationTokenInterface $cancellationToken = null, ?int $timeoutSeconds = null): array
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
            throw new McpClientInterruptedException($this->safeMessage($e), (int) $e->getCode(), $this->safePrevious($e));
        } catch (SdkConnectionException $e) {
            throw new McpClientInvocationException($this->safeMessage($e), (int) $e->getCode(), $this->safePrevious($e));
        } catch (\Throwable $e) {
            throw $this->safeFailure($e);
        }

        return [
            'content' => array_map(fn (Content $item): array => $this->mapContent($item, $result->isError), $result->content),
            'isError' => $result->isError,
            ...($result->hasStructuredContent() ? ['structuredContent' => $result->structuredContent] : []),
        ];
    }

    /** @return array<string, mixed> */
    private function mapContent(Content $item, bool $isError): array
    {
        $content = $item->jsonSerialize();
        if ($isError && $item instanceof TextContent) {
            $content['text'] = $this->redactErrorText($item->text);
        }
        if ($item instanceof EmbeddedResource) {
            $content['resource'] = $item->resource->jsonSerialize();
            if ($isError && $item->resource instanceof TextResourceContents) {
                $content['resource']['text'] = $this->redactErrorText($item->resource->text);
            }
        }
        unset($content['_meta'], $content['resource']['_meta']);

        // Decode SDK metadata DTOs to JSON objects, not associative arrays.
        // The large text and base64 strings need no serialization round trip.
        foreach ($content as $key => $value) {
            if ('resource' !== $key && (\is_object($value) || \is_array($value))) {
                $content[$key] = json_decode(json_encode($value, \JSON_THROW_ON_ERROR), flags: \JSON_THROW_ON_ERROR);
            }
        }

        return $content;
    }

    private function redactErrorText(string $text): string
    {
        return $this->diagnostic?->redactToolOutput($text) ?? DiagnosticMessageSanitizer::redact($text);
    }

    private function safeMessage(\Throwable $error): string
    {
        return $this->diagnostic?->redact($error->getMessage()) ?? $error->getMessage();
    }

    private function safePrevious(\Throwable $error): ?\Throwable
    {
        // An OAuth SDK chain can retain unsanitized response details.
        return null === $this->diagnostic ? $error : null;
    }

    private function safeFailure(\Throwable $error): \Throwable
    {
        if (null === $this->diagnostic) {
            return $error;
        }

        if ($error instanceof McpInteractionRequiredException) {
            return new McpInteractionRequiredException($error->serverName, $this->diagnostic->redact($error->diagnostic));
        }

        if ($error instanceof SdkAuthorizationException) {
            return new SdkAuthorizationException($this->safeMessage($error), (int) $error->getCode());
        }

        if ($error instanceof SdkRequestException) {
            $origin = $error->getError();

            return new SdkRequestException(
                $this->safeMessage($error),
                (int) $error->getCode(),
                error: null === $origin ? null : new SdkError(null, $origin->code, $this->diagnostic->redact($origin->message)),
            );
        }

        return new McpClientInvocationException($this->safeMessage($error), (int) $error->getCode());
    }
}
