<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tool;

use Ineersa\AgentCore\Domain\Tool\ToolExecutionMode;

/**
 * Immutable snapshot of a single tool registration.
 *
 * Used internally by ToolRegistry for tool metadata storage and exposed
 * via ToolRegistryInterface::activeToolDefinitions() and toolDefinition()
 * for downstream adapters (e.g. RegistryBackedToolbox in TOOLS-R03).
 *
 * The handler is an invokable object (typed as `object` because PHP's
 * callable pseudo-type cannot be used as a property type). Two handler
 * shapes exist:
 * - Typed DTO handlers (built-ins): `__invoke` takes one class-typed parameter.
 *   parametersJsonSchema is null, so Symfony AI generates the provider schema;
 *   `#[MapToolArguments]` maps the DTO properties and constraints to its root.
 * - Raw-array handlers (MCP, public extension adapters):
 *   parametersJsonSchema carries the runtime-provided schema and arguments
 *   are passed through as the flat provider map.
 *
 * The executionMode defaults to sequential. Tool authors/providers should
 * set it in their definition() return when non-default behavior is needed.
 * File-mutation tools (write, edit) must always run sequentially.
 *
 * The description is required because dynamic/raw registrations (MCP,
 * extensions) only carry it here. Typed built-in tools reference the same
 * per-tool class constants (NAME / DESCRIPTION or DESCRIPTION_TEMPLATE) from
 * their definition() so the registry description stays canonical for
 * provider metadata.
 */
final readonly class ToolDefinitionDTO
{
    /**
     * @param string                    $name                 Model-visible tool name (unique identifier)
     * @param string                    $description          Provider-schema description shown to the LLM
     * @param array<string, mixed>|null $outputJsonSchema     Source JSON Schema for structured output, when declared
     * @param array<string, mixed>|null $parametersJsonSchema Runtime-provided JSON Schema for raw-array handlers; null for typed DTO handlers (native generation)
     * @param object                    $handler              Invokable execution handler
     * @param string                    $promptLine           One-line description for the <available_tools> prompt section
     * @param list<string>              $promptGuidelines     Zero or more guideline strings for the prompt guidelines section
     * @param ToolExecutionMode         $executionMode        Execution mode for this tool (default: Sequential)
     * @param int|null                  $timeoutSeconds       Per-tool cooperative timeout budget in seconds; null means no ambient deadline
     * @param string|null               $extensionOwnerClass  Owning extension FQCN when registered by an extension; null for built-ins
     * @param bool                      $scriptOnly           Callable only from code mode scripts: kept out of provider tool schemas, kept in the execution allowlist
     * @param string|null               $runtimeDefinition    Hand-written PHP declaration (docblock plus `function <name>(...)` signature line, no body, no return type) of the tool's code mode function; null means no function
     */
    public function __construct(
        public readonly string $name,
        public readonly string $description,
        public readonly object $handler,
        public readonly ?array $parametersJsonSchema = null,
        public readonly string $promptLine = '',
        public readonly array $promptGuidelines = [],
        public readonly ToolExecutionMode $executionMode = ToolExecutionMode::Sequential,
        public readonly ?int $timeoutSeconds = null,
        public readonly ?string $extensionOwnerClass = null,
        public readonly bool $mainOnly = false,
        public readonly ?array $outputJsonSchema = null,
        public readonly bool $scriptOnly = false,
        public readonly ?string $runtimeDefinition = null,
    ) {
    }
}
