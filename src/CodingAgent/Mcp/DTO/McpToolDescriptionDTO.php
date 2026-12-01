<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Mcp\DTO;

use Symfony\Component\Serializer\Attribute\SerializedName;

final readonly class McpToolDescriptionDTO
{
    /**
     * @param array<string, mixed>      $inputSchema
     * @param array<string, mixed>|null $outputSchema
     */
    public function __construct(
        public string $name,
        public string $server,
        public string $description,
        #[SerializedName('inputSchema')]
        public array $inputSchema,
        #[SerializedName('outputSchema')]
        public ?array $outputSchema,
    ) {
    }
}
