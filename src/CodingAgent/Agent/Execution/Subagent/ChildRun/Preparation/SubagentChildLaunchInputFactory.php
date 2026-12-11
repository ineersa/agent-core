<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Preparation;

use Ineersa\AgentCore\Domain\Message\AgentMessage;
use Ineersa\AgentCore\Domain\Run\RunMetadata;
use Ineersa\AgentCore\Domain\Run\StartRunInput;
use Ineersa\AgentCore\Domain\Tool\DTO\ToolLaunchContextDTO;
use Ineersa\CodingAgent\Agent\ChildExtensionSelectionService;
use Ineersa\CodingAgent\Agent\Definition\AgentDefinitionDTO;
use Ineersa\CodingAgent\Agent\Execution\AgentPromptBuilder;
use Ineersa\CodingAgent\Agent\Execution\ChildRun\Contract\AgentChildLaunchContextDTO;
use Ineersa\CodingAgent\Agent\Execution\ChildRun\Contract\ChildRunIdentityDTO;
use Ineersa\CodingAgent\Agent\Execution\ChildRun\Contract\PreparedAgentChildRunDTO;
use Ineersa\CodingAgent\Agent\Execution\RunStartedMetadataReader;
use Ineersa\CodingAgent\Agent\Execution\SubagentToolSetResolver;
use Ineersa\CodingAgent\Config\Ai\AiModelReference;
use Ineersa\CodingAgent\Config\AppConfig;
use Ineersa\CodingAgent\Config\ModelResolver;
use Ineersa\CodingAgent\Mcp\Context\McpContextBuilder;
use Ineersa\CodingAgent\Session\SessionScratchDirectory;
use Ineersa\CodingAgent\Skills\SkillsContextBuilder;
use Ineersa\CodingAgent\Tool\BashTool;
use Ineersa\CodingAgent\Tool\Cli\HatfieldToolsContextBuilder;
use Ineersa\CodingAgent\Tool\CodeMode\CodeModeRuntimeContextBuilder;
use Ineersa\CodingAgent\Tool\CodeModeTool;
use Ineersa\CodingAgent\Tool\ToolRegistryInterface;
use Ineersa\CodingAgent\Tool\ToolSurfaceToolSetResolver;

final class SubagentChildLaunchInputFactory
{
    public function __construct(
        private readonly AgentPromptBuilder $promptBuilder,
        private readonly SkillsContextBuilder $skillsContextBuilder,
        private readonly AppConfig $appConfig,
        private readonly ChildExtensionSelectionService $childExtensionSelection,
        private readonly ToolRegistryInterface $toolRegistry,
        private readonly RunStartedMetadataReader $metadataReader,
        private readonly ModelResolver $modelResolver,
        private readonly McpContextBuilder $mcpContext,
        private readonly CodeModeRuntimeContextBuilder $codeModeContext,
        private readonly HatfieldToolsContextBuilder $hatfieldToolsContext,
        private readonly SubagentToolSetResolver $childToolSets,
        private readonly ToolSurfaceToolSetResolver $toolSurface,
        private readonly SessionScratchDirectory $scratch,
    ) {
    }

    /**
     * Resolve concrete non-empty launch model/reasoning without building prompts.
     *
     * A model or reasoning override from the subagent tool replaces the
     * definition's value; omitted, resolution is the definition's, then the
     * parent's. The level is clamped to the effective model's supported levels
     * so the recorded and displayed level is the one the child runs at.
     *
     * @return array{model: string, reasoning: string}
     */
    public function resolveLaunchIdentity(
        AgentDefinitionDTO $definition,
        string $parentRunId,
        ?string $parentModel = null,
        ?string $modelOverride = null,
        ?string $reasoningOverride = null,
    ): array {
        $model = $this->resolveEffectiveChildModel($modelOverride ?? $definition->model, $parentModel);
        $reasoning = $this->resolveEffectiveChildReasoning($reasoningOverride ?? $definition->thinking, $parentRunId);
        $modelReference = AiModelReference::tryParse($model);

        return [
            'model' => $model,
            'reasoning' => null !== $modelReference ? $this->modelResolver->clampReasoningLevel($reasoning, $modelReference) : $reasoning,
        ];
    }

