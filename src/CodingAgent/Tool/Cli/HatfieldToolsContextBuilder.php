<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tool\Cli;

use Ineersa\CodingAgent\Tool\BashTool;
use Ineersa\CodingAgent\Tool\ToolFilterRuntimeConfig;
use Ineersa\CodingAgent\Tool\ToolSurfaceModeEnum;

/**
 * The system prompt's CLI section: the `hatfield` instructions, then the tools a run
 * reaches through `hatfield tools`, one line each: the usage line built from the tool's
 * schema and the first sentence of its description, as `hatfield tools` prints them. It
 * follows the run's tool set, so it is rebuilt with the system prompt.
 *
 * The CLI runs from bash on the `cli` surface only: without bash, or in `direct`
 * mode (ACP), there is no section.
 */
final readonly class HatfieldToolsContextBuilder
{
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

        return "<hatfield_cli>\n".implode("\n", HatfieldCliCommand::PROMPT_GUIDELINES)
            .([] === $lines ? '' : "\nTools you run with `hatfield tools`:\n".implode("\n", $lines))
            ."\n</hatfield_cli>";
    }
}
