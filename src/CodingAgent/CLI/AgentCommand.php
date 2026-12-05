<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\CLI;

use Ineersa\CodingAgent\Config\ModelSelectionService;
use Ineersa\CodingAgent\Extension\Session\ExtensionSessionEventPublisher;
use Ineersa\CodingAgent\Migrations\StartupDatabaseMigrator;
use Ineersa\CodingAgent\PromptTemplate\PromptTemplatesRuntimeConfig;
use Ineersa\CodingAgent\Runtime\Contract\AgentSessionClient;
use Ineersa\CodingAgent\Runtime\Contract\StartRunRequest;
use Ineersa\CodingAgent\Runtime\Controller\HeadlessController;
use Ineersa\CodingAgent\Runtime\InProcess\InProcessAgentSessionClient;
use Ineersa\CodingAgent\Runtime\Process\JsonlProcessAgentSessionClient;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Skills\SkillsConfig;
use Ineersa\CodingAgent\Tool\ToolFilterRuntimeConfig;
use Ineersa\CodingAgent\Tool\ToolRegistryInterface;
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
        private SkillsConfig $skillsConfig,
        private PromptTemplatesRuntimeConfig $promptTemplatesConfig,
        private ToolFilterRuntimeConfig $toolFilterConfig,
        private LoggerInterface $logger,
        private readonly ProjectGitignoreInitializer $projectGitignoreInitializer,
        private readonly StartupDatabaseMigrator $startupDatabaseMigrator,
        private HeadlessController $controller,
        private readonly ToolRegistryInterface $toolRegistry,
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

        #[Option(description: 'Comma-separated allowlist of model-visible tool names (all tools visible when omitted)')]
        string $tools = '',

        #[Option(description: 'Comma-separated denylist of tool names to hide from the model')]
        string $toolsExcluded = '',

        #[Option(description: 'Load a prompt template file or directory (repeatable)')]
        array $promptTemplate = [],

        #[Option(description: 'Disable prompt template auto-discovery and settings-loaded templates; --prompt-template paths still load')]
        bool $noPromptTemplates = false,
    ): int {
        try {
            // Override CWD before any service access when --cwd is provided.
            // This ensures app.cwd reflects the requested directory, not the
            // directory where the cached container was compiled.
            if ('' !== $cwd) {
                if (!is_dir($cwd)) {
                    throw new \RuntimeException(\sprintf('Working directory does not exist: %s', $cwd));
                }
                chdir($cwd);

                // Keep HATFIELD_CWD env var in sync with the resolved CWD so
                // any service that reads it lazily (e.g. via %%env(HATFIELD_CWD)%%)
                // gets the correct value even though Kernel::boot() already ran with
                // the original CWD.
                $_ENV['HATFIELD_CWD'] = $cwd;
                putenv('HATFIELD_CWD='.$cwd);
            }

            $projectCwd = getcwd();
            if (false === $projectCwd) {
                throw new \RuntimeException('Unable to determine project working directory.');
            }
            ($this->projectGitignoreInitializer)($projectCwd);

            // Populate skills config from CLI options before any session starts.
            // SkillDiscovery reads this config lazily on first discover() call.
            $this->skillsConfig->noSkills = $noSkills;
            $this->skillsConfig->skillsPaths = $skillsPath;
            $this->skillsConfig->preloadSkills = $skills;

            // Populate prompt-template runtime config from CLI options.
            // This is read by PromptTemplateLoader when the service first
            // loads templates, and by JsonlProcessAgentSessionClient when
            // spawning a controller child process.
            $this->promptTemplatesConfig->promptTemplatePaths = $promptTemplate;
            $this->promptTemplatesConfig->noPromptTemplates = $noPromptTemplates;

            // Apply tool filtering before any session/client starts so the
            // system prompt and toolbox reflect CLI-specified allowlist/denylist.
            // Canonical state is also stored for process-transport controller/worker
            // propagation (argv + dedicated internal env).
            $this->toolFilterConfig->applyFromCli($tools, $toolsExcluded, $this->toolRegistry);

            // Run pending database migrations once on agent startup.
            // StartupDatabaseMigrator is idempotent per process lifetime and
            // safe for concurrent controller+consumer processes.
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
            $exitCode = $this->interactiveMode->run(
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
        $endedTemporarySessionId = $this->endedTemporarySessionId();
        $this->extensionEvents->close();
        $this->deleteEndedTemporarySession($client, $endedTemporarySessionId);

        return $exitCode;
    }

    /**
     * The temporary session a final quit ends with, read before the close clears
     * the selection. Only a started session is selected; a temporary draft that
     * was never submitted is discarded by InteractiveMode itself.
     */
    private function endedTemporarySessionId(): ?string
    {
        $sessionId = $this->extensionEvents->sessionId();

        return '' !== $sessionId && true === $this->sessionStore->findSession($sessionId)?->temporary ? $sessionId : null;
    }

    /**
     * Delete a temporary session after its final quit, once SessionClosing has been
     * published. The controller wrote into the session directory, so it is stopped
     * before the deletion; a normal session is left to process exit as before.
     */
    private function deleteEndedTemporarySession(AgentSessionClient $client, ?string $sessionId): void
    {
        // InteractiveMode already deleted a temporary session the user switched away from.
        if (null === $sessionId || !$this->sessionStore->exists($sessionId)) {
            return;
        }

        $client->shutdown();
        $this->sessionStore->deleteSession($sessionId);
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
