<?php

declare(strict_types=1);

namespace Ineersa\Hatfield\ExtensionApi\Tool\DTO;

final readonly class ToolResponseDTO
{
    /**
     * @param list<array<string, mixed>> $content
     */
    public function __construct(
        public array $content = [],
        public mixed $structuredContent = null,
        public bool $isError = false,
        public bool $explicitNullStructuredContent = false,
    ) {
    }
}
