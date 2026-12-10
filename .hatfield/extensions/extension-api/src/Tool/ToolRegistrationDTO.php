<?php

declare(strict_types=1);

namespace Ineersa\Hatfield\ExtensionApi\Tool;

/**
 * Data transfer object for registering a permanent tool via the extension API.
 *
 * Extensions construct this DTO and pass it to ExtensionApiInterface::registerTool().
 * The Hatfield registry maps these fields to its internal permanent tool metadata
 * for provider schema exposure, execution allowlist, and system prompt summary.
 *
 * This DTO is immutable. All properties are readonly.
 * Dynamic tool management uses separate host APIs and is not exposed
 * through the public Extension API in v1.
 *
 * Handler may be an argument-only handler or a contextual handler that
 * receives {@see ToolInvocationContextDTO}.
 */
final readonly class ToolRegistrationDTO
{
    /**
     * @param string                                                                $name                 unique tool name exposed to the LLM
     * @param string                                                                $description          short description for the provider schema
     * @param array<string, mixed>                                                  $parametersJsonSchema JSON Schema describing tool parameters
     * @param ExtensionToolHandlerInterface|ContextualExtensionToolHandlerInterface $handler              extension-facing tool execution handler
     * @param string|null                                                           $promptSummary        optional one-line summary, listed where a system prompt template uses {available_tools_list}
     * @param string[]                                                              $promptGuidelines     optional bullet-point guidelines for the system prompt guidelines section
     * @param int|null                                                              $timeoutSeconds       optional cooperative timeout budget for this tool; null means no ambient deadline
     * @param array<string, mixed>|null                                             $outputSchema         optional JSON Schema for the structured content the tool returns to scripts
     * @param string|null                                                           $runtimeDefinition    optional PHP declaration of the tool's code mode function: a docblock plus `function <name>(...)` with no body and no return type; null means no function
     */
    public function __construct(
        public readonly string $name,
        public readonly string $description,
        public readonly array $parametersJsonSchema,
        public readonly ExtensionToolHandlerInterface|ContextualExtensionToolHandlerInterface $handler,
        public readonly ?string $promptSummary = null,
        public readonly array $promptGuidelines = [],
        public readonly ?int $timeoutSeconds = null,
        public readonly bool $mainOnly = false,
        public readonly ?array $outputSchema = null,
        public readonly ?string $runtimeDefinition = null,
    ) {
        if (null !== $this->timeoutSeconds && $this->timeoutSeconds <= 0) {
            throw new \InvalidArgumentException('ToolRegistrationDTO timeoutSeconds must be null or a positive integer.');
        }
    }
}
