<?php

declare(strict_types=1);

namespace Ineersa\Hatfield\ExtensionApi;

use Ineersa\Hatfield\ExtensionApi\Agent\AgentRunnerInterface;
use Ineersa\Hatfield\ExtensionApi\Agent\ExtensionAgentJobHandlerInterface;
use Ineersa\Hatfield\ExtensionApi\Agent\ExtensionAgentJobRequestDTO;
use Ineersa\Hatfield\ExtensionApi\Command\CommandDefinitionDTO;
use Ineersa\Hatfield\ExtensionApi\Command\ExtensionCommandHandlerInterface;
use Ineersa\Hatfield\ExtensionApi\Compaction\BeforeCompactionHookInterface;
use Ineersa\Hatfield\ExtensionApi\Exec\ExecInterface;
use Ineersa\Hatfield\ExtensionApi\Lifecycle\AfterSessionDeletedHookInterface;
use Ineersa\Hatfield\ExtensionApi\Lifecycle\AfterSessionStartHookInterface;
use Ineersa\Hatfield\ExtensionApi\Lifecycle\AfterTurnCommitHookInterface;
use Ineersa\Hatfield\ExtensionApi\Prompt\PromptContributorInterface;
use Ineersa\Hatfield\ExtensionApi\Scheduler\RecurringJobSourceInterface;
use Ineersa\Hatfield\ExtensionApi\Session\OwnerNotificationDTO;
use Ineersa\Hatfield\ExtensionApi\Session\SessionContextInterface;
use Ineersa\Hatfield\ExtensionApi\Session\SessionEventReaderInterface;
use Ineersa\Hatfield\ExtensionApi\Tool\RegisteredToolInvokerInterface;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolCallHookInterface;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolCallRewriteHookInterface;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolRegistrationDTO;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolResultHookInterface;

/**
 * Public API surface that Hatfield exposes to enabled extensions.
 *
 * Extensions receive this interface via HatfieldExtensionInterface::register()
 * and may call registerTool() to contribute permanent tools, and
 * registerToolCallHook() / registerToolResultHook() to intercept tool
 * execution lifecycle.
 *
 * This is the stable public contract for extension authors. All methods are
 * optional for v1; additional hooks may be added later without breaking
 * existing extensions.
 */
interface ExtensionApiInterface
{
    /** Noninteractive standalone invocation through native tool policy and processors. */
    public function tools(): RegisteredToolInvokerInterface;

    /** Submit an attributed notification through the canonical owner mailbox. */
    public function notifyOwner(OwnerNotificationDTO $notification): void;

    public function registerRecurringJobSource(string $sourceId, RecurringJobSourceInterface $source): void;

    /**
     * Register a permanent tool with the Hatfield tool registry.
     *
     * Registered tools become part of the provider schema, execution allowlist,
     * and system prompt tool listing according to host tool policy.
     *
     * @param ToolRegistrationDTO $tool the tool definition to register
     */
    public function registerTool(ToolRegistrationDTO $tool): void;

    /**
     * Register a hook that is invoked before each tool call.
     *
     * Hooks run in registration order. The first non-Allow decision wins.
     *
     * @param ToolCallHookInterface $hook the hook implementation
     */
    public function registerToolCallHook(ToolCallHookInterface $hook): void;

    /**
     * Register a hook that is invoked after each tool call completes.
     *
     * Hooks run in registration order. Each hook sees the latest result state.
     *
     * @param ToolResultHookInterface $hook the hook implementation
     */
    public function registerToolResultHook(ToolResultHookInterface $hook): void;

    /**
     * Get extension settings by key.
     *
     * Returns the settings array for the given key from the extensions.settings
     * section of Hatfield configuration. Returns empty array if key not found.
     *
     * @return array<string, mixed>
     */
    public function getSettings(string $key): array;

    /**
     * Get the current working directory for the Hatfield session.
     *
     * Returns the resolved CWD path that extensions should use for
     * path resolution and policy evaluation.
     */
    public function getCwd(): string;

    /**
     * Get the exec capability object.
     *
     * Returns an ExecInterface that extensions can use to run shell
     * commands with argument arrays, configurable working directory,
     * timeout, and environment variables. Never shell-interpolates.
     *
     * @see ExecInterface
     */
    public function exec(): ExecInterface;

    /**
     * Register a prompt contributor that injects markdown into the system prompt.
     *
     * The contributor's output is appended after static APPEND_SYSTEM.md content
     * and before the final prompt is sent to the LLM.
     *
     * @see PromptContributorInterface
     */
    public function registerPromptContributor(PromptContributorInterface $contributor): void;

    /**
     * Register one package-local skill directory for discovery.
     *
     * $skillDirectory must be an absolute path to a directory that contains
     * SKILL.md. Relative paths are intentionally unsupported — extensions should
     * pass package-relative paths via __DIR__/dirname(__DIR__). Registered skills
     * have lowest precedence after CLI and project/user auto-discovery paths and
     * are suppressed when skill auto-discovery is disabled (--no-skills).
     */
    public function registerSkill(string $skillDirectory): void;

