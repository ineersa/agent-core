<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Mcp\Tool;

use Ineersa\AgentCore\Contract\Tool\ActiveToolSet;
use Ineersa\CodingAgent\Mcp\Catalog\McpToolDefinitionDTO;
use Ineersa\CodingAgent\Mcp\Config\McpConfigLoader;
use Ineersa\CodingAgent\Mcp\Exception\McpDiscoveryNotAvailableException;
use Ineersa\CodingAgent\Tool\CodeModeTool;

final readonly class McpDiscoveryService
{
    public function __construct(private McpToolRegistrar $registrar, private McpConfigLoader $configLoader)
    {
    }

    public function project(ActiveToolSet $active, string $runId): ActiveToolSet
    {
        if (!\in_array(CodeModeTool::NAME, $active->toolNames, true) || !\in_array(CodeModeTool::NAME, $active->allowListNames, true)) {
            return $active;
        }

        $servers = $this->servers($active, $runId);
        $hidden = [];
        $descriptions = [];
        if ([] !== $servers) {
            $config = $this->configLoader->load();
            foreach ($servers as $server => $entry) {
                if ('codemode' !== ($config->servers[$server]->discovery ?? 'direct')) {
                    continue;
                }
                foreach ($entry['tools'] as $tool) {
                    $hidden[$tool->hatfieldName] = true;
                }
                $descriptions[] = $server.': '.$entry['description'];
            }
        }
        if ([] === $hidden) {
            return $active;
        }

        return new ActiveToolSet(
            toolNames: array_values(array_diff($active->toolNames, array_keys($hidden))),
            allowListNames: $active->allowListNames,
            executionModes: $active->executionModes,
            timeoutSeconds: $active->timeoutSeconds,
            modelContext: "## MCP tool discovery\nSome MCP tools are not declared directly. In code_mode, use searchTools(query, server, limit) to find tools, describeTool(name) for the exact input schema, or describeServer(server, limit) to inspect a server. Invoke tools with tool(name, arguments).\n\n".implode("\n", $descriptions),
        );
    }

    /**
     * @param array{query?: string, name?: string, server?: ?string, limit?: int} $arguments
     *
     * @return array<string, mixed>
     */
    public function inspect(ActiveToolSet $active, string $runId, string $operation, array $arguments): array
    {
        $value = $arguments['query'] ?? $arguments['name'] ?? $arguments['server'] ?? '';
        $limit = $arguments['limit'] ?? 20;
        $server = $arguments['server'] ?? null;

        $servers = $this->servers($active, $runId);
        $server = 'describe_server' === $operation ? $value : $server;
        if (null !== $server && !isset($servers[$server])) {
            throw new McpDiscoveryNotAvailableException('MCP server not available.');
        }
        if ('describe_server' === $operation) {
            $entry = $servers[$value];

            return [
                'server' => $value,
                'description' => $entry['description'],
                'toolCount' => \count($entry['tools']),
                'tools' => array_map(self::summarize(...), \array_slice($entry['tools'], 0, $limit)),
                'truncated' => \count($entry['tools']) > $limit,
            ];
        }
        $tools = [];
        foreach ($servers as $name => $entry) {
            if (null === $server || $server === (string) $name) {
                array_push($tools, ...$entry['tools']);
            }
        }
        if ('describe_tool' === $operation) {
            foreach ($tools as $tool) {
                if ($tool->hatfieldName === $value) {
                    return self::summarize($tool) + ['inputSchema' => $tool->inputSchema, 'outputSchema' => $tool->outputSchema];
                }
            }

            throw new McpDiscoveryNotAvailableException('MCP tool not available.');
        }

        $query = mb_strtolower(trim($value));
        foreach ($tools as $tool) {
            if ($query === mb_strtolower($tool->hatfieldName) || $query === mb_strtolower($tool->mcpName)) {
                return ['matches' => [self::summarize($tool)], 'truncated' => false];
            }
        }
        $terms = preg_split('/\\s+/u', $query, -1, \PREG_SPLIT_NO_EMPTY);
        $terms = false === $terms ? [] : $terms;
        $scored = [];
        foreach ($tools as $tool) {
            $parts = array_filter(explode('_', mb_strtolower($tool->mcpName)), static fn (string $part): bool => '' !== $part);
            $runtimeName = mb_strtolower($tool->hatfieldName);
            $score = 0;
            foreach ($terms as $term) {
                $score += match (true) {
                    \in_array($term, $parts, true) => 10,
                    array_any($parts, static fn (string $part): bool => str_contains($part, $term)) => 5,
                    str_contains($runtimeName, $term) => 3,
                    1 === preg_match('/\\b'.preg_quote($term, '/').'\\b/iu', $tool->description) => 4,
                    default => 0,
                };
            }
            if ($score > 0) {
                $scored[] = ['score' => $score, 'tool' => $tool];
            }
        }
        // PHP's stable sort preserves catalog order for ties.
        usort($scored, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);

        return [
            'matches' => array_map(static fn (array $match): array => self::summarize($match['tool']), \array_slice($scored, 0, $limit)),
            'truncated' => \count($scored) > $limit,
        ];
    }

    /** @return array<string, array{description: string, tools: list<McpToolDefinitionDTO>}> */
    private function servers(ActiveToolSet $active, string $runId): array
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
            $servers[$entry->serverName] = ['description' => $description, 'tools' => $tools];
        }

        return $servers;
    }

    /** @return array{name: string, server: string, description: string} */
    private static function summarize(McpToolDefinitionDTO $tool): array
    {
        return ['name' => $tool->hatfieldName, 'server' => $tool->serverName, 'description' => $tool->description];
    }
}
