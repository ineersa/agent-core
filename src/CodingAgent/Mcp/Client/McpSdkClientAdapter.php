<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Mcp\Client;

use Ineersa\AgentCore\Contract\Hook\CancellationTokenInterface;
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
use Mcp\Schema\Content\AudioContent;
use Mcp\Schema\Content\BlobResourceContents;
use Mcp\Schema\Content\Content;
use Mcp\Schema\Content\EmbeddedResource;
use Mcp\Schema\Content\ImageContent;
use Mcp\Schema\Content\TextContent;
use Mcp\Schema\Content\TextResourceContents;
use Mcp\Schema\JsonRpc\Error as SdkError;

/**
 * Hatfield adapter wrapping the official PHP MCP SDK client.
 *
 * Translates the vendor client API to the Hatfield {@see McpClientInterface}
 * contract. Output-schema validation separately reuses the SDK validator
 * in Hatfield's MCP result mapper.
 *
 * All return types are Hatfield-owned or PHP-native arrays,
 * ensuring no vendor types leak to callers.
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
        private readonly ?McpOAuthDiagnostic $diagnostic,
        private readonly ?float $serverTimeoutSeconds = null,
    ) {
    }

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

        $content = [];
        foreach ($result->content as $item) {
            $mapped = $this->mapContent($item);
            if ($result->isError && $item instanceof TextContent && null !== $this->diagnostic) {
                $mapped['text'] = $this->diagnostic->redact($item->text);
            }
            $content[] = $mapped;
        }

        return [
            'content' => $content,
            'isError' => $result->isError,
            ...($result->hasStructuredContent() ? ['structuredContent' => $result->structuredContent] : []),
        ];
    }

    /**
     * Map a single SDK Content object to a PHP-native array.
     *
     * Handles all currently known MCP content types.
     * Throws for unsupported types to avoid silent data loss.
     *
     * @return array<string, mixed>
     */
    private function mapContent(Content $item): array
    {
        if ($item instanceof TextContent) {
            return [
                'type' => 'text',
                'text' => $item->text,
            ];
        }

        if ($item instanceof ImageContent) {
            return [
                'type' => 'image',
                'data' => $item->data,
                'mimeType' => $item->mimeType,
            ];
        }

        if ($item instanceof AudioContent) {
            return [
                'type' => 'audio',
                'data' => $item->data,
                'mimeType' => $item->mimeType,
            ];
        }

        if ($item instanceof EmbeddedResource) {
            return $this->mapEmbeddedResource($item);
        }

        throw new \RuntimeException(\sprintf('Unsupported MCP content type: "%s". Cannot safely map to native array.', $item->type));
    }

    /**
     * Map an EmbeddedResource to a PHP-native array, resolving the nested
     * TextResourceContents or BlobResourceContents.
     *
     * TODO Phase 3: preserve EmbeddedResource annotations and nested resource
     * _meta fields in the native return shape. These metadata fields are
     * intentionally not mapped in Phase 0 to keep the boundary minimal.
     *
     * @return array<string, mixed>
     */
    private function mapEmbeddedResource(EmbeddedResource $item): array
    {
        $entry = ['type' => 'resource'];

        $resource = $item->resource;

        if ($resource instanceof TextResourceContents) {
            $entry['resource'] = [
                'uri' => $resource->uri,
                'text' => $resource->text,
            ];
            if (null !== $resource->mimeType) {
                $entry['resource']['mimeType'] = $resource->mimeType;
            }
        } elseif ($resource instanceof BlobResourceContents) {
            $entry['resource'] = [
                'uri' => $resource->uri,
                'blob' => $resource->blob,
            ];
            if (null !== $resource->mimeType) {
                $entry['resource']['mimeType'] = $resource->mimeType;
            }
        } else {
            throw new \RuntimeException(\sprintf('Unsupported embedded resource type: "%s".', $resource::class));
        }

        return $entry;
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
