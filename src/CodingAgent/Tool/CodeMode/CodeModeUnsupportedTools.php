<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tool\CodeMode;

use Ineersa\CodingAgent\Agent\Tool\AgentCancelTool;
use Ineersa\CodingAgent\Agent\Tool\AgentResumeToolHandler;
use Ineersa\CodingAgent\Agent\Tool\AgentRetrieveTool;
use Ineersa\CodingAgent\Agent\Tool\AgentSteerTool;
use Ineersa\CodingAgent\Agent\Tool\NotifyParentTool;
use Ineersa\CodingAgent\Agent\Tool\SubagentToolHandler;
use Ineersa\CodingAgent\Tool\AskHumanTool;
use Ineersa\CodingAgent\Tool\BgStatusTool;
use Ineersa\CodingAgent\Tool\CodeModeTool;
use Ineersa\CodingAgent\Tool\ViewImageTool;

/**
 * Which tools stay outside code mode scripts.
 *
 * DIRECT lists the tools the model calls directly when code mode is on; scripts
 * refuse them by name before invocation so side effects never start.
 * contains() lists the tools that
 * start deferred child work or return interrupt payloads the outer agent loop
 * must own, which standalone extension invocations also refuse.
 *
 * @internal
 */
final class CodeModeUnsupportedTools
{
    /**
     * Tools that stay direct when code mode is on and are never reachable from a
     * script. The other tools are script functions, or MCP tools reached through mcp_tool().
     */
    public const array DIRECT = [
        CodeModeTool::NAME,
        AskHumanTool::NAME,
        'schedule',
        BgStatusTool::NAME,
        ViewImageTool::NAME,
        SubagentToolHandler::NAME,
        AgentResumeToolHandler::NAME,
        AgentSteerTool::NAME,
        AgentRetrieveTool::NAME,
        AgentCancelTool::NAME,
        NotifyParentTool::NAME,
    ];

    private const array NAMES = [
        SubagentToolHandler::NAME,
        AgentResumeToolHandler::NAME,
        AskHumanTool::NAME,
    ];

    public static function contains(string $name): bool
    {
        return \in_array($name, self::NAMES, true);
    }

    public static function isDirect(string $name): bool
    {
        return \in_array($name, self::DIRECT, true);
    }

    public static function rejectionMessage(string $name): string
    {
        return \sprintf(
            'Tool "%s" is not supported inside code_mode. Call it directly, outside the script.',
            $name,
        );
    }
}
