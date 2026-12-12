<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\CLI;

use Ineersa\CodingAgent\Config\ModelSelectionService;
use Ineersa\CodingAgent\Extension\Session\ExtensionSessionEventPublisher;
use Ineersa\CodingAgent\Migrations\StartupDatabaseMigrator;
use Ineersa\CodingAgent\Runtime\Contract\AgentSessionClient;
use Ineersa\CodingAgent\Runtime\Contract\StartRunRequest;
use Ineersa\CodingAgent\Runtime\Controller\HeadlessController;
use Ineersa\CodingAgent\Runtime\InProcess\InProcessAgentSessionClient;
use Ineersa\CodingAgent\Runtime\Process\JsonlProcessAgentSessionClient;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\Tui\Application\InteractiveMode;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;

/**
 * Unified agent command — interactive TUI by default, plus a controller mode.
 *
 * Public installs expose this as the default `hatfield` entrypoint. Session data
 * lives under .hatfield/sessions/<session-id>/events.jsonl.
 */
#[AsCommand(
    name: 'agent',
    description: 'Launch an interactive Hatfield coding-agent session',
    help: <<<'HELP'
Starts the Hatfield coding-agent TUI in the current directory (or --cwd).
The --controller option is for automation and internal process topology.

  hatfield
  hatfield --cwd=/path/to/project
  hatfield --resume=<session-id>

  hatfield list              List available commands
  hatfield help <command>    Show help for a specific command
HELP
)]
final class AgentCommand
{
    public function __construct(
        private InProcessAgentSessionClient $inProcessClient,
        private JsonlProcessAgentSessionClient $processClient,
        private InteractiveMode $interactiveMode,
        private ExtensionSessionEventPublisher $extensionEvents,
        private HatfieldSessionStore $sessionStore,
        private ModelSelectionService $modelSelectionService,
        private LoggerInterface $logger,
        private readonly AgentStartup $agentStartup,
        private readonly StartupDatabaseMigrator $startupDatabaseMigrator,
        private HeadlessController $controller,
    ) {
    }

    /**
     * @param list<string> $skillsPath
     * @param list<string> $skills
     * @param list<string> $promptTemplate
     */
    public function __invoke(
        #[Option(description: 'Run in controller event-loop mode (stdin/stdout, non-blocking)')]
        bool $controller = false,

        #[Option(description: 'Transport type: "process" (default, spawns --controller) or "in-process" (sync, broken after ASYNC-05)')]
        string $transport = 'process',

        #[Option(description: 'Initial prompt for a new run')]
        string $prompt = '',

        #[Option(description: 'Resume an existing session by ID')]
        string $resume = '',

        #[Option(description: 'Start a temporary session: deleted when it ends, never listed or resumable. Cannot be combined with --resume')]
        bool $temporary = false,

        #[Option(description: 'Model identifier (e.g. deepseek/deepseek-v4-pro)')]
        string $model = '',

        #[Option(description: 'Reasoning/thinking level: off, minimal, low, medium, high, xhigh, max')]
        string $reasoning = '',

        #[Option(description: 'Working directory for session/storage resolution (defaults to current CWD)')]
        string $cwd = '',

        #[Option(description: 'Disable auto-discovery of skills (only --skills-path entries are used)')]
        bool $noSkills = false,

        #[Option(description: 'Additional skill search path')]
        array $skillsPath = [],

        #[Option(description: 'Preload a skill by name (repeatable)')]
        array $skills = [],

        #[Option(description: 'Comma-separated allowlist of model-visible tool names, or `none` for no tool at all (all tools visible when omitted)')]
        string $tools = '',

        #[Option(description: 'Comma-separated denylist of tool names to hide from the model')]
        string $toolsExcluded = '',

        #[Option(description: 'Load a prompt template file or directory (repeatable)')]
        array $promptTemplate = [],

        #[Option(description: 'Disable prompt template auto-discovery and settings-loaded templates; --prompt-template paths still load')]
        bool $noPromptTemplates = false,
    ): int {
        try {
            ($this->agentStartup)(
                $cwd,
                $noSkills,
                $skillsPath,
                $skills,
                $noPromptTemplates,
                $promptTemplate,
                $tools,
                $toolsExcluded,
                $controller,
            );

            // Run pending database migrations once on agent startup.
            // StartupDatabaseMigrator is idempotent per process lifetime. The
            // controller runs it before launching consumers; it takes no
            // cross-process lock (see StartupDatabaseMigrator).
            // Applies explicit generated application then transport migration lists.
            // Running here ensures migrations complete before any
            // controller/TUI path accesses the DB.
            ($this->startupDatabaseMigrator)();

            // Extension loading is handled by ExtensionLoaderSubscriber
            // (fires on ConsoleEvents::COMMAND) which loads extensions in
            // every process including messenger:consume workers.

            if ($controller) {
                return $this->runController();
            }

            return $this->runTui($transport, $prompt, $resume, $model, $reasoning, $temporary);
        } catch (\Throwable $e) {
            $this->logger->error('Unhandled exception in agent command', [
                'exception' => $e,
            ]);
            throw $e;
        }
    }

