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
use Ineersa\CodingAgent\Tool\BashTool;
use Ineersa\CodingAgent\Tool\BgStatusTool;
use Ineersa\CodingAgent\Tool\CodeModeTool;
use Ineersa\CodingAgent\Tool\ViewImageTool;

/**
 * Which tools stay outside code mode scripts.
 *
 * DIRECT lists the tools the model calls directly when code mode is on; scripts
 * refuse them by name before invocation so side effects never start.
 * DIRECT_AND_SCRIPT lists tools offered directly that scripts also call as
 * functions. providerSurface() narrows a tool set to both lists. contains() lists the tools that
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

    /** Tools the model sees directly when code mode is on that also stay script functions. */
    public const array DIRECT_AND_SCRIPT = [
        BashTool::NAME,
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

    /**
     * The tool names the model sees for a tool set: only the direct ones and
     * those also shown directly when code_mode is among them, otherwise all of them.
     *
     * @param list<string> $names
     *
     * @return list<string>
     */
    public static function providerSurface(array $names): array
    {
        if (!\in_array(CodeModeTool::NAME, $names, true)) {
            return $names;
        }

        return array_values(array_filter($names, static fn (string $name): bool => self::isDirect($name) || \in_array($name, self::DIRECT_AND_SCRIPT, true)));
    }

    public static function rejectionMessage(string $name): string
    {
        return \sprintf(
            'Tool "%s" is not supported inside code_mode. Call it directly, outside the script.',
            $name,
        );
    }
}
