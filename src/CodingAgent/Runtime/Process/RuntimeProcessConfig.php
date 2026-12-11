<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Runtime\Process;

/**
 * Centralizes app executable resolution and runtime working directory
 * for spawning controller and messenger consumer subprocesses.
 *
 * Provides the app executable command/path (from AppExecutableLocator)
 * and the canonical runtime CWD (from %app.cwd% / HATFIELD_CWD) so that
 * subprocess-spawning code never needs ambient getcwd() or fallback
 * SourceTreeExecutableLocator construction with dirname(__DIR__, 4).
 *
 * $runtimeCwd must be injected from %app.cwd% in production (via
 * services.yaml); the constructor does not fall back to getcwd().
 *
 * Future PHAR packaging only needs a different AppExecutableLocator
 * implementation; this context class and all callers stay unchanged.
 */
final class RuntimeProcessConfig
{
    /**
     * Variables a session sets for its own controller, broker and workers
     * (JsonlProcessAgentSessionClient, controller boot, ConsumerSupervisor,
     * Symfony Console).
     *
     * Every user-facing launch (bash, code mode, MCP stdio servers, extension
     * exec) removes them, so a command run from the session cannot reach its
     * queues or inherit its filters, stdout event mode or APP_ENV/APP_DEBUG.
     * The user's own APP_ENV/APP_DEBUG are not carried down the process chain:
     * they stay unset in launched commands.
     *
     * HATFIELD_SESSION_ID is deliberately absent: it stays the ownership tag
     * that process cleanup and the "never signal session-tagged processes"
     * rule rely on, and nested Hatfield commands read it.
     */
    public const array SESSION_INTERNAL_ENV = [
        'APP_ENV',
        'APP_DEBUG',
        'HATFIELD_CWD',
        'HATFIELD_APPROVAL_CHANNEL',
        'HATFIELD_CONSUMER_STDOUT_EVENTS',
        'HATFIELD_CODE_MODE_REPLY_SLOT',
        'HATFIELD_TOOLS',
        'HATFIELD_TOOLS_EXCLUDED',
        'HATFIELD_TOOL_SURFACE',
        // The owner of `hatfield` CLI calls: set again by bash for its own call only.
        'HATFIELD_CLI',
        'HATFIELD_CLI_RUN',
        'HATFIELD_CLI_OWNER',
        'HATFIELD_SQLITE_QUEUE_DATABASE',
        'HATFIELD_SQLITE_QUEUE_ENDPOINT',
        'HATFIELD_RUN_CONTROL_TRANSPORT_DSN',
        'HATFIELD_LLM_TRANSPORT_DSN',
        'HATFIELD_CODE_MODE_REQUESTS_TRANSPORT_DSN',
        'HATFIELD_TOOL_TRANSPORT_DSN',
        'HATFIELD_AGENT_TRANSPORT_DSN',
        'HATFIELD_MCP_TRANSPORT_DSN',
        'HATFIELD_EXTENSION_AGENT_TRANSPORT_DSN',
        // Set again by bash and code mode for their own session only, so a value
        // inherited from an outer session never reaches commands of this one.
        'HATFIELD_SCRATCH_DIR',
        // Symfony Console's Application::run() exports these in the TUI,
        // controller and every worker: Hatfield's verbosity and terminal size,
        // not the user's.
        'SHELL_VERBOSITY',
        'LINES',
        'COLUMNS',
    ];

    public function __construct(
        private readonly AppExecutableLocator $executableLocator,
        private readonly string $runtimeCwd = '',
    ) {
        if ('' === $this->runtimeCwd) {
            throw new \InvalidArgumentException('RuntimeProcessConfig requires a non-empty $runtimeCwd. Use %app.cwd% in DI configuration.');
        }
    }

    /**
     * Absolute path to the app executable script, e.g. '/path/to/bin/console'.
     */
    public function executablePath(): string
    {
        return $this->executableLocator->path();
    }

    /**
     * Command array to run the app executable, e.g. [PHP_BINARY, '/path/to/bin/console'].
     *
     * @return list<string>
     */
    public function executableCommand(): array
    {
        return $this->executableLocator->command();
    }

    /**
     * Canonical runtime working directory for the agent session.
     *
     * This is the Hatfield project CWD where settings, sessions, logs,
     * and the runtime DB (state.sqlite) plus session-owned sqlite-queue storage are
     * resolved. It is NOT
     * the app installation directory (kernel.project_dir).
     */
    public function runtimeCwd(): string
    {
        return $this->runtimeCwd;
    }

    /**
     * The current process environment without SESSION_INTERNAL_ENV, for
     * launchers that take a complete replacement environment.
     *
     * @return array<string, string>
     */
    public static function userProcessEnvironment(): array
    {
        return array_diff_key(getenv(), array_flip(self::SESSION_INTERNAL_ENV));
    }
}
