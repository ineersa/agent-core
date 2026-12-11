<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tool\Cli;

use Ineersa\CodingAgent\Tool\BashTool;
use Ineersa\CodingAgent\Tool\ToolFilterRuntimeConfig;
use Ineersa\CodingAgent\Tool\ToolSurfaceModeEnum;

/**
 * Generated context listing the tools a run reaches through `hatfield tools`, one
 * line each: the usage line built from the tool's schema and the first sentence of
 * its description, as `hatfield tools` prints them. It follows the run's tool set,
 * so it is rebuilt with the conversation's other context messages.
 *
 * The CLI runs from bash on the `cli` surface only: without bash, or in `direct`
 * mode (ACP), there is nothing to list.
 */
final readonly class HatfieldToolsContextBuilder
{
    public const string SOURCE = 'hatfield_tools';

    public function __construct(
        private CliToolCallHandler $cli,
        private ToolFilterRuntimeConfig $toolFilters,
    ) {
    }

    /** @param list<string> $allowList The run's execution allowlist (ActiveToolSet::allowListNames). */
    public function build(array $allowList): string
    {
        if (ToolSurfaceModeEnum::Cli !== $this->toolFilters->surface || !\in_array(BashTool::NAME, $allowList, true)) {
            return '';
        }
        $lines = array_map(static fn (array $row): string => $row['usage'].('' !== $row['summary'] ? ' — '.$row['summary'] : ''), $this->cli->toolRows('tools', $allowList));

        return [] === $lines ? '' : "<hatfield_tools>\nRun these with `hatfield tools` from bash; `hatfield tools <tool> --help` shows a tool's arguments.\n".implode("\n", $lines)."\n</hatfield_tools>";
    }
}
