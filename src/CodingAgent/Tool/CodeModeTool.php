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

    public const string DESCRIPTION = 'Execute PHP to batch tool calls, compare results, filter data, or choose the next call programmatically. Call tools as PHP functions or through tool(name, arguments); the script\'s return value is the result and intermediate results stay in the script.';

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
                'Tools other than the ones declared to you directly are reached only from code_mode scripts. The functions scripts can call are declared in <code_mode_functions>; reach any other tool, including MCP tools, with tool(string $name, array $arguments = []). Images, human input, schedules, background status and child agents are direct tools only.',
                'A script is one PHP source string executed as a function body in a fresh process. Nothing carries over between scripts except files and session_store(). One script can make many calls and process their results; only what it returns or prints reaches you.',
                'The returned value is the result; echo and stderr output accompanies it and is capped like other output, with the full output saved.',
                'Functions take positional or named arguments as declared; a null argument counts as omitted. A wrong argument name, count or type throws ArgumentCountError or TypeError before the tool runs. A failed tool call throws RuntimeException with the tool\'s error, and can be caught.',
                'Functions and tool() return values as-is; strings stay strings. json_decode(), toon_decode() and toon_encode() are available. MCP tools return their result envelope; a server-reported isError flag is data.',
                'The MCP discovery helpers are PHP functions, not tools. Example: $matches = searchTools("metrics", "server_alias", 3)["matches"]; return array_map(fn ($m) => [$m["name"], substr($m["description"], 0, 160)], $matches);',
                'searchTools() returns ranked matches up to $limit; describeTool() returns one tool\'s full schema; describeServer() lists a server\'s tools.',
                'Raw PHP filesystem and process functions bypass toolbox hooks and approvals; the tool functions go through them.',
                'timeout_seconds (default 1800) and memory_limit_mb (default 256, max 1024) bound the script, including its calls. The remaining parent tool budget applies until background acceptance.',
                'With backgrounded=true the call returns at once and the whole script runs in the background, its nested calls included; its completion is reported to you.',
                'notify_owner(string $message) sends you a notice while a background script runs; the final result arrives with completion. After acceptance only an explicit timeout applies, counted from launch.',
                'notify_owner accepts nonblank UTF-8 text up to 8192 bytes and returns a submitted notice ID or a refusal. Submission does not guarantee delivery to the invocation owner.',
            ],
        );
    }
}