    /**
     * Register a slash command with the TUI command registry.
     *
     * The command definition (name, aliases, description, usage) and handler
     * are forwarded to the host slash-command registry through the TUI adapter.
     *
     * @see CommandDefinitionDTO
     * @see ExtensionCommandHandlerInterface
     */
    public function registerCommand(CommandDefinitionDTO $definition, ExtensionCommandHandlerInterface $handler): void;

    /**
     * Register a tool-call argument rewrite hook.
     *
     * Rewrite hooks run BEFORE SafeGuard/policy hooks and transform tool
     * arguments. The rewritten arguments are visible to subsequent hooks
     * and to the tool handler.
     *
     * @param string                       $toolName Tool name or '*' for wildcard (all tools)
     * @param ToolCallRewriteHookInterface $hook     The rewrite hook
     *
     * @see ToolCallRewriteHookInterface
     */
    public function registerToolCallRewriteHook(string $toolName, ToolCallRewriteHookInterface $hook): void;

    /**
     * Register a hook invoked after AgentCore commits a turn.
     *
     * The context includes the already-committed hot event batch (seq, type,
     * payload, turnNo when available). This is the best-effort acceleration
     * path for post-commit observers such as observational memory. Permanent
     * worker-failure/crash gaps are repaired by recovery/compaction reads.
     */
    public function registerAfterTurnCommitHook(AfterTurnCommitHookInterface $hook): void;

    /**
     * Register a hook invoked once when an interactive controller session starts.
     *
     * Runs in the controller process before the event loop and before any turn.
     * Prefer this for startup background work that must use
     * {@see self::dispatchExtensionAgentJob()} on the async extension_agent transport.
     */
    public function registerSessionStartHook(AfterSessionStartHookInterface $hook): void;

    /** Notify after successful permanent deletion; callback failures are isolated and logged. */
    public function registerSessionDeletedHook(AfterSessionDeletedHookInterface $hook): void;

    /**
     * Register a public before-compaction hook.
     *
     * Invoked synchronously after safe partition preparation for both run
     * compaction (paired coverage watermark 1..last committed seq) and
     * snapshot/fork compaction (watermark null/null). Hooks may cancel,
     * replace the summary, append instructions, or attach JSON-safe metadata.
     * Empty/continue leaves the ordinary model compaction path intact.
     */
    public function registerBeforeCompactionHook(BeforeCompactionHookInterface $hook): void;

    /**
     * Hatfield-owned background agent runner.
     *
     * Runs one isolated model invocation with only the tools supplied on the
     * request. Publicly blocking; may stream internally for provider transports.
     */
    public function agent(): AgentRunnerInterface;

    /**
     * Whether a known run is a child (named subagent or fork).
     *
     * Uses persisted session identity or native-child operational identity,
     * without reading session transcripts. Persisted sessions remain identifiable
     * during controller startup before disposable projections are rebuilt.
     * Safe on hot hooks. Unknown identity or unavailable storage throws; never
     * interpret a failed lookup as a top-level run.
     *
     * @throws \RuntimeException when run identity cannot be established
     */
    public function isChildRun(string $runId): bool;

    /**
     * Whether the session a run belongs to is temporary: deleted when it ends and
     * never listed or resumable. Nothing should be persisted for such a session.
     *
     * A run answers with its ROOT session's flag, through persisted or native-child
     * operational parent links, without reading session transcripts. Usable in any
     * process, including worker processes where no session is selected. Like
     * {@see isChildRun()}, unknown identity or unavailable storage throws; never
     * interpret a failed lookup as a kept session.
     *
     * @throws \RuntimeException when the root session cannot be established
     */
    public function isTemporarySession(string $runId): bool;

    /**
     * Canonical session event reader for recovery/compaction catch-up only.
     *
     * Do not call this on every turn or boundary. Hot paths must use the
     * AfterTurnCommit committed batch instead.
     */
    public function sessionEvents(): SessionEventReaderInterface;

    /**
     * Session selected in the interactive process, for listeners of the
     * `Session\Event` events and for commands.
     */
    public function session(): SessionContextInterface;

    /**
     * Register a process-local asynchronous extension-agent job handler.
     *
     * Handlers are never serialized. They are resolved by stable ID inside the
     * dedicated extension_agent Messenger worker after extensions load.
     *
     * @param string                            $handlerId stable extension-owned id
     * @param ExtensionAgentJobHandlerInterface $handler   process-local invokable handler
     */
    public function registerExtensionAgentJobHandler(string $handlerId, ExtensionAgentJobHandlerInterface $handler): void;

    /**
     * Dispatch one JSON-safe asynchronous extension-agent job.
     *
     * The job is routed to the dedicated extension_agent transport. Callers must
     * not embed live tool handlers or other non-serializable objects.
     */
    public function dispatchExtensionAgentJob(ExtensionAgentJobRequestDTO $request): void;
}