    /**
     * @param list<string>                                 $allowedTools
     * @param array<string, mixed>                         $mcp
     * @param array{model: string, reasoning: string}|null $launch       Launch identity already resolved and reserved for this child; null resolves it from the definition
     */
    public function buildPrepared(
        ChildRunIdentityDTO $identity,
        AgentDefinitionDTO $definition,
        array $allowedTools,
        array $mcp,
        ?string $parentModel = null,
        ?ToolLaunchContextDTO $launchContext = null,
        ?array $launch = null,
    ): PreparedAgentChildRunDTO {
        $effectiveExtensions = $this->childExtensionSelection->resolveForSubagent($definition);
        $this->childExtensionSelection->assertSelectedAvailable(
            $effectiveExtensions,
            \sprintf('Subagent "%s" launch', $identity->displayName),
        );
        $allowedTools = $this->filterToolsByExtensions($allowedTools, $effectiveExtensions);

        $resolvedLaunchContext = $this->resolveChildLaunchContext($identity, $definition, $launchContext);
        /** @var list<string> $mcpTools Resolved MCP policy, distinct from ordinary native tools. */
        $mcpTools = $mcp['tools'] ?? [];
        // The child's tool set as resolve() will give it once its run_started exists;
        // its prompt lists the tools its requests will declare.
        $childTools = $this->childToolSets->resolveForLaunch('registered', $allowedTools, $effectiveExtensions);
        $messages = $this->promptBuilder->build(
            definition: $definition,
            task: $identity->taskSummary,
            artifactId: $identity->artifactId,
            allowedTools: $this->toolSurface->narrow($childTools)->toolNames,
            agentsMd: $resolvedLaunchContext->agentsMd,
            skillsContext: $resolvedLaunchContext->skillsContext,
            allowedExtensions: $effectiveExtensions,
            mcpContext: $this->mcpContext->build(array_values(array_intersect($allowedTools, $mcpTools)), \in_array(CodeModeTool::NAME, $allowedTools, true), \in_array(BashTool::NAME, $allowedTools, true)),
        );
        $codeModeContext = $this->codeModeContext->build($childTools->allowListNames);
        if ('' !== $codeModeContext) {
            array_splice($messages, -1, 0, [new AgentMessage('user-context', [['type' => 'text', 'text' => $codeModeContext]], metadata: ['source' => CodeModeRuntimeContextBuilder::SOURCE])]);
        }
        $hatfieldTools = $this->hatfieldToolsContext->build($childTools->allowListNames);
        if ('' !== $hatfieldTools) {
            array_splice($messages, -1, 0, [new AgentMessage('user-context', [['type' => 'text', 'text' => $hatfieldTools]], metadata: ['source' => HatfieldToolsContextBuilder::SOURCE])]);
        }
        // Children share their parent's scratch directory; say so before the task message.
        array_splice($messages, -1, 0, [new AgentMessage('user-context', [['type' => 'text', 'text' => $this->scratch->context($identity->parentRunId)]], metadata: ['source' => 'scratch_directory'])]);

        // The run starts on exactly the reserved launch identity. Without one,
        // pin the definition model, else the exact parent execution model that
        // produced the tool call; reasoning is the definition thinking, else
        // canonical parent/session resolution (run_started metadata → session →
        // ai.default_reasoning → medium), clamped to the effective model.
        $launch ??= $this->resolveLaunchIdentity($definition, $identity->parentRunId, $parentModel);
        $effectiveModel = $launch['model'];
        $effectiveReasoning = $launch['reasoning'];

        $childMetadata = $this->buildChildRunMetadata(
            parentRunId: $identity->parentRunId,
            agentName: $identity->displayName,
            artifactId: $identity->artifactId,
            model: $effectiveModel,
            reasoning: $effectiveReasoning,
            allowedTools: $allowedTools,
            mcp: $mcp,
            extensions: $effectiveExtensions,
        );

        // Prepared identity always carries the concrete launch identity used for RunMetadata.
        $launchIdentity = new ChildRunIdentityDTO(
            parentRunId: $identity->parentRunId,
            childRunId: $identity->childRunId,
            artifactId: $identity->artifactId,
            displayName: $identity->displayName,
            taskSummary: $identity->taskSummary,
            batchIndex: $identity->batchIndex,
        );

        return new PreparedAgentChildRunDTO(
            identity: $launchIdentity,
            startRunInput: new StartRunInput(
                messages: $messages,
                runId: $identity->childRunId,
                metadata: $childMetadata,
            ),
        );
    }

