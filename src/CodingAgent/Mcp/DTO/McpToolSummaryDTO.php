<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Mcp\DTO;

final readonly class McpToolSummaryDTO
{
    public function __construct(
        public string $name,
        public string $server,
        public string $description,
    ) {
    }
}
