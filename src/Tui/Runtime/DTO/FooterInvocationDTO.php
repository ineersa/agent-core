<?php

declare(strict_types=1);

namespace Ineersa\Tui\Runtime\DTO;

final readonly class FooterInvocationDTO
{
    public function __construct(
        public string $model,
        public string $reasoning,
        public bool $completed,
    ) {
    }
}