    /**
     * @param list<string>         $allowedTools
     * @param array<string, mixed> $mcp
     * @param list<string>         $extensions
     */
    private function buildChildRunMetadata(
        string $parentRunId,
        string $agentName,
        string $artifactId,
        string $model,
        string $reasoning,
        array $allowedTools,
        array $mcp,
        array $extensions,
    ): RunMetadata {
        $contextWindow = $this->resolveContextWindowForModel($model);

        return new RunMetadata(
            session: [
                'kind' => 'agent_child',
                'parent_run_id' => $parentRunId,
                'agent_name' => $agentName,
                'artifact_id' => $artifactId,
                'interactive' => true,
            ],
            model: $model,
            reasoning: $reasoning,
            toolsScope: [
                'allowed_tools' => $allowedTools,
                'mcp' => $mcp,
            ],
            contextWindow: $contextWindow > 0 ? $contextWindow : null,
            extensions: $extensions,
        );
    }

    private function resolveEffectiveChildModel(?string $definitionModel, ?string $parentModel): string
    {
        $explicit = null !== $definitionModel ? trim($definitionModel) : '';
        if ('' !== $explicit) {
            return $explicit;
        }

        $inherited = null !== $parentModel ? trim($parentModel) : '';
        if ('' !== $inherited) {
            return $inherited;
        }

        throw new \RuntimeException('Cannot launch child run: missing explicit child model and parent execution model snapshot.');
    }

    private function resolveEffectiveChildReasoning(?string $definitionThinking, string $parentRunId): string
    {
        $explicit = null !== $definitionThinking ? trim($definitionThinking) : null;
        if (null !== $explicit && '' === $explicit) {
            $explicit = null;
        }

        // Prefer durable parent run_started reasoning when definition has no override,
        // then fall through the canonical ModelResolver session/default/product chain.
        if (null === $explicit) {
            $parentMetadata = $this->metadataReader->readRunStartedMetadata($parentRunId);
            $parentReasoning = $parentMetadata?->reasoning;
            if (null !== $parentReasoning && '' !== trim($parentReasoning)) {
                return trim($parentReasoning);
            }
        }

        $resolved = trim($this->modelResolver->resolveInitialReasoning($explicit, $parentRunId));
        if ('' === $resolved) {
            throw new \RuntimeException('Cannot launch child run: canonical reasoning resolution produced an empty value.');
        }

        return $resolved;
    }

    private function resolveContextWindowForModel(?string $model): int
    {
        if (null === $model || '' === trim($model)) {
            return 0;
        }

        $catalog = $this->appConfig->catalog;
        if (null === $catalog) {
            return 0;
        }

        $ref = AiModelReference::tryParse($model);
        if (null === $ref) {
            return 0;
        }

        $definition = $catalog->getModel($ref);

        return null !== $definition ? ($definition->contextWindow ?? 0) : 0;
    }

    private function resolveChildLaunchContext(
        ChildRunIdentityDTO $identity,
        AgentDefinitionDTO $definition,
        ?ToolLaunchContextDTO $launchContext,
    ): AgentChildLaunchContextDTO {
        $agentsMd = '';
        if ($definition->inheritProjectContext) {
            if (null === $launchContext) {
                throw new \RuntimeException('Cannot launch subagent with inherited project context: owner-prepared immutable launch context is required.');
            }
            if ($launchContext->producingRunId !== $identity->parentRunId) {
                throw new \RuntimeException(\sprintf('Cannot launch subagent: launch context producing run %s does not match parent run %s.', $launchContext->producingRunId, $identity->parentRunId));
            }
            $agentsMd = $launchContext->agentsContext;
        }

        return new AgentChildLaunchContextDTO(
            agentsMd: $agentsMd,
            skillsContext: $this->resolveSkillsContextForChild($definition),
        );
    }

    private function resolveSkillsContextForChild(AgentDefinitionDTO $definition): string
    {
        if ([] === $definition->skills) {
            return '';
        }

        return $this->skillsContextBuilder->buildFor($definition->skills);
    }

    /**
     * @param list<string> $allowedTools
     * @param list<string> $allowedExtensions
     *
     * @return list<string>
     */
    private function filterToolsByExtensions(array $allowedTools, array $allowedExtensions): array
    {
        $allowed = array_fill_keys($allowedExtensions, true);

        return array_values(array_filter(
            $allowedTools,
            function (string $name) use ($allowed): bool {
                $definition = $this->toolRegistry->toolDefinition($name);
                if (null === $definition) {
                    return true;
                }
                $owner = $definition->extensionOwnerClass;

                return null === $owner || isset($allowed[$owner]);
            },
        ));
    }
}
