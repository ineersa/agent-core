<?php

declare(strict_types=1);

namespace Ineersa\Hatfield\ExtensionApi\Tool\DTO;

final readonly class ToolResponseDTO
{
    /**
     * @param list<array<string, mixed>> $content
     * @param array<string, mixed>|null  $structuredContent
     */
    public function __construct(
        public array $content = [],
        public ?array $structuredContent = null,
        public bool $isError = false,
    ) {
    }
}
