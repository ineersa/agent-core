<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tool;

use Ineersa\AgentCore\Domain\Tool\ToolExecutionMode;

/**
 * CodingAgent-owned ToolRegistry implementation.
 *
 * Manages permanent tools (registered at boot, contribute to system prompt)
 * and dynamic tools (per-request lifecycle, excluded from prompt metadata).
 * All snapshots use deterministic ordering.
 *
 * Internal storage uses ToolDefinitionDTO for permanent tools, providing
 * type-safe handler access and structured definition lookup. Dynamic tools
 * also store a ToolDefinitionDTO (with empty prompt metadata).
 *
 * Built-in providers are injected by Symfony as a tagged iterator and seeded
 * during registry construction so the tool subsystem owns registration instead
 * of Kernel boot hooks.
 *
 * Execution mode is set at registration time and defaults to Sequential.
 * File-mutation tools (write, edit) should set it explicitly to Sequential
 * (the default) in their HatfieldToolProviderInterface::definition().
 */
final class ToolRegistry
{
    /**
     * The reserved allowlist entry of a session whose model sees no tool at all: alone in the
     * allowlist, it lets no tool be visible, whatever gets registered.
     */
    private const string NONE = 'none';
    /**
     * @var array<string, ToolDefinitionDTO>
     */
    private array $permanentTools = [];

    /**
     * @var list<string> Registration-order tracking for permanent tools
     */
    private array $permanentOrder = [];

    /**
     * @var array<string, ToolDefinitionDTO>
     */
    private array $dynamicTools = [];

    /**
     * @var list<string> Registration-order tracking for dynamic tools
     */
    private array $dynamicOrder = [];

    /**
     * @var array<string, true> excluded tool names (denylist)
     */
    private array $excludedNames = [];

    /**
     * @var array<string, true>|null Allowed tool names (allowlist).
     *                               null means no allowlist (all tools visible); an empty array
     *                               is {@see self::NONE}, an allowlist no tool is in.
     */
    private ?array $allowedNames = null;

    /**
     * @param iterable<HatfieldToolProviderInterface> $providers Tagged built-in tool providers
     */
    public function __construct(
        iterable $providers = [],
    ) {
        foreach ($providers as $provider) {
            $definition = $provider->definition();

            $this->registerTool(
                name: $definition->name,
                description: $definition->description,
                parametersJsonSchema: $definition->parametersJsonSchema,
                handler: $definition->handler,
                promptLine: $definition->promptLine,
                promptGuidelines: $definition->promptGuidelines,
                executionMode: $definition->executionMode,
                timeoutSeconds: $definition->timeoutSeconds,
                mainOnly: $definition->mainOnly,
                outputJsonSchema: $definition->outputJsonSchema,
            );
        }
    }

    /**
     * Register a permanent tool.
     *
     * Permanent tools are active by default, included in provider-schema
     * snapshots, and contribute prompt description lines and guideline
     * strings to the stable system prompt.
     *
     * Identical re-registration (same name, same description, same
     * handler) is idempotent. Re-registration with different metadata
     * for an existing name is a no-op (first wins).
     *
     * @param string                    $name                 Model-visible tool name
     * @param string                    $description          Provider-schema description
     * @param array<string, mixed>|null $outputJsonSchema     JSON Schema for structured output, when declared
     * @param array<string, mixed>|null $parametersJsonSchema JSON Schema for raw-array handlers; null to let Symfony AI describe the handler
     * @param object                    $handler              Invokable execution handler
     * @param string                    $promptLine           Single-line description for <available_tools>
     * @param list<string>              $promptGuidelines     Zero or more guideline strings for <guidelines>
     * @param ToolExecutionMode         $executionMode        Execution mode (default: Sequential)
     * @param int|null                  $timeoutSeconds       Optional cooperative timeout budget for this tool; null means no ambient deadline
     * @param string|null               $extensionOwnerClass  Owning extension FQCN when registered by an extension; null for built-ins
     *
     * @throws \InvalidArgumentException on empty name or description
     */
    public function registerTool(
        string $name,
        string $description,
        object $handler,
        string $promptLine,
        ?array $parametersJsonSchema = null,
        array $promptGuidelines = [],
        ToolExecutionMode $executionMode = ToolExecutionMode::Sequential,
        ?int $timeoutSeconds = null,
        ?string $extensionOwnerClass = null,
        bool $mainOnly = false,
        ?array $outputJsonSchema = null,
    ): void {
        if ('' === $name || '' === $description) {
            throw new \InvalidArgumentException(\sprintf('Tool name and description must be non-empty strings, got name="%s" description="%s".', $name, $description));
        }

        // Idempotent: identical re-registration is a no-op
        if (isset($this->permanentTools[$name])) {
            return;
        }

        $this->permanentTools[$name] = new ToolDefinitionDTO(
            name: $name,
            description: $description,
            handler: $handler,
            parametersJsonSchema: $parametersJsonSchema,
            outputJsonSchema: $outputJsonSchema,
            promptLine: $promptLine,
            promptGuidelines: $promptGuidelines,
            executionMode: $executionMode,
            timeoutSeconds: $timeoutSeconds,
            extensionOwnerClass: $extensionOwnerClass,
            mainOnly: $mainOnly,
        );
        $this->permanentOrder[] = $name;
    }

