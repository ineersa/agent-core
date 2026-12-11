<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tool\Cli;

use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Output\OutputInterface;

/** `hatfield mcp …` from a bash tool call of a session; see {@see HatfieldCliClient}. */
#[AsCommand(name: 'mcp', description: 'Find and call the session\'s MCP tools from a bash tool call', help: HatfieldCliClient::HELP)]
final readonly class McpCommand
{
    public function __construct(private HatfieldCliClient $client)
    {
    }

    /** @param list<string> $tokens */
    public function __invoke(
        OutputInterface $output,
        #[Argument(description: 'servers, search <query>, describe <server>[/<tool>], or an MCP tool and its flags after --')]
        array $tokens = [],
        // bin/console resolves it and changes into it before the kernel boots; the shim passes the session's.
        #[Option(description: 'Working directory of the session (defaults to current CWD)')]
        string $cwd = '',
    ): int {
        return $this->client->run($output, 'mcp', $tokens);
    }
}
