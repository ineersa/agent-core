<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tool;

use Ineersa\AgentCore\Domain\Tool\DeferredToolCompletionOutcome;
use Ineersa\AgentCore\Domain\Tool\ToolExecutionMode;
use Ineersa\AgentCore\Domain\Tool\ToolResult;
use Ineersa\CodingAgent\Tool\Arguments\CodeModeArgumentsDTO;
use Ineersa\CodingAgent\Tool\CodeMode\CodeModeHostBridge;
use Symfony\AI\Agent\Toolbox\Attribute\MapToolArguments;

/**
 * Execute a PHP script that calls tools as PHP functions or through tool(name, arguments).
 *
 * Implements HatfieldToolProviderInterface for automatic registration.
 * Nested tool calls are delegated to RegistryBackedToolbox through an owned
 * PHP subprocess using the session broker.
 *
 * Disabled by default via tools.code_mode.enabled. Direct PHP filesystem and
 * process calls are available inside the script and bypass toolbox hooks.
 */
final class CodeModeTool implements HatfieldToolProviderInterface
{
    public const string NAME = 'code_mode';

    public const string DESCRIPTION = 'Execute PHP to batch tool calls, compare results, filter data, or choose the next call programmatically. Call tools as PHP functions or through tool(name, arguments) and return the relevant evidence. Intermediate tool results stay in the script.';

    public function __construct(
        private readonly CodeModeHostBridge $hostBridge,
    ) {
    }

    public function __invoke(#[MapToolArguments] CodeModeArgumentsDTO $arguments): DeferredToolCompletionOutcome|ToolResult
    {
        return $this->hostBridge->execute(
            $arguments->script,
            $arguments->timeout_seconds,
            $arguments->memory_limit_mb,
            $arguments->backgrounded,
        );
    }

    public function definition(): ToolDefinitionDTO
    {
        return new ToolDefinitionDTO(
            name: self::NAME,
            description: self::DESCRIPTION,
            handler: $this,
            executionMode: ToolExecutionMode::Parallel,
            promptLine: 'code_mode script — run PHP that calls tools as functions (see <code_mode_functions>) or through tool(name, arguments)',
            promptGuidelines: [
                'Tools other than the ones declared to you directly are reached only from code_mode scripts. The functions scripts can call are declared in <code_mode_functions>; reach any other tool, including MCP tools, with tool(string $name, array $arguments = []). Use direct tools for images, human input, schedules, background status and child-agent operations.',
                'A script is one PHP source string executed as a function body in a fresh process. Nothing carries over between scripts except files and session_store(). Batch related reads and lookups in one script, filter or compare inside it, and return only the evidence needed for the next decision.',
                'Use return for the result. echo and stderr are diagnostics: they accompany the returned value and follow ordinary output capping with saved-output recovery.',
                'Functions take positional or named arguments as declared; a null argument counts as omitted. A wrong argument name, count or type throws ArgumentCountError or TypeError before the tool runs. A failed tool call throws RuntimeException with the tool\'s error, and can be caught.',
                'Functions and tool() return values as-is; strings stay strings. Use json_decode(), toon_decode(), and toon_encode() for explicit format conversion. MCP tools return their result envelope; a server-reported isError flag is data.',
                'MCP discovery helpers are PHP functions, never tool(\'searchTools\', ...). Example: $matches = searchTools("metrics", "server_alias", 3)["matches"]; return array_map(fn ($m) => [$m["name"], substr($m["description"], 0, 160)], $matches);',
                'Use small discovery limits and return only candidate names and short excerpts, not overlapping full listings. Use describeTool(name) for the exact selected tool and full schema before invoking tool(name, arguments). Use describeServer(server, limit) only when needed.',
                'Raw PHP filesystem and process functions are available. They bypass toolbox hooks and approvals; call the tool functions when you need audited tool behavior.',
                'Use timeout_seconds (default 1800) and memory_limit_mb (default 256, max 1024) to set execution budgets. Every call in the script counts against them. The remaining parent tool budget applies until background acceptance.',
                'Set backgrounded=true when you can continue other work without the script\'s result. The default, false, waits for completion. The entire script continues in the background, including its nested tool calls, and you will be notified when it finishes. Do not poll for completion or launch another copy while it is running.',
                'For a bounded watch that needs intermediate updates, use one background script. Call notify_owner(string $message) only on meaningful changes; return the final result instead of notifying twice. Background completion is automatic and only an explicit timeout applies after acceptance, measured from launch.',
                'notify_owner accepts nonblank UTF-8 text up to 8192 bytes and returns a submitted notice ID or a refusal. Submission does not guarantee delivery to the invocation owner.',
            ],
        );
    }
}
