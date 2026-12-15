<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Acp;

use Ineersa\AcpSdk\Transport\StreamTransport;
use Ineersa\CodingAgent\Acp\DTO\AcpProcessOptions;
use Ineersa\CodingAgent\CLI\AgentStartup;
use Ineersa\CodingAgent\Config\ModelSelectionService;
use Ineersa\CodingAgent\Migrations\StartupDatabaseMigrator;
use Ineersa\CodingAgent\Tool\ToolFilterRuntimeConfig;
use Ineersa\CodingAgent\Tool\ToolSurfaceModeEnum;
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
--model and --reasoning are what a new session starts with; --temporary makes every session a
temporary one, deleted when this process ends and never listed or resumable.

  hatfield acp
  hatfield acp --cwd=/path/to/project
  hatfield acp --model=provider/model --reasoning=high --temporary
HELP
)]
final class AcpCommand
{
    public function __construct(
        private readonly AgentStartup $agentStartup,
        private readonly StartupDatabaseMigrator $startupDatabaseMigrator,
        private readonly AcpAgentProcess $agentProcess,
        private readonly ModelSelectionService $modelSelectionService,
        private readonly LoggerInterface $logger,
        private readonly ToolFilterRuntimeConfig $toolFilters,
    ) {
    }

    public function __invoke(
        Application $application,

        #[Option(description: 'Working directory for session/storage resolution (defaults to current CWD)')]
        string $cwd = '',

        #[Option(description: 'Comma-separated allowlist of model-visible tool names, or `none` for no tool at all (all tools visible when omitted)')]
        string $tools = '',

        #[Option(description: 'Comma-separated denylist of tool names to hide from the model')]
        string $toolsExcluded = '',

        #[Option(description: 'Model identifier (e.g. deepseek/deepseek-v4-pro)')]
        string $model = '',

        #[Option(description: 'Reasoning/thinking level: off, minimal, low, medium, high, xhigh, max')]
        string $reasoning = '',

        #[Option(description: 'Serve temporary sessions: deleted when the client disconnects, never listed or resumable. session/load is refused')]
        bool $temporary = false,
    ): int {
        try {
            // Every session runs on the direct surface, whatever tools.surface says: the client sees and approves
            // each tool call, and bash gets no hatfield CLI. The surface reaches the controller, its consumers and
            // every child run through the environment.
            $this->toolFilters->surface = ToolSurfaceModeEnum::Direct;

            ($this->agentStartup)($cwd, false, [], [], false, [], $tools, $toolsExcluded);

            // Run pending database migrations before any session client accesses the DB.
            ($this->startupDatabaseMigrator)();

            // Checked before the agent speaks the protocol, as `hatfield` checks them before it starts: an invalid
            // value fails the command on its error output.
            $options = new AcpProcessOptions(
                temporary: $temporary,
                model: $this->modelSelectionService->validateExplicitSelection(
                    '' !== $model ? $model : null,
                    '' !== $reasoning ? $reasoning : null,
                ),
                reasoning: '' !== $reasoning ? $reasoning : null,
                // The allowlist the startup applied, where `none` must stand alone.
                isolation: $temporary && ['none'] === ToolFilterRuntimeConfig::parseToolNameList($this->toolFilters->tools),
            );

            $this->agentProcess->run($application->getVersion(), StreamTransport::stdio(), $options);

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
