<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Mcp\Catalog;

/**
 * Full session MCP tool catalog — the root object written to the catalog file.
 *
 * Carries the generation readers compare to see a refresh, and a per-server map
 * of discovered tools. Files written before the schema version, generation time
 * and config hash were dropped still load: unknown keys are ignored.
 */
final readonly class McpToolCatalogDTO
{
    /**
     * @param string                                  $runId      Session/run identifier
     * @param int                                     $generation Monotonic generation counter
     * @param array<string, McpServerCatalogEntryDTO> $servers    Server entries keyed by server name
     */
    public function __construct(
        public string $runId = '',
        public int $generation = 0,
        public array $servers = [],
        // Monotonic seconds on the controller and worker host, present only while initial discovery is pending (including partial snapshots).
        public ?float $startupDeadline = null,
    ) {
    }

    /**
     * Serialize to the catalog JSON file shape.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $serverArrays = [];
        foreach ($this->servers as $name => $entry) {
            $serverArrays[$name] = $entry->toArray();
        }

        return [
            'runId' => $this->runId,
            'generation' => $this->generation,
            'servers' => $serverArrays,
            ...(null === $this->startupDeadline ? [] : ['startupDeadline' => $this->startupDeadline]),
        ];
    }

    /**
     * Hydrate from a decoded catalog JSON array.
     *
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $servers = [];
        if (isset($data['servers']) && (\is_array($data['servers']) || $data['servers'] instanceof \stdClass)) {
            foreach ($data['servers'] as $name => $serverData) {
                if (\is_array($serverData) || $serverData instanceof \stdClass) {
                    $servers[(string) $name] = McpServerCatalogEntryDTO::fromArray((array) $serverData);
                }
            }
        }

        return new self(
            runId: (string) ($data['runId'] ?? ''),
            generation: isset($data['generation']) ? (int) $data['generation'] : 0,
            servers: $servers,
            startupDeadline: isset($data['startupDeadline']) ? (float) $data['startupDeadline'] : null,
        );
    }

    /**
     * Create an empty/failed catalog for a run with no valid servers.
     *
     * Used when config load fails or no servers are configured — ensures
     * stale tools from a previous catalog are not silently retained.
     */
    public static function empty(string $runId, int $generation = 1): self
    {
        return new self(runId: $runId, generation: $generation);
    }
}