    /**
     * Add a dynamic tool for the current request/turn.
     *
     * Dynamic tools are never included in system prompt snapshots but
     * are included in active provider-schema and execution-allowlist
     * snapshots.
     *
     * @param string                    $name                 Model-visible tool name (must not
     *                                                        conflict with a permanent tool name)
     * @param string                    $description          Provider-schema description
     * @param array<string, mixed>|null $outputJsonSchema     JSON Schema for structured output, when declared
     * @param array<string, mixed>      $parametersJsonSchema JSON Schema for tool parameters
     * @param object                    $handler              Invokable execution handler
     * @param ToolExecutionMode         $executionMode        Execution mode (default: Sequential)
     *
     * @throws \InvalidArgumentException on name conflict with permanent tool
     */
    public function addDynamicTool(
        string $name,
        string $description,
        object $handler,
        array $parametersJsonSchema,
        ToolExecutionMode $executionMode = ToolExecutionMode::Sequential,
        ?array $outputJsonSchema = null,
    ): void {
        if ('' === $name || '' === $description) {
            throw new \InvalidArgumentException(\sprintf('Dynamic tool name and description must be non-empty strings, got name="%s" description="%s".', $name, $description));
        }

        if (isset($this->permanentTools[$name])) {
            throw new \InvalidArgumentException(\sprintf('Cannot register dynamic tool "%s": a permanent tool with the same name already exists.', $name));
        }

        // Idempotent: replacing a dynamic tool with an identical definition
        // keeps the canonical definition object (and therefore any caches
        // keyed on its identity) hot.
        $existing = $this->dynamicTools[$name] ?? null;
        if (null !== $existing
            && $existing->handler === $handler
            && $existing->description === $description
            && $existing->parametersJsonSchema === $parametersJsonSchema
            // Compare schema data, not the identity of nested SDK schema objects.
            && json_encode($existing->outputJsonSchema, \JSON_THROW_ON_ERROR) === json_encode($outputJsonSchema, \JSON_THROW_ON_ERROR)
            && $existing->executionMode === $executionMode
        ) {
            return;
        }

        // Replace if already a dynamic tool (update in place)
        if (null === $existing) {
            $this->dynamicOrder[] = $name;
        }

        $this->dynamicTools[$name] = new ToolDefinitionDTO(
            name: $name,
            description: $description,
            handler: $handler,
            parametersJsonSchema: $parametersJsonSchema,
            outputJsonSchema: $outputJsonSchema,
            promptLine: '',  // dynamic tools have no prompt metadata
            promptGuidelines: [],
            executionMode: $executionMode,
        );
    }

    /**
     * Remove a dynamic tool by name. No-op if not found.
     */
    public function removeDynamicTool(string $name): void
    {
        if (!isset($this->dynamicTools[$name])) {
            return;
        }

        unset($this->dynamicTools[$name]);
        $this->dynamicOrder = array_values(array_filter(
            $this->dynamicOrder,
            static fn (string $existing): bool => $existing !== $name,
        ));
    }

