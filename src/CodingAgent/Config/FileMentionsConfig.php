<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Config;

final readonly class FileMentionsConfig
{
    public function __construct(
        public bool $indexNonGit = false,
    ) {
    }
}
