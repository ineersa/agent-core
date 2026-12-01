<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Mcp\Tool;

use Ineersa\AgentCore\Contract\Tool\ActiveToolSet;
use Ineersa\CodingAgent\Mcp\Catalog\McpServerCatalogEntryDTO;
use Ineersa\CodingAgent\Mcp\Catalog\McpToolDefinitionDTO;
use Ineersa\CodingAgent\Mcp\DTO\McpServerDescriptionDTO;
use Ineersa\CodingAgent\Mcp\DTO\McpToolDescriptionDTO;
use Ineersa\CodingAgent\Mcp\DTO\McpToolSearchResultDTO;
use Ineersa\CodingAgent\Mcp\DTO\McpToolSummaryDTO;
use Ineersa\CodingAgent\Mcp\Exception\McpDiscoveryNotAvailableException;

final readonly class McpDiscoveryService
{
    public function __construct(private McpToolRegistrar $registrar)
    {
    }

    public function searchTools(ActiveToolSet $active, string $runId, string $query, ?string $server = null, int $limit = 20): McpToolSearchResultDTO
    {
        $servers = $this->availableServers($active, $runId);
        // Models pass an empty selector to mean "no server filter"; only a named server narrows the search.
        if (null !== $server && '' !== trim($server)) {
            $servers = [$server => $this->requireServer($servers, $server)];
        }
        $query = mb_strtolower(trim($query));
        $tools = [];
        foreach ($servers as $entry) {
            array_push($tools, ...$entry->tools);
        }
        foreach ($tools as $tool) {
            if ($query === mb_strtolower($tool->hatfieldName) || $query === mb_strtolower($tool->mcpName)) {
                return new McpToolSearchResultDTO([self::summarize($tool)], false);
            }
        }

        $terms = preg_split('/\s+/u', $query, -1, \PREG_SPLIT_NO_EMPTY);
        $terms = false === $terms ? [] : $terms;
        $scores = [];
        foreach ($tools as $index => $tool) {
            $score = $this->score($tool, $terms);
            if ($score > 0) {
                $scores[$index] = $score;
            }
        }
        // Stable sorting retains catalog order for equal scores.
        arsort($scores, \SORT_NUMERIC);
        $matches = [];
        foreach (\array_slice(array_keys($scores), 0, $limit) as $index) {
            $matches[] = self::summarize($tools[$index]);
        }

        return new McpToolSearchResultDTO($matches, \count($scores) > $limit);
    }

    public function describeTool(ActiveToolSet $active, string $runId, string $name): McpToolDescriptionDTO
    {
        foreach ($this->availableServers($active, $runId) as $server) {
            foreach ($server->tools as $tool) {
                if ($tool->hatfieldName === $name) {
                    return new McpToolDescriptionDTO($tool->hatfieldName, $tool->serverName, $tool->description, $tool->inputSchema, $tool->outputSchema);
                }
            }
        }

        throw new McpDiscoveryNotAvailableException('MCP tool not available.');
    }

    public function describeServer(ActiveToolSet $active, string $runId, string $server, int $limit = 20): McpServerDescriptionDTO
    {
        $entry = $this->requireServer($this->availableServers($active, $runId), $server);

        return new McpServerDescriptionDTO(
            $server,
            $entry->description ?? '',
            \count($entry->tools),
            array_map(self::summarize(...), \array_slice($entry->tools, 0, $limit)),
            \count($entry->tools) > $limit,
        );
    }

    /** @return array<string, McpServerCatalogEntryDTO> */
    public function availableServers(ActiveToolSet $active, string $runId): array
    {
        [$catalog, $owned] = $this->registrar->registeredCatalog($runId);
        $permitted = array_intersect_key($owned, array_fill_keys($active->allowListNames, true));
        $servers = [];
        foreach ($catalog->servers ?? [] as $entry) {
            $tools = array_values(array_filter($entry->tools, static fn (McpToolDefinitionDTO $tool): bool => isset($permitted[$tool->hatfieldName])));
            if ([] === $tools) {
                continue;
            }
            $description = trim($entry->description ?? '');
            if ('' === $description || \count($tools) !== \count($entry->tools)) {
                $names = array_map(static fn (McpToolDefinitionDTO $tool): string => $tool->hatfieldName, \array_slice($tools, 0, 10));
                $description = 'Server '.$entry->serverName.' provides tools like: '.implode(', ', $names);
            }
            $servers[$entry->serverName] = new McpServerCatalogEntryDTO(
                serverName: $entry->serverName,
                transport: $entry->transport,
                status: $entry->status,
                tools: $tools,
                description: $description,
                discovery: $entry->discovery,
            );
        }

        return $servers;
    }

    /** @param array<string, McpServerCatalogEntryDTO> $servers */
    private function requireServer(array $servers, string $name): McpServerCatalogEntryDTO
    {
        return $servers[$name] ?? throw new McpDiscoveryNotAvailableException('MCP server not available.');
    }

    /** @param list<string> $terms */
    private function score(McpToolDefinitionDTO $tool, array $terms): int
    {
        $parts = array_filter(explode('_', mb_strtolower($tool->mcpName)), static fn (string $part): bool => '' !== $part);
        $runtimeName = mb_strtolower($tool->hatfieldName);
        $score = 0;
        foreach ($terms as $term) {
            $score += match (true) {
                \in_array($term, $parts, true) => 10,
                array_any($parts, static fn (string $part): bool => str_contains($part, $term)) => 5,
                str_contains($runtimeName, $term) => 3,
                1 === preg_match('/\b'.preg_quote($term, '/').'\b/iu', $tool->description) => 4,
                default => 0,
            };
        }

        return $score;
    }

    private static function summarize(McpToolDefinitionDTO $tool): McpToolSummaryDTO
    {
        return new McpToolSummaryDTO($tool->hatfieldName, $tool->serverName, $tool->description);
    }
}
