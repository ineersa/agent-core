<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tool;

/**
 * The tool surface a launch chooses for every process and child run of its session.
 *
 * `cli` (TUI, headless): a bash call can run the `hatfield` CLI, which reaches
 * the MCP and the other non-direct tools of its run. `direct` (ACP): every tool
 * is a provider tool the client sees and approves, bash gets no CLI, and code
 * mode stays off.
 */
enum ToolSurfaceModeEnum: string
{
    case Cli = 'cli';
    case Direct = 'direct';
}
