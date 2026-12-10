<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Mcp\Tool;

use Ineersa\CodingAgent\Mcp\Catalog\McpServerCatalogStatusEnum;
use Ineersa\CodingAgent\Mcp\Catalog\McpToolCatalogDTO;
use Ineersa\CodingAgent\Mcp\Config\McpConfigDTO;
use Ineersa\CodingAgent\Mcp\Config\McpServerAvailabilityEnum;

/**
 * Maps session MCP catalogs to runtime tool names by server availability.
 */
final readonly class McpServerToolAvailability
{
    /**
     * The tools a parent run is not offered: those of servers marked availability=specific, and those of a
     * configured server taken out of the files that the catalog lists until it is written again. A server the
     * client gave the run declares no availability and is for every agent.
     *
     * @return list<string> hatfield MCP tool names
     */
    public function hiddenFromParentRuntimeToolNames(?McpToolCatalogDTO $catalog, McpConfigDTO $config): array
    {
        if (null === $catalog) {
            return [];
        }

        $names = [];
        foreach ($catalog->servers as $serverEntry) {
            if (McpServerCatalogStatusEnum::CONNECTED !== $serverEntry->status || $serverEntry->client) {
                continue;
            }

            $serverDef = $config->servers[$serverEntry->serverName] ?? null;
            if (null !== $serverDef && McpServerAvailabilityEnum::Specific !== $serverDef->availability) {
                continue;
            }

            foreach ($serverEntry->tools as $toolDef) {
                $names[$toolDef->hatfieldName] = true;
            }
        }

        return array_keys($names);
    }
}