    private function runTui(string $transport, string $prompt, string $resume, string $model = '', string $reasoning = '', bool $temporary = false): int
    {
        if ($temporary && '' !== $resume) {
            throw new \RuntimeException('--temporary cannot be combined with --resume: a temporary session is deleted when it ends and cannot be resumed.');
        }

        $client = $this->resolveClient($transport);

        $sessionId = '';
        if ('' !== $resume) {
            $sessionId = $resume;
            if (!$this->sessionStore->isResumable($sessionId)) {
                throw new \RuntimeException(\sprintf('Session not found: "%s". Use --prompt to start a new session.', $sessionId));
            }

            // Explicit resume overrides update the session selection before any
            // request is built or InteractiveMode starts. Omitted options keep
            // the existing session values.
            $this->applyResumeSelectionOverrides($sessionId, $model, $reasoning);
        }

        try {
            $result = $this->interactiveMode->run(
                client: $client,
                request: '' === $sessionId && '' === $prompt && ('' !== $model || '' !== $reasoning)
                    ? new StartRunRequest(prompt: '', model: '' !== $model ? $model : null, reasoning: '' !== $reasoning ? $reasoning : null)
                    : self::buildInitialRequest($prompt, $model, $reasoning),
                sessionId: $sessionId,
                temporary: $temporary,
            );
        } catch (\Throwable $exception) {
            $this->extensionEvents->close('failure', $exception->getMessage());

            throw $exception;
        }
        // Reload and session switches shut the client down, which clears the
        // selection, so only a final quit of a selected session closes it.
        $this->extensionEvents->close();
        // Published SessionClosing first: deletion is the step that ends a temporary session.
        $this->deleteEndedTemporarySession($client, $result->endedTemporarySessionId);

        return $result->exitCode;
    }

    /**
     * Delete the temporary session the TUI ended with, once SessionClosing has been
     * published. The controller wrote into the session directory, so it is stopped
     * before the deletion; a normal session is left to process exit as before.
     */
    private function deleteEndedTemporarySession(AgentSessionClient $client, ?string $sessionId): void
    {
        // InteractiveMode already deleted a temporary session the user switched away from.
        if (null === $sessionId) {
            return;
        }

        $client->shutdown();
        // Retention may already have removed a session left idle for a day.
        $this->sessionStore->deleteSession($sessionId, allowMissing: true);
    }

    /**
     * Build the prompt-backed initial request; draft initialization is handled by runTui().
     *
     * Model/reasoning ride the initial request, so a request exists only
     * when --prompt starts a session eagerly.
     */
    private static function buildInitialRequest(string $prompt, string $model, string $reasoning): ?StartRunRequest
    {
        if ('' === $prompt) {
            return null;
        }

        return new StartRunRequest(
            prompt: $prompt,
            model: '' !== $model ? $model : null,
            reasoning: '' !== $reasoning ? $reasoning : null,
            localPromptText: $prompt,
        );
    }

    /**
     * Persist explicit --model/--reasoning onto a resumed session before boot.
     *
     * Prompt-less resume has no StartRunRequest carrier. The session row is the
     * selection owner, so overrides must write through ModelSelectionService
     * before InteractiveMode / footer resolution run.
     */
    private function applyResumeSelectionOverrides(string $sessionId, string $model, string $reasoning): void
    {
        // Validate explicit reasoning before any write so a later reasoning
        // failure cannot leave a partially applied model override.
        $ref = $this->modelSelectionService->validateExplicitSelection('' !== $model ? $model : null, '' !== $reasoning ? $reasoning : null);
        if (null !== $ref) {
            $this->modelSelectionService->changeModel($ref, $sessionId);
        }

        if ('' !== $reasoning) {
            $this->modelSelectionService->changeReasoning($reasoning, $sessionId);
        }
    }

    private function runController(): int
    {
        return $this->controller->run();
    }

    private function resolveClient(string $transport): AgentSessionClient
    {
        return match ($transport) {
            'process' => $this->processClient,
            default => $this->inProcessClient,
        };
    }
}
