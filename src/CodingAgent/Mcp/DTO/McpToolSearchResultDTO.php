<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Mcp\DTO;

final readonly class McpToolSearchResultDTO
{
    /** @param list<McpToolSummaryDTO> $matches */
    public function __construct(
        public array $matches,
        public bool $truncated,
    ) {
    }
}
