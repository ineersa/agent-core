<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Mcp\DTO;

use Symfony\Component\Serializer\Attribute\SerializedName;

final readonly class McpServerDescriptionDTO
{
    /** @param list<McpToolSummaryDTO> $tools */
    public function __construct(
        public string $server,
        public string $description,
        #[SerializedName('toolCount')]
        public int $toolCount,
        public array $tools,
        public bool $truncated,
    ) {
    }
}