    /**
     * Return deduped permanent tool prompt lines for the requested tool names only.
     *
     * Iterates permanent registration order. Only names that are registered permanent
     * tools and pass the current allowlist/denylist visibility filter contribute lines.
     * Dynamic/MCP tools and unknown names are ignored (no synthesized text from
     * provider descriptions). Empty promptLine values are skipped.
     *
     * @param list<string> $names Requested tool names (a run's provider tool names)
     *
     * @return list<string>
     */
    public function permanentToolLinesForNames(array $names): array
    {
        $requested = $this->normalizeRequestedPermanentNames($names);
        if ([] === $requested) {
            return [];
        }

        $lines = [];
        $seen = [];

        foreach ($this->permanentOrder as $name) {
            if (!isset($requested[$name]) || !$this->isToolVisible($name)) {
                continue;
            }

            $line = trim($this->permanentTools[$name]->promptLine);
            if ('' === $line || isset($seen[$line])) {
                continue;
            }

            $seen[$line] = true;
            $lines[] = $line;
        }

        return $lines;
    }

    /**
     * Return permanent tool guidelines grouped by owning tool name.
     *
     * Iterates permanent registration order. Only visible permanent tools with
     * non-empty guideline lists contribute a group. When {@see $names} is null,
     * all visible permanent tools are considered; when provided, only the
     * requested permanent names (still filtered by visibility). Dynamic/MCP
     * tools and unknown names are ignored.
     *
     * Guidelines are deduped within each tool group only (first occurrence wins).
     *
     * @param list<string>|null $names null = all visible permanent tools
     *
     * @return array<string, list<string>> Map of tool name => ordered unique guidelines
     */
    public function permanentGuidelinesByTool(?array $names = null): array
    {
        $requested = null;
        if (null !== $names) {
            $requested = $this->normalizeRequestedPermanentNames($names);
            if ([] === $requested) {
                return [];
            }
        }

        $grouped = [];

        foreach ($this->permanentOrder as $name) {
            if (null !== $requested && !isset($requested[$name])) {
                continue;
            }
            if (!$this->isToolVisible($name)) {
                continue;
            }

            $toolGuidelines = [];
            $seen = [];
            foreach ($this->permanentTools[$name]->promptGuidelines as $guideline) {
                $guideline = trim($guideline);
                if ('' === $guideline || isset($seen[$guideline])) {
                    continue;
                }

                $seen[$guideline] = true;
                $toolGuidelines[] = $guideline;
            }

            if ([] === $toolGuidelines) {
                continue;
            }

            $grouped[$name] = $toolGuidelines;
        }

        return $grouped;
    }

    /**
     * Set the allowed tool names (allowlist).
     *
     * When non-empty, only tools whose name is in this set are visible
     * through activeToolDefinitions(), activeToolNames(), and permanentToolLinesForNames(). When empty (default), all tools are visible.
     *
     * `none` is reserved: given alone, no tool is visible, whatever gets registered; given with
     * any other name, it is rejected.
     *
     * Combined with setExcludedToolNames(), final visibility is:
     *   (empty allowlist OR name in allowlist) AND (name NOT in exclusions).
     *
     * Unknown tool names are rejected with \InvalidArgumentException.
     *
     * @param list<string> $names
     *
     * @throws \InvalidArgumentException if any name is not a registered permanent or dynamic tool, or `none` is given with another name
     */
    public function setAllowedToolNames(array $names): void
    {
        $requested = [];
        foreach ($names as $name) {
            $name = trim($name);
            if ('' !== $name) {
                $requested[$name] = true;
            }
        }

        if (isset($requested[self::NONE]) && 1 !== \count($requested)) {
            throw new \InvalidArgumentException(\sprintf('"%s" must be given alone in the allowlist, with no other tool name; given: "%s".', self::NONE, implode('", "', array_keys($requested))));
        }

        foreach (array_keys($requested) as $name) {
            if (self::NONE !== $name && !$this->isKnownToolName($name)) {
                throw new \InvalidArgumentException(\sprintf('Unknown tool name in allowlist: "%s".', $name));
            }
        }

        // Empty or whitespace-only input clears the allowlist: every tool is visible again. `none` alone
        // is not an omitted allowlist but one no tool is in, whatever gets registered.
        $effective = match (true) {
            [] === $requested => null,
            isset($requested[self::NONE]) => [],
            default => $requested,
        };

        // No-op detection: re-applying the same visibility must not churn
        // the definition set (order-insensitive).
        if ($this->sameNameSet($effective, $this->allowedNames)) {
            return;
        }

        $this->allowedNames = $effective;
    }

