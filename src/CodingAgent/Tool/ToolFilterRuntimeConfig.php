<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tool;

use Ineersa\CodingAgent\Config\CodeModeConfig;
use Ineersa\CodingAgent\Utility\CommaSeparatedListParser;
use Ineersa\CodingAgent\Utility\EnvironmentVariableReader;

/**
 * Mutable per-invocation tool allowlist/denylist for process-transport propagation.
 *
 * Populated by AgentCommand from CLI options, forwarded to controller argv + env,
 * and reapplied after extension loading in messenger worker processes, which
 * receive them only through the environment.
 *
 * Settings-disabled tools join the effective denylist even if explicitly allowlisted.
 *
 * @internal
 */
final class ToolFilterRuntimeConfig
{
    /**
     * Canonical comma-separated allowlist. Empty means the allowlist option was omitted
     * (all tools visible, subject to exclusions).
     */
    public string $tools = '';

    /**
     * Canonical comma-separated denylist. Empty means the denylist option was omitted.
     */
    public string $toolsExcluded = '';

    /**
     * The launch's tool surface. Workers receive it only through the environment,
     * the controller through the code_mode exclusion it implies.
     */
    public ToolSurfaceModeEnum $surface = ToolSurfaceModeEnum::Cli;

    public function __construct(
        private readonly CodeModeConfig $codeModeConfig = new CodeModeConfig(),
    ) {
    }

    /**
     * Store CLI filter strings and apply them to the local registry.
     *
     * Unknown names throw via {@see ToolRegistryInterface::setAllowedToolNames()} /
     * {@see ToolRegistryInterface::setExcludedToolNames()}.
     */
    public function applyFromCli(string $tools, string $toolsExcluded, ToolRegistryInterface $toolRegistry): void
    {
        $this->tools = $tools;
        $this->toolsExcluded = $toolsExcluded;
        $this->applyToRegistry($toolRegistry);
    }

    /**
     * When running outside AgentCommand (messenger:consume workers), hydrate from
     * dedicated internal env vars set by the process-transport spawn path.
     *
     * Does not overwrite non-empty state already set from CLI in this process.
     */
    public function hydrateFromEnvironment(): void
    {
        if ('' === $this->tools) {
            $fromEnv = EnvironmentVariableReader::read('HATFIELD_TOOLS');
            if (null !== $fromEnv && '' !== $fromEnv) {
                $this->tools = $fromEnv;
            }
        }

        if ('' === $this->toolsExcluded) {
            $fromEnv = EnvironmentVariableReader::read('HATFIELD_TOOLS_EXCLUDED');
            if (null !== $fromEnv && '' !== $fromEnv) {
                $this->toolsExcluded = $fromEnv;
            }
        }

        $surface = ToolSurfaceModeEnum::tryFrom(EnvironmentVariableReader::read('HATFIELD_TOOL_SURFACE') ?? '');
        if (null !== $surface) {
            $this->surface = $surface;
        }
    }

    public function applyToRegistry(ToolRegistryInterface $toolRegistry): void
    {
        // Always apply both lists, even when empty: an earlier pass in this
        // process may have restricted or hidden tools that the current filters
        // no longer do. An empty allowlist clears it.
        $toolRegistry->setAllowedToolNames(self::parseToolNameList($this->tools));
        $toolRegistry->setExcludedToolNames($this->effectiveExcludedToolNames());
    }

    /**
     * Dedicated controller argv fragments. Empty filters omit their options.
     *
     * @return list<string>
     */
    public function controllerArgs(): array
    {
        $args = [];
        if ('' !== $this->tools) {
            $args[] = '--tools='.$this->tools;
        }

        $excluded = $this->effectiveExcludedToolNames();
        if ([] !== $excluded) {
            $args[] = '--tools-excluded='.implode(',', $excluded);
        }

        return $args;
    }

    /**
     * Dedicated internal env values for messenger workers (and controller inheritance),
     * the tool surface included, so a replaced consumer and every child run keep it.
     *
     * @return array<string, string>
     */
    public function processEnv(): array
    {
        // Always set both: the controller env starts from getenv(), so an omitted
        // key would inherit an enclosing Hatfield's filters. An empty value
        // replaces the inherited one and proc_open then leaves it unset.
        return [
            'HATFIELD_TOOLS' => $this->tools,
            'HATFIELD_TOOLS_EXCLUDED' => implode(',', $this->effectiveExcludedToolNames()),
            'HATFIELD_TOOL_SURFACE' => $this->surface->value,
        ];
    }

    /**
     * Parse a comma-separated tool name list into a deduplicated array.
     *
     * Trims whitespace around each entry, drops empty tokens, and
     * preserves insertion order. Empty input yields an empty list.
     *
     * @return list<string>
     */
    public static function parseToolNameList(string $raw): array
    {
        return array_values(array_unique(CommaSeparatedListParser::parse($raw)));
    }

    /**
     * @return list<string>
     */
    private function effectiveExcludedToolNames(): array
    {
        $excluded = self::parseToolNameList($this->toolsExcluded);
        // The direct surface keeps code mode out whatever the settings say; an
        // exclusion wins over the allowlist, so --tools cannot bring it back.
        if (!$this->codeModeConfig->enabled || ToolSurfaceModeEnum::Direct === $this->surface) {
            $excluded[] = CodeModeTool::NAME;
        }

        return array_values(array_unique($excluded));
    }
}
