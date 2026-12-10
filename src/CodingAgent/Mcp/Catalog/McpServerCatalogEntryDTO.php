<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Mcp\Catalog;

use Ineersa\CodingAgent\Mcp\Config\McpServerDiscoveryEnum;

/**
 * Catalog entry for a single MCP server.
 *
 * Records whether discovery succeeded or failed and, when connected,
 * the list of discovered tools.
 */
final readonly class McpServerCatalogEntryDTO
{
    /**
     * @param string                     $serverName   Server name key
     * @param string                     $transport    Transport type: "stdio" | "http"
     * @param McpServerCatalogStatusEnum $status       Discovery outcome
     * @param string|null                $errorMessage Diagnostic-safe error message when failed
     * @param list<McpToolDefinitionDTO> $tools        Discovered tools (empty on failure)
     * @param bool                       $client       Given by the session's client rather than configured in a file
     */
    public function __construct(
        public string $serverName,
        public string $transport,
        public McpServerCatalogStatusEnum $status,
        public ?string $errorMessage = null,
        public array $tools = [],
        public ?string $description = null,
        public McpServerDiscoveryEnum $discovery = McpServerDiscoveryEnum::Direct,
        public bool $client = false,
    ) {
    }

    /**
     * Serialize to the catalog JSON shape.
     *
     * @return array{serverName: string, transport: string, status: string, errorMessage: string|null, tools: list<array>, description: string|null, discovery: string, client: bool}
     */
    public function toArray(): array
    {
        return [
            'serverName' => $this->serverName,
            'transport' => $this->transport,
            'status' => $this->status->value,
            'errorMessage' => $this->errorMessage,
            'description' => $this->description,
            'discovery' => $this->discovery->value,
            'client' => $this->client,
            'tools' => array_map(static fn (McpToolDefinitionDTO $t) => $t->toArray(), $this->tools),
        ];
    }

    /**
     * Hydrate from a catalog JSON entry.
     *
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $tools = [];
        if (isset($data['tools']) && \is_array($data['tools'])) {
            foreach ($data['tools'] as $toolData) {
                if (\is_array($toolData) || $toolData instanceof \stdClass) {
                    $tools[] = McpToolDefinitionDTO::fromArray((array) $toolData);
                }
            }
        }

        $status = McpServerCatalogStatusEnum::tryFrom((string) ($data['status'] ?? ''))
            ?? McpServerCatalogStatusEnum::FAILED;

        return new self(
            serverName: (string) ($data['serverName'] ?? ''),
            transport: (string) ($data['transport'] ?? 'unknown'),
            status: $status,
            errorMessage: isset($data['errorMessage']) && \is_string($data['errorMessage'])
                ? $data['errorMessage']
                : null,
            tools: $tools,
            description: \is_string($data['description'] ?? null) ? $data['description'] : null,
            discovery: McpServerDiscoveryEnum::from($data['discovery'] ?? McpServerDiscoveryEnum::Direct->value),
            client: true === ($data['client'] ?? false),
        );
    }
}
