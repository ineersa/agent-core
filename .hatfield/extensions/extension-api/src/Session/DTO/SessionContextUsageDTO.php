<?php

declare(strict_types=1);

namespace Ineersa\Hatfield\ExtensionApi\Session\DTO;

/** Latest context-window usage, not cumulative billing tokens. Null fields are unknown. */
final readonly class SessionContextUsageDTO
{
    public function __construct(
        public ?string $model,
        public ?int $contextTokens,
        public ?int $contextWindow,
        public ?string $reasoning = null,
    ) {
    }
}
