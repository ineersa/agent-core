<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tool\Cli\DTO;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * One `hatfield` CLI request, sent from a running bash call to the session's
 * tool consumer. The host answers on the reply queue named by requestId.
 */
final readonly class CliToolCallDTO
{
    /**
     * @param array<string, mixed>                    $arguments arguments given with --json
     * @param array<string, string|true|list<string>> $flags     raw --flag values, typed by the host from the tool's schema
     */
    public function __construct(
        #[Assert\Regex('/^[a-f0-9]{32}$/D')] public string $requestId,
        #[Assert\NotBlank, Assert\Length(max: 255)] public string $runId,
        #[Assert\NotBlank, Assert\Length(max: 1024)] public string $owner,
        #[Assert\Choice(choices: ['mcp', 'tools'])] public string $group,
        #[Assert\Choice(choices: ['call', 'list', 'describe', 'search', 'servers'])] public string $operation,
        #[Assert\Length(max: 1024)] public string $name = '',
        public array $arguments = [],
        public array $flags = [],
    ) {
    }
}
