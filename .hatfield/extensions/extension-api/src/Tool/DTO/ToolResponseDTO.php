<?php

declare(strict_types=1);

namespace Ineersa\Hatfield\ExtensionApi\Tool\DTO;

final readonly class ToolResponseDTO
{
    /**
     * @param list<array<string, mixed>> $content
     * @param mixed                      $structuredContent any JSON value for scripts and extensions; null when absent
     */
    public function __construct(
        public array $content = [],
        public mixed $structuredContent = null,
        public bool $isError = false,
    ) {
    }
}
