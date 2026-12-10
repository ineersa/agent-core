<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Mcp\Tool;

use Ineersa\AgentCore\Domain\Tool\ToolExecutionMode;
use Ineersa\CodingAgent\Mcp\Catalog\McpServerCatalogEntryDTO;
use Ineersa\CodingAgent\Mcp\Catalog\McpServerCatalogStatusEnum;
use Ineersa\CodingAgent\Mcp\Catalog\McpToolCatalogDTO;
use Ineersa\CodingAgent\Mcp\Catalog\McpToolCatalogStoreInterface;
use Ineersa\CodingAgent\Mcp\Catalog\McpToolDefinitionDTO;
use Ineersa\CodingAgent\Mcp\Config\McpServerDiscoveryEnum;
use Ineersa\CodingAgent\Tool\ToolRegistryInterface;
use Psr\Log\LoggerInterface;

/**
 * Bridges the session MCP tool catalog into the ToolRegistry dynamic-tool
 * path so discovered MCP tools are visible to the LLM before schema
 * resolution.
 *
 * Call registerUsingCatalogFrom() from the tool-set resolver hook before
 * CodingAgentToolSetResolver builds the active snapshot.  Missing or
 * not-yet-written catalogs are a no-op — MCP tools register only when
 * the catalog exists.
 *
 * Ownership tracking prevents stale MCP tools from surviving across
 * handled runs in long-lived consumers.  Only tool names tracked by
 * this registrar instance are removed; unrelated dynamic tools
 * (extension-registered, other consumers) are never touched.
 *
 * Synchronization is idempotent: an unchanged catalog (same catalog run id
 * and effective content) is a no-op, so per-LLM-step resolver calls do not
 * churn handler objects or the registry revision.
 */
final class McpToolRegistrar
{
    /**
     * @var array<string, true> MCP-owned dynamic tool names tracked by this instance
     */
    private array $ownedNames = [];

    /**
     * Deterministic fingerprint of the last synchronized catalog (including
     * the catalog run id). A matching fingerprint means the registered MCP
     * dynamic tools are already current, so the remove/re-register cycle is
     * skipped entirely: handler object identities and the registry revision
     * stay stable across unchanged LLM steps.
     */
    private ?string $catalogFingerprint = null;

    /** @var array<string, string> Function name => MCP tool name, of the generated declarations of the last registration */
    private array $functionNames = [];
    private ?McpToolCatalogDTO $registeredCatalog = null;
    private ?string $registeredRunId = null;

    public function __construct(
        private readonly McpToolCatalogStoreInterface $catalogStore,
        private readonly ToolRegistryInterface $toolRegistry,
        private readonly McpToolHandlerFactory $handlerFactory,
        private readonly LoggerInterface $logger,
    ) {
    }

    /** @return array{?McpToolCatalogDTO, array<string, true>} */
    public function registeredCatalog(string $runId): array
    {
        return $this->registeredRunId === $runId ? [$this->registeredCatalog, $this->ownedNames] : [null, []];
    }

    /**
     * Synchronize MCP dynamic tools for a run from a catalog snapshot.
     *
     * Child agent runs typically reuse the parent session catalog (parent_run_id)
     * while tool invocation context remains the active run id.
     *
     * An unchanged catalog (matching fingerprint) is a no-op — previously
     * registered MCP tools stay in place with their handler identities
     * intact. When the catalog changed or is missing, previously MCP-owned
     * dynamic tools tracked by this registrar instance are removed first so
     * stale tools from a prior run are cleared even when the current-run
     * catalog is missing; then the catalog is registered from connected
     * servers.
     *
     * Collision diagnostics are logged at warning level with
     * structured context (component=mcp, mcp_event=tool.collision);
     * the collided tool is skipped so non-colliding tools still
     * register.
     *
     * Every caught exception is either propagated forward or logged
     * with structured diagnostics — empty catch blocks are forbidden
     * per AGENTS.md.
     */
    public function registerUsingCatalogFrom(string $runId, string $catalogRunId, ?string $fallbackRunId = null): void
    {
        // Read the catalog first: the fingerprint must cover both the
        // catalog run id and the effective content so switching runs or
        // catalogs can never reuse a stale snapshot.
        $this->registeredRunId = null;
        $catalog = $this->catalogStore->read($catalogRunId);
        if (null === $catalog && null !== $fallbackRunId) {
            $catalogRunId = $fallbackRunId;
            $catalog = $this->catalogStore->read($catalogRunId);
        }
        $fingerprint = $this->fingerprintFor($catalogRunId, $catalog);

        // Idempotent no-op: this exact catalog state was already
        // synchronized by this registrar instance. Keep the registered
        // McpToolHandler objects and the registry revision stable instead
        // of removing and re-creating every owned tool on every LLM step.
        if ($fingerprint === $this->catalogFingerprint) {
            $this->registeredCatalog = $catalog;
            $this->registeredRunId = $runId;

            return;
        }

        // Remove previously MCP-owned dynamic tools from this registrar
        // instance so stale tools from prior runs/catalogs are cleared
        // before new registration.  Unrelated dynamic tools are never
        // touched.
        $this->removeOwnedTools();

        // Null means no catalog exists yet — after stale removal this is
        // a no-op (no tools registered for this catalog state).
        if (null === $catalog) {
            $this->catalogFingerprint = $fingerprint;

            return;
        }

        $this->registerFromCatalog($catalog, $runId);
        $this->registeredCatalog = $catalog;
        $this->registeredRunId = $runId;
        $this->catalogFingerprint = $fingerprint;
    }

