<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Acp;

use Ineersa\CodingAgent\CLI\AgentStartup;
use Ineersa\CodingAgent\Migrations\StartupDatabaseMigrator;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;

/**
 * ACP (Agent Client Protocol) front-end: an editor or other ACP client drives Hatfield sessions
 * over the standard streams instead of the TUI.
 */
#[AsCommand(
    name: 'acp',
    description: 'Serve Hatfield as an ACP (Agent Client Protocol) agent on stdin and stdout',
    help: <<<'HELP'
Speaks the Agent Client Protocol on stdin and stdout for editors and other ACP clients.
Every session runs in the current directory (or --cwd); session/load resumes a stored session
and replays its conversation. Standard output carries the protocol alone: logs go to the logger.

  hatfield acp
  hatfield acp --cwd=/path/to/project
HELP
)]
final class AcpCommand
{
    public function __construct(
        private readonly AgentStartup $agentStartup,
        private readonly StartupDatabaseMigrator $startupDatabaseMigrator,
        private readonly AcpAgentProcess $agentProcess,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function __invoke(
        Application $application,

        #[Option(description: 'Working directory for session/storage resolution (defaults to current CWD)')]
        string $cwd = '',

        #[Option(description: 'Comma-separated allowlist of model-visible tool names (all tools visible when omitted)')]
        string $tools = '',

        #[Option(description: 'Comma-separated denylist of tool names to hide from the model')]
        string $toolsExcluded = '',
    ): int {
        // Standard output carries the protocol alone: PHP's error output goes to standard error.
        ini_set('display_errors', 'stderr');

        try {
            ($this->agentStartup)($cwd, false, [], [], false, [], $tools, $toolsExcluded);

            // Run pending database migrations before any session client accesses the DB.
            ($this->startupDatabaseMigrator)();

            $this->agentProcess->run($application->getVersion());

            return 0;
        } catch (\Throwable $e) {
            $this->logger->error('Unhandled exception in acp command', [
                'component' => 'acp',
                'event_type' => 'acp.command_failed',
                'exception' => $e,
            ]);

            throw $e;
        }
    }
}