    /**
     * Set the excluded tool names (denylist).
     *
     * Excluded tools are hidden from activeToolDefinitions(), activeToolNames(),
     * permanentToolLinesForNames().
     *
     * Unknown tool names are rejected with \InvalidArgumentException.
     *
     * @param list<string> $names
     *
     * @throws \InvalidArgumentException if any name is not a registered permanent or dynamic tool
     */
    public function setExcludedToolNames(array $names): void
    {
        $excluded = [];
        foreach ($names as $name) {
            $name = trim($name);
            if ('' === $name) {
                continue;
            }
            if (!$this->isKnownToolName($name)) {
                throw new \InvalidArgumentException(\sprintf('Unknown tool name in exclusions: "%s".', $name));
            }
            $excluded[$name] = true;
        }

        // No-op detection: re-applying the same visibility must not churn
        // the definition set (order-insensitive).
        if ($this->sameNameSet($excluded, $this->excludedNames)) {
            return;
        }

        $this->excludedNames = $excluded;
    }

    /**
     * Return all active tool names (permanent + dynamic) in deterministic
     * order (permanent first, then dynamic, each in insertion order).
     *
     * @return list<string>
     */
    public function activeToolNames(): array
    {
        return [
            ...array_values(array_filter(
                $this->permanentOrder,
                fn (string $name): bool => $this->isToolVisible($name),
            )),
            ...array_values(array_filter(
                $this->dynamicOrder,
                fn (string $name): bool => $this->isToolVisible($name),
            )),
        ];
    }

    /**
     * Return active tool definitions as immutable value objects.
     *
     * Permanent tools first (registration order), then dynamic tools
     * (insertion order). ToolDefinitionDTOs are readonly immutable value
     * objects — callers receive the canonical instance and cannot mutate
     * registry state.
     *
     * @return list<ToolDefinitionDTO>
     */
    public function activeToolDefinitions(): array
    {
        $definitions = [];

        foreach ($this->permanentOrder as $name) {
            if ($this->isToolVisible($name)) {
                $definitions[] = $this->permanentTools[$name];
            }
        }

        foreach ($this->dynamicOrder as $name) {
            if ($this->isToolVisible($name)) {
                $definitions[] = $this->dynamicTools[$name];
            }
        }

        return $definitions;
    }

    /**
     * Look up a single tool definition by name.
     *
     * Searches permanent tools first, then dynamic tools. Returns the
     * canonical immutable ToolDefinitionDTO directly, not a copy.
     *
     * The visibility filter (allowlist/denylist) is applied: returns
     * null for registered but excluded or allowlist-filtered tools,
     * not just for unknown names.  This prevents execution of
     * non-visible tools through the registry.
     *
     * @return ToolDefinitionDTO|null The definition, or null if the tool
     *                                is not registered or is excluded by
     *                                the current visibility filter
     */
    public function toolDefinition(string $name): ?ToolDefinitionDTO
    {
        if (!$this->isToolVisible($name)) {
            return null;
        }

        if (isset($this->permanentTools[$name])) {
            return $this->permanentTools[$name];
        }

        if (isset($this->dynamicTools[$name])) {
            return $this->dynamicTools[$name];
        }

        return null;
    }

    /**
     * @param list<string> $names
     *
     * @return array<string, true> permanent tool names requested at most once each
     */
    private function normalizeRequestedPermanentNames(array $names): array
    {
        $requested = [];
        foreach ($names as $name) {
            $name = trim($name);
            if ('' === $name || !isset($this->permanentTools[$name])) {
                continue;
            }
            $requested[$name] = true;
        }

        return $requested;
    }

    /**
     * Returns true if the given name is a known permanent or dynamic tool.
     */
    private function isKnownToolName(string $name): bool
    {
        return isset($this->permanentTools[$name]) || isset($this->dynamicTools[$name]);
    }

    /**
     * Order-insensitive comparison of two name=>true maps (null = no filter).
     *
     * @param array<string, true>|null $a
     * @param array<string, true>|null $b
     */
    private function sameNameSet(?array $a, ?array $b): bool
    {
        if (null === $a || null === $b) {
            return $a === $b;
        }

        $aKeys = array_keys($a);
        $bKeys = array_keys($b);
        sort($aKeys);
        sort($bKeys);

        return $aKeys === $bKeys;
    }

    /**
     * Returns true if the tool with the given name passes the active
     * allowlist/denylist filters.
     */
    private function isToolVisible(string $name): bool
    {
        if (isset($this->excludedNames[$name])) {
            return false;
        }

        if (null !== $this->allowedNames && !isset($this->allowedNames[$name])) {
            return false;
        }

        return true;
    }
}