    public function clearRegistration(): void
    {
        $this->registeredRunId = null;
        $this->registeredCatalog = null;
        $this->catalogFingerprint = null;
        $this->removeOwnedTools();
    }

    /**
     * Deterministic content fingerprint of the effective MCP registration
     * surface: catalog run id plus every connected server's discovery setting
     * and tool identity, description, and input and output schemas, in catalog
     * order. Non-cryptographic
     * (xxh128) — it only guards against redundant re-registration churn.
     */
    private function fingerprintFor(string $catalogRunId, ?McpToolCatalogDTO $catalog): string
    {
        $content = [$catalogRunId];

        if (null !== $catalog) {
            foreach ($catalog->servers as $serverEntry) {
                if (McpServerCatalogStatusEnum::CONNECTED !== $serverEntry->status) {
                    continue;
                }

                foreach ($serverEntry->tools as $tool) {
                    $content[] = [
                        $serverEntry->serverName,
                        $serverEntry->discovery->value,
                        $tool->mcpName,
                        $tool->hatfieldName,
                        $tool->description,
                        $tool->inputSchema,
                        $tool->outputSchema,
                    ];
                }
            }
        }

        return hash('xxh128', json_encode($content, \JSON_THROW_ON_ERROR));
    }

    /**
     * Remove all MCP-owned dynamic tools tracked by this instance.
     *
     * Only removes tools whose names are in $this->ownedNames —
     * unrelated dynamic tools (extension-registered, etc.) are
     * preserved.
     */
    private function removeOwnedTools(): void
    {
        foreach ($this->ownedNames as $name => $_) {
            $this->toolRegistry->removeDynamicTool($name);
        }

        $this->ownedNames = [];
    }

    /**
     * Iterate connected catalog servers and register their tools as
     * dynamic registry entries.
     */
    private function registerFromCatalog(McpToolCatalogDTO $catalog, string $runId): void
    {
        $this->functionNames = [];
        foreach ($catalog->servers as $serverEntry) {
            if (McpServerCatalogStatusEnum::CONNECTED !== $serverEntry->status) {
                // Failed/unavailable servers have no usable tools —
                // skip silently.
                continue;
            }

            $this->registerServerTools($serverEntry, $runId);
        }
    }

    /**
     * Register every tool from a connected server entry.
     *
     * Each tool is registered individually so a collision or exception
     * for one tool does not block others from the same server.
     */
    private function registerServerTools(
        McpServerCatalogEntryDTO $serverEntry,
        string $runId,
    ): void {
        foreach ($serverEntry->tools as $toolDef) {
            $this->registerOneTool($toolDef, $serverEntry->serverName, $runId, McpServerDiscoveryEnum::Direct === $serverEntry->discovery);
        }
    }

