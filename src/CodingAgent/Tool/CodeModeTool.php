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
 * Execute a PHP script that calls tools as PHP functions and MCP tools through mcp_tool(name, arguments).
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

    public const string DESCRIPTION = 'Execute PHP with the functions and helpers in <code_mode_functions>; those functions are not direct tools. script must be valid PHP, a function body, not Python or shell. Each script runs in a fresh process; variables do not persist. Return value and captured stdout/stderr reach the model; other values remain local. Output is capped with full output saved. Tool functions accept declared positional or named arguments; null omits an argument. Argument errors precede invocation; a failed call throws ToolError, a RuntimeException with readonly $hint and $retryable, which uncaught renders like a direct call\'s error plus the script line. Tool results retain scalar/array types; structured failures and MCP envelopes, including isError, remain data. Script returns containing stdClass become JSON text; enums become their value/name. Other objects/resources, invalid UTF-8 and nonfinite numbers are rejected. Nested calls run serially with validation, hooks and approvals. Raw PHP filesystem/process calls bypass these checks. Background execution includes nested calls.';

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
            promptLine: 'code_mode script — run PHP that calls tools as functions (see <code_mode_functions>) and MCP tools through mcp_tool(name, arguments)',
        );
    }
}
