<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tool\Cli\DTO;

/** The host's answer to one CliToolCallDTO: what the CLI prints, and its exit code. */
final readonly class CliToolCallReplyDTO
{
    public function __construct(
        public string $requestId,
        public int $exitCode,
        public string $output,
    ) {
    }
}