    /**
     * Register a single MCP tool definition as a dynamic tool.
     *
     * Collision detection: if a tool with the same Hatfield name
     * already exists in the registry after MCP-owned stale removal
     * (either a permanent tool or an unrelated dynamic tool), the
     * MCP tool is skipped with a structured warning.  MCP tools
     * never overwrite non-owned tools.
     */
    private function registerOneTool(
        McpToolDefinitionDTO $toolDef,
        string $serverName,
        string $runId,
        bool $direct,
    ): void {
        $hatfieldName = $toolDef->hatfieldName;

        // Collision check: if the name exists after we removed our own
        // stale entries, it belongs to someone else (permanent tool or
        // unrelated dynamic tool).  Skip with structured warning.
        //
        // Note: toolDefinition() applies visibility filtering
        // (allowlist/denylist).  A hidden permanent tool may pass
        // this check but still cause addDynamicTool() to throw.
        // The catch block below handles that path.
        if (null !== $this->toolRegistry->toolDefinition($hatfieldName)) {
            $this->logger->warning(
                \sprintf(
                    'MCP tool "%s" (server "%s") name collision with existing tool "%s" — skipped.',
                    $toolDef->mcpName,
                    $serverName,
                    $hatfieldName,
                ),
                [
                    'component' => 'mcp',
                    'mcp_event' => 'tool.collision',
                    'event_type' => 'tool.collision',
                    'server_name' => $serverName,
                    'mcp_tool_name' => $toolDef->mcpName,
                    'hatfield_tool_name' => $hatfieldName,
                    'reason' => 'tool_name_collision',
                    'run_id' => $runId,
                    'session_id' => $runId,
                ],
            );

            return;
        }

        // Guard against empty description — the registry requires
        // non-empty strings.  Fall back to a safe placeholder.
        $description = '' !== $toolDef->description
            ? $toolDef->description
            : \sprintf('MCP tool "%s" from server "%s"', $toolDef->mcpName, $serverName);

        $handler = $this->handlerFactory->create(
            serverName: $serverName,
            mcpName: $toolDef->mcpName,
            outputSchema: $toolDef->outputSchema,
        );

        try {
            $declaration = $direct ? $this->declaration($toolDef, $serverName, $description, $runId) : null;
            $this->toolRegistry->addDynamicTool(
                name: $hatfieldName,
                description: $description,
                parametersJsonSchema: $toolDef->inputSchema,
                outputJsonSchema: $toolDef->outputSchema,
                handler: $handler,
                executionMode: ToolExecutionMode::Sequential,
                runtimeDefinition: $declaration,
            );

            // Track as MCP-owned so future stale-removal cleans it up.
            $this->ownedNames[$hatfieldName] = true;
            if (null !== $declaration) {
                $this->functionNames[McpFunctionDeclarationGenerator::functionName($hatfieldName)] = $hatfieldName;
            }
        } catch (\Throwable $e) {
            // addDynamicTool rejects permanent/dynamic name collisions
            // with \InvalidArgumentException, including hidden
            // permanent tools that bypassed the visibility-filtered
            // toolDefinition() check above.  Log and continue so
            // other tools still register.
            $this->logger->warning(
                \sprintf(
                    'Failed to register MCP dynamic tool "%s" (server "%s"): %s',
                    $hatfieldName,
                    $serverName,
                    $e->getMessage(),
                ),
                [
                    'component' => 'mcp',
                    'mcp_event' => 'tool.register_failed',
                    'event_type' => 'tool.register_failed',
                    'server_name' => $serverName,
                    'mcp_tool_name' => $toolDef->mcpName,
                    'hatfield_tool_name' => $hatfieldName,
                    'error_class' => $e::class,
                    'error_message' => $e->getMessage(),
                    'run_id' => $runId,
                    'session_id' => $runId,
                ],
            );
        }
    }

    /**
     * The generated code mode declaration of a `direct` server's tool, or null when its function name is taken:
     * by a PHP function, a bootstrap helper, a tool, or an earlier MCP tool whose name maps to the same function.
     * The tool stays reachable through mcp_tool(); the omission is logged, and the function is never shadowed.
     */
    private function declaration(McpToolDefinitionDTO $toolDef, string $serverName, string $description, string $runId): ?string
    {
        $function = McpFunctionDeclarationGenerator::functionName($toolDef->hatfieldName);
        $takenBy = match (true) {
            isset($this->functionNames[$function]) => 'the MCP tool "'.$this->functionNames[$function].'"',
            \in_array($function, McpFunctionDeclarationGenerator::RESERVED_NAMES, true) => 'a code mode helper',
            !McpFunctionDeclarationGenerator::isDeclarableName($function) => 'a PHP reserved word',
            \function_exists($function) && (new \ReflectionFunction($function))->isInternal() => 'a PHP function',
            null !== $this->toolRegistry->toolDefinition($function) => 'the tool "'.$function.'"',
            default => null,
        };
        if (null === $takenBy) {
            return McpFunctionDeclarationGenerator::generate($toolDef->hatfieldName, $description, $toolDef->inputSchema);
        }
        $this->logger->warning(
            \sprintf('MCP tool "%s" (server "%s") has no code mode function: %s() is already %s; call it with mcp_tool().', $toolDef->hatfieldName, $serverName, $function, $takenBy),
            [
                'component' => 'mcp',
                'mcp_event' => 'tool.function_collision',
                'event_type' => 'tool.function_collision',
                'server_name' => $serverName,
                'mcp_tool_name' => $toolDef->mcpName,
                'hatfield_tool_name' => $toolDef->hatfieldName,
                'function_name' => $function,
                'run_id' => $runId,
                'session_id' => $runId,
            ],
        );

        return null;
    }
}
