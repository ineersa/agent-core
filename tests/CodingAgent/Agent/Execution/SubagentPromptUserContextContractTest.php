<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Agent\Execution;

use Ineersa\AgentCore\Application\DTO\RunStateReplayResult;
use Ineersa\AgentCore\Application\Tool\StackToolExecutionContextAccessor;
use Ineersa\AgentCore\Application\Tool\ToolContext;
use Ineersa\AgentCore\Contract\EventStoreInterface;
use Ineersa\AgentCore\Contract\Hook\NullCancellationToken;
use Ineersa\AgentCore\Contract\Replay\RunStateRebuilderInterface;
use Ineersa\AgentCore\Contract\Tool\ActiveToolSet;
use Ineersa\AgentCore\Contract\Tool\ToolSetResolverInterface;
use Ineersa\AgentCore\Domain\Message\AgentMessage;
use Ineersa\AgentCore\Domain\Message\ExecuteToolCall;
use Ineersa\AgentCore\Domain\Run\RunState;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\AgentCore\Domain\Tool\DTO\ToolLaunchContextDTO;
use Ineersa\AgentCore\Tests\Support\AttributeSerializerValidatorTestFactory;
use Ineersa\AgentCore\Tests\Support\InMemoryEventStore;
use Ineersa\CodingAgent\Agent\Artifact\AgentArtifactRegistry;
use Ineersa\CodingAgent\Agent\Artifact\AgentChildRunDirectory;
use Ineersa\CodingAgent\Agent\ChildExtensionSelectionService;
use Ineersa\CodingAgent\Agent\Definition\AgentDefinitionCatalog;
use Ineersa\CodingAgent\Agent\Definition\AgentDefinitionDTO;
use Ineersa\CodingAgent\Agent\Execution\AgentMcpToolsResolver;
use Ineersa\CodingAgent\Agent\Execution\AgentPromptBuilder;
use Ineersa\CodingAgent\Agent\Execution\AgentToolPolicyResolver;
use Ineersa\CodingAgent\Agent\Execution\RunStartedMetadataReader;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\SubagentChildRunBatchLifecycleListener;
use Ineersa\CodingAgent\Agent\Execution\SubagentChildProgressSummaryBuilder;
use Ineersa\CodingAgent\Agent\Execution\SubagentExecutionService;
use Ineersa\CodingAgent\Agent\Execution\SubagentToolSetResolver;
use Ineersa\CodingAgent\Config\AgentsConfig;
use Ineersa\CodingAgent\Config\AppConfig;
use Ineersa\CodingAgent\Config\CodeModeConfig;
use Ineersa\CodingAgent\Config\ModelResolver;
use Ineersa\CodingAgent\Entity\DeferredSubagentBatchRepository;
use Ineersa\CodingAgent\Mcp\Catalog\McpToolCatalogStoreInterface;
use Ineersa\CodingAgent\Mcp\Context\McpContextBuilder;
use Ineersa\CodingAgent\Mcp\Tool\McpDiscoveryToolSetResolver;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Session\SessionScratchDirectory;
use Ineersa\CodingAgent\Skills\SkillsContextBuilder;
use Ineersa\CodingAgent\SystemPrompt\SystemPromptBuilder;
use Ineersa\CodingAgent\Tests\Agent\Execution\Support\PipelineCapturingAgentRunner;
use Ineersa\CodingAgent\Tests\Agent\Execution\Support\PromptContractTestSupport;
use Ineersa\CodingAgent\Tests\Agent\Execution\Support\ProviderBoundaryCaptureSupport;
use Ineersa\CodingAgent\Tests\Support\Mcp\TestMcpConfigLoaderFactory;
use Ineersa\CodingAgent\Tests\Support\StubRunRelationshipReader;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use Ineersa\CodingAgent\Tool\Cli\HatfieldToolsContextBuilder;
use Ineersa\CodingAgent\Tool\CodeMode\CodeModeUnsupportedTools;
use Ineersa\CodingAgent\Tool\CodingAgentToolSetResolver;
use Ineersa\CodingAgent\Tool\ToolFilterRuntimeConfig;
use Ineersa\CodingAgent\Tool\ToolRegistry;
use Ineersa\CodingAgent\Tool\ToolRegistryInterface;
use PHPUnit\Framework\Attributes\Group;
use Psr\Container\ContainerInterface;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Agent\Toolbox\ToolResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Tool\ExecutionReference;
use Symfony\AI\Platform\Tool\Tool;
use Symfony\Component\Filesystem\Filesystem;

/**
 * GF-05 immutable RED specification for child subagent prompt/message contract.
 *
 * @group gf-05-prompt-contract
 */
#[Group('gf-05-prompt-contract')]
final class SubagentPromptUserContextContractTest extends IsolatedKernelTestCase
{
    public function testChildRunUsesReviewedUserContextLayoutAndCanonicalRunStarted(): void
    {
        $parentRunId = 'parent-gf05-layout';
        $marker = 'GF05_PROJECT_INSTRUCTION_MARKER';
        $agentsContext = '<project_context><project_instructions path="/x/AGENTS.md">'.$marker.'</project_instructions></project_context>';

        $parentState = new RunState(
            runId: $parentRunId,
            status: RunStatus::Running,
            version: 1,
            turnNo: 0,
            lastSeq: 0,
            isStreaming: false,
            pendingToolCalls: [],
            errorMessage: null,
            messages: [
                new AgentMessage(role: 'system', content: [['type' => 'text', 'text' => 'parent-system']]),
                new AgentMessage(
                    role: 'user-context',
                    content: [['type' => 'text', 'text' => $agentsContext]],
                    metadata: ['source' => 'agents_context'],
                ),
            ],
            activeStepId: 'parent-step',
            model: 'test-model',
        );

        $eventStore = new InMemoryEventStore();
        $pipelineRunner = PipelineCapturingAgentRunner::create($eventStore);

        $service = $this->buildSubagentService(
            parentState: $parentState,
            eventStore: $eventStore,
            agentRunner: $pipelineRunner,
            catalog: new AgentDefinitionCatalog([
                new AgentDefinitionDTO(
                    name: 'gf05-scout',
                    description: 'GF05 scout',
                    tools: ['read'],
                    instructions: 'Scout child instructions.',
                ),
            ]),
            prepare: new ExecuteToolCall(
                $parentRunId,
                1,
                'gf05-scout-call-step',
                1,
                hash('sha256', 'gf05-scout-call'),
                'gf05-scout-call',
                'subagent',
                [
                    'agent' => 'gf05-scout',
                    'task' => 'Inspect layout contract',
                ],
                0,
                parentModel: 'test-model',
            ));

        self::getContainer()->get(StackToolExecutionContextAccessor::class)->with(new ToolContext(
            runId: $parentRunId,
            turnNo: 1,
            toolCallId: 'gf05-scout-call',
            toolName: 'subagent',
            cancellationToken: new NullCancellationToken(),
            timeoutSeconds: 120,
            orderIndex: 0,
            parentModel: 'test-model',
            launchContext: new ToolLaunchContextDTO(
                producingRunId: $parentRunId,
                producingTurnNo: 1,
                producingModel: 'test-model',
                agentsContext: $agentsContext,
            ),
        ), static fn () => $service->execute($parentRunId, 'gf05-scout', 'Inspect layout contract'));

        $this->assertNotNull($pipelineRunner->lastStartInput);
        $canonical = $pipelineRunner->lastStartInput->messages;
        $this->assertSame('system', $canonical[0]->role);

        $runStarted = PromptContractTestSupport::findRunStartedEvent($eventStore, $pipelineRunner->lastStartInput->runId ?? '');
        $this->assertNotNull($runStarted, 'Child run must emit canonical run_started through real StartRun pipeline.');
        $runStartedMessages = PromptContractTestSupport::messagesFromRunStartedPayload($runStarted->payload);
        PromptContractTestSupport::assertCanonicalMatchesRunStartedMessages($canonical, $runStartedMessages);
        $this->assertSame(
            PromptContractTestSupport::messageText($canonical[0]),
            PromptContractTestSupport::systemPromptFromRunStartedPayload($runStarted->payload),
        );

        $keys = PromptContractTestSupport::roleSourceKeys(PromptContractTestSupport::summarizeMessages($canonical));
        $this->assertSame(
            ['system:', 'user-context:agents_context', 'user-context:agent_child_contract', 'user-context:scratch_directory', 'user:'],
            $keys,
            'Reviewed child layout: system, agents_context user-context, contract, scratch directory, task user.',
        );
        // The child shares its parent's scratch directory.
        $parentScratch = self::getContainer()->get(HatfieldSessionStore::class)->resolveScratchDirectory($parentRunId);
        $this->assertStringContainsString($parentScratch, PromptContractTestSupport::messageText($canonical[3]));
        (new Filesystem())->remove($parentScratch);

        $systemText = PromptContractTestSupport::messageText($canonical[0]);
        $this->assertStringNotContainsString($marker, $systemText, 'AGENTS.md body must not live in child system text.');
        $this->assertStringContainsString($marker, PromptContractTestSupport::messageText($canonical[1]));

        $contractText = PromptContractTestSupport::messageText($canonical[2]);
        $this->assertStringNotContainsString('Allowed tools:', $contractText);

        $provider = PromptContractTestSupport::providerVisibleSummaries($canonical);
        $this->assertCount(5, $provider);
        $this->assertSame('system', $provider[0]['role']);
        $this->assertSame('user', $provider[1]['role']);
        $this->assertStringStartsWith('[user-context] ', $provider[1]['text']);
        $this->assertStringContainsString($agentsContext, $provider[1]['text']);
        $this->assertStringStartsWith('[user-context] ', $provider[2]['text']);
        $this->assertStringStartsWith('[user-context] <scratch_directory>', $provider[3]['text']);
        $this->assertSame('user', $provider[4]['role']);
    }

    public function testCodeModeChildWithoutToolListKeepsReplaceAsScriptFunction(): void
    {
        $container = self::getContainer();
        $registry = $container->get(ToolRegistryInterface::class);
        // Make code_mode visible in the shared registry; restored below.
        (new ToolFilterRuntimeConfig(new CodeModeConfig(true)))->applyToRegistry($registry);
        try {
            $this->assertCodeModeChildKeepsReplace($container, $registry);
        } finally {
            $container->get(ToolFilterRuntimeConfig::class)->applyToRegistry($registry);
        }
    }

    public function testChildSystemTextOmitsSynthesizedDynamicMcpDescriptionButProviderSchemaKeepsTool(): void
    {
        $parentState = new RunState(
            runId: 'parent-mcp',
            status: RunStatus::Running,
            version: 1,
            turnNo: 0,
            lastSeq: 0,
            isStreaming: false,
            pendingToolCalls: [],
            errorMessage: null,
            messages: [],
            activeStepId: 'p',
            model: 'test-model',
        );

        $registry = new ToolRegistry();
        $registry->registerTool(
            name: 'read',
            description: 'Read files',
            parametersJsonSchema: ['type' => 'object'],
            handler: $this->dummyHandler(),
            promptLine: 'read path — explicit prompt line',
        );
        $mcpDescription = 'SYNTHESIZED_MCP_DESCRIPTION_SHOULD_NOT_APPEAR_IN_SYSTEM';
        $registry->addDynamicTool(
            name: 'browser__search',
            description: $mcpDescription,
            parametersJsonSchema: ['type' => 'object', 'properties' => ['query' => ['type' => 'string']]],
            handler: $this->dummyHandler(),
        );
        $registry->registerTool(
            name: 'parent_only',
            description: 'PARENT_ONLY_TOOL_DESCRIPTION',
            parametersJsonSchema: ['type' => 'object'],
            handler: $this->dummyHandler(),
            promptLine: 'parent_only — parent only',
        );

        $eventStore = new InMemoryEventStore();
        $pipelineRunner = PipelineCapturingAgentRunner::create($eventStore);

        $service = $this->buildSubagentService(
            parentState: $parentState,
            eventStore: $eventStore,
            agentRunner: $pipelineRunner,
            catalog: new AgentDefinitionCatalog([
                new AgentDefinitionDTO(
                    name: 'gf05-mcp',
                    description: 'mcp child',
                    tools: ['read', 'browser__search'],
                    instructions: 'Child with MCP tool.',
                ),
            ]),
            registry: $registry,
            prepare: new ExecuteToolCall(
                'parent-mcp',
                1,
                'parent-mcp-call-step',
                1,
                hash('sha256', 'parent-mcp-call'),
                'parent-mcp-call',
                'subagent',
                [
                    'agent' => 'gf05-mcp',
                    'task' => 'Use MCP tool',
                ],
                0,
                parentModel: 'test-model',
            ));

        self::getContainer()->get(StackToolExecutionContextAccessor::class)->with(new ToolContext(
            runId: 'parent-mcp',
            turnNo: 1,
            toolCallId: 'parent-mcp-call',
            toolName: 'subagent',
            cancellationToken: new NullCancellationToken(),
            timeoutSeconds: 120,
            orderIndex: 0,
            parentModel: 'test-model',
            launchContext: new ToolLaunchContextDTO(
                producingRunId: 'parent-mcp',
                producingTurnNo: 1,
                producingModel: 'test-model',
                agentsContext: '',
            ),
        ), static fn () => $service->execute('parent-mcp', 'gf05-mcp', 'Use MCP tool'));

        $systemText = PromptContractTestSupport::messageText($pipelineRunner->lastStartInput->messages[0]);
        $this->assertStringContainsString('<tool name="read">', $systemText);
        $this->assertStringNotContainsString($mcpDescription, $systemText);
        $this->assertStringNotContainsString('browser__search: '.$mcpDescription, $systemText);
        $this->assertStringNotContainsString('PARENT_ONLY_TOOL_DESCRIPTION', $systemText);

        $childRunId = $pipelineRunner->lastStartInput->runId;
        $this->assertNotNull($childRunId);

        $resolver = new SubagentToolSetResolver(
            $this->innerToolboxResolver($registry, ['read', 'browser__search', 'parent_only']),
            new RunStartedMetadataReader($eventStore, AttributeSerializerValidatorTestFactory::denormalizer()),
            $registry,
        );
        $capture = ProviderBoundaryCaptureSupport::create(
            $this->toolboxFromRegistry($registry),
            $resolver,
        );
        $capture->captureForRun($childRunId, $pipelineRunner->lastStartInput->messages);

        $schemas = $capture->capturedProviderToolSchemas();
        $names = array_column($schemas, 'name');
        $this->assertContains('browser__search', $names);
        $this->assertNotContains('parent_only', $names);
        $byName = [];
        foreach ($schemas as $schema) {
            $byName[$schema['name']] = $schema['description'];
        }
        $this->assertSame($mcpDescription, $byName['browser__search'] ?? null);
    }

    public function testOrdinaryChildOmitsAgentsDefinitionsContext(): void
    {
        $parentState = new RunState(
            runId: 'parent-no-agents-def',
            status: RunStatus::Running,
            version: 1,
            turnNo: 0,
            lastSeq: 0,
            isStreaming: false,
            pendingToolCalls: [],
            errorMessage: null,
            messages: [
                new AgentMessage(
                    role: 'user-context',
                    content: [['type' => 'text', 'text' => '<agents_instructions><available_agents></available_agents></agents_instructions>']],
                    metadata: ['source' => 'agents_definitions_context'],
                ),
            ],
            activeStepId: 'p',
            model: 'test-model',
        );

        $eventStore = new InMemoryEventStore();
        $pipelineRunner = PipelineCapturingAgentRunner::create($eventStore);
        $service = $this->buildSubagentService(
            parentState: $parentState,
            eventStore: $eventStore,
            agentRunner: $pipelineRunner,
            catalog: new AgentDefinitionCatalog([
                new AgentDefinitionDTO(
                    name: 'gf05-worker',
                    description: 'worker',
                    tools: ['read'],
                    instructions: 'Worker.',
                ),
            ]),
            prepare: new ExecuteToolCall(
                'parent-no-agents-def',
                1,
                'parent-no-agents-call-step',
                1,
                hash('sha256', 'parent-no-agents-call'),
                'parent-no-agents-call',
                'subagent',
                [
                    'agent' => 'gf05-worker',
                    'task' => 'Task',
                ],
                0,
                parentModel: 'test-model',
            ));

        self::getContainer()->get(StackToolExecutionContextAccessor::class)->with(new ToolContext(
            runId: 'parent-no-agents-def',
            turnNo: 1,
            toolCallId: 'parent-no-agents-call',
            toolName: 'subagent',
            cancellationToken: new NullCancellationToken(),
            timeoutSeconds: 120,
            orderIndex: 0,
            parentModel: 'test-model',
            launchContext: new ToolLaunchContextDTO(
                producingRunId: 'parent-no-agents-def',
                producingTurnNo: 1,
                producingModel: 'test-model',
                agentsContext: '',
            ),
        ), static fn () => $service->execute('parent-no-agents-def', 'gf05-worker', 'Task'));

        foreach ($pipelineRunner->lastStartInput->messages as $message) {
            $this->assertNotSame(
                'agents_definitions_context',
                $message->metadata['source'] ?? null,
                'Ordinary subagents must not receive available-agent definitions context.',
            );
        }
    }

    private function assertCodeModeChildKeepsReplace(ContainerInterface $container, ToolRegistryInterface $registry): void
    {
        $parentRunId = 'parent-code-mode-child';
        $parentState = new RunState(
            runId: $parentRunId, status: RunStatus::Running, version: 1, turnNo: 0, lastSeq: 0, isStreaming: false,
            pendingToolCalls: [], errorMessage: null,
            messages: [new AgentMessage(role: 'system', content: [['type' => 'text', 'text' => 'parent-system']])],
            activeStepId: 'parent-step', model: 'test-model',
        );
        $eventStore = new InMemoryEventStore();
        $pipelineRunner = PipelineCapturingAgentRunner::create($eventStore);
        $service = $this->buildSubagentService(
            parentState: $parentState,
            eventStore: $eventStore,
            agentRunner: $pipelineRunner,
            catalog: new AgentDefinitionCatalog([
                new AgentDefinitionDTO(name: 'code-mode-worker', description: 'Worker', tools: null, instructions: 'Work.'),
            ]),
            prepare: new ExecuteToolCall($parentRunId, 1, 'code-mode-child-step', 1, hash('sha256', 'code-mode-child'), 'code-mode-child', 'subagent',
                ['agent' => 'code-mode-worker', 'task' => 'Edit a file'], 0, parentModel: 'test-model'),
        );
        $accessor = $container->get(StackToolExecutionContextAccessor::class);
        $accessor->with(new ToolContext(
            runId: $parentRunId, turnNo: 1, toolCallId: 'code-mode-child', toolName: 'subagent',
            cancellationToken: new NullCancellationToken(), timeoutSeconds: 120, orderIndex: 0, parentModel: 'test-model',
            launchContext: new ToolLaunchContextDTO(producingRunId: $parentRunId, producingTurnNo: 1, producingModel: 'test-model', agentsContext: ''),
        ), static fn () => $service->execute($parentRunId, 'code-mode-worker', 'Edit a file'));

        // The child's runtime context declares replace().
        $childRunId = $pipelineRunner->lastStartInput?->runId ?? '';
        $runtime = array_values(array_filter($pipelineRunner->lastStartInput->messages ?? [], static fn (AgentMessage $message): bool => 'code_mode_runtime' === ($message->metadata['source'] ?? null)));
        $this->assertCount(1, $runtime);
        $this->assertStringContainsString('function replace(string $path, string $old, string $new)', PromptContractTestSupport::messageText($runtime[0]));

        // A child with every tool has bash, so its prologue lists what `hatfield tools` reaches, just before its scratch directory.
        $messages = $pipelineRunner->lastStartInput->messages ?? [];
        $this->assertSame('hatfield_tools', $messages[\count($messages) - 3]->metadata['source'] ?? null);
        $this->assertStringContainsString('hatfield tools bg_status --action', PromptContractTestSupport::messageText($messages[\count($messages) - 3]));

        // Its tool set keeps replace executable without a provider schema, so the
        // admission reply (the allowlisted, non-direct definitions) defines it in the script.
        $resolver = new McpDiscoveryToolSetResolver(new SubagentToolSetResolver(
            $container->get(CodingAgentToolSetResolver::class),
            new RunStartedMetadataReader($eventStore, AttributeSerializerValidatorTestFactory::denormalizer()),
            $registry,
        ), $registry);
        $child = $resolver->resolve('registered', 1, $childRunId);
        $this->assertNotContains('replace', $child->toolNames);
        $this->assertContains('replace', $child->allowListNames);
        $admitted = $registry->runtimeDefinitions(array_values(array_filter($child->allowListNames, static fn (string $name): bool => !CodeModeUnsupportedTools::isDirect($name))));
        $this->assertArrayHasKey('replace', $admitted);
        $this->assertArrayHasKey('replace_all', $admitted);

        // The nested call a replace() function sends runs for the child.
        $file = $this->isolatedCwd().'/child-edit.txt';
        file_put_contents($file, "alpha\nbeta\n");
        $result = $accessor->with(new ToolContext(
            runId: $childRunId, turnNo: 1, toolCallId: 'child-replace', toolName: 'replace',
            cancellationToken: new NullCancellationToken(), timeoutSeconds: 30, orderIndex: 0, parentModel: 'test-model',
        ), static fn () => $container->get(ToolboxInterface::class)->execute(new ToolCall('child-replace', 'replace', ['path' => $file, 'old' => 'beta', 'new' => 'gamma'])));
        $this->assertSame("alpha\ngamma\n", file_get_contents($file), json_encode($result->getResult()) ?: '');
    }

    private function buildSubagentService(
        RunState $parentState,
        EventStoreInterface $eventStore,
        PipelineCapturingAgentRunner $agentRunner,
        AgentDefinitionCatalog $catalog,
        ?ToolRegistryInterface $registry = null,
        ?ExecuteToolCall $prepare = null,
    ): SubagentExecutionService {
        $registry ??= self::getContainer()->get(ToolRegistryInterface::class);
        $policy = new AgentToolPolicyResolver($registry, $this->emptyMcpToolsResolver(), new AgentsConfig());

        return Support\SubagentExecutionServiceFactory::build([
            'catalog' => $catalog,
            'policyResolver' => $policy,
            'promptBuilder' => new AgentPromptBuilder(self::getContainer()->get(SystemPromptBuilder::class)),
            'skillsContextBuilder' => self::getContainer()->get(SkillsContextBuilder::class),
            'artifactRegistry' => self::getContainer()->get(AgentArtifactRegistry::class),
            'agentRunner' => $agentRunner,
            'runStateRebuilder' => $this->rebuildParentState($parentState),
            'eventStore' => $eventStore,
            'metadataReader' => new RunStartedMetadataReader($eventStore, AttributeSerializerValidatorTestFactory::denormalizer()),
            'relationshipReader' => StubRunRelationshipReader::topLevel($parentState->runId),
            'childRunDirectory' => self::getContainer()->get(AgentChildRunDirectory::class),
            'contextAccessor' => self::getContainer()->get(StackToolExecutionContextAccessor::class),
            'logger' => self::getContainer()->get('logger'),
            'agentsConfig' => new AgentsConfig(subagentToolTimeoutSeconds: 2),
            'childProgressSummaryBuilder' => new SubagentChildProgressSummaryBuilder(),
            'appConfig' => self::getContainer()->get(AppConfig::class),
            'modelResolver' => self::getContainer()->get(ModelResolver::class),
            'mcpContext' => self::getContainer()->get(McpContextBuilder::class),
            'hatfieldToolsContext' => self::getContainer()->get(HatfieldToolsContextBuilder::class),
            'scratch' => self::getContainer()->get(SessionScratchDirectory::class),
            'batchRepository' => self::getContainer()->get(DeferredSubagentBatchRepository::class),
            'lifecycleListener' => self::getContainer()->get(SubagentChildRunBatchLifecycleListener::class),
            'childExtensionSelection' => self::getContainer()->get(ChildExtensionSelectionService::class),
            'toolRegistry' => self::getContainer()->get(ToolRegistryInterface::class),
        ], $prepare);
    }

    private function rebuildParentState(RunState $parentState): RunStateRebuilderInterface
    {
        $rebuilder = $this->createStub(RunStateRebuilderInterface::class);
        $rebuilder->method('rebuildIfStale')->willReturn(
            RunStateReplayResult::rebuilt($parentState),
        );

        return $rebuilder;
    }

    private function emptyMcpToolsResolver(): AgentMcpToolsResolver
    {
        $catalogStore = $this->createStub(McpToolCatalogStoreInterface::class);
        $catalogStore->method('read')->willReturn(null);

        return new AgentMcpToolsResolver($catalogStore, TestMcpConfigLoaderFactory::loaderForServers([]));
    }

    private function dummyHandler(): object
    {
        return new class {
            public function __invoke(array $arguments): string
            {
                return 'ok';
            }
        };
    }

    /**
     * @param list<string> $toolNames
     */
    private function innerToolboxResolver(ToolRegistry $registry, array $toolNames): ToolSetResolverInterface
    {
        return new class($registry, $toolNames) implements ToolSetResolverInterface {
            public function __construct(private ToolRegistry $registry, private array $toolNames)
            {
            }

            public function resolve(string $toolsRef, ?int $turnNo = null, ?string $runId = null): ActiveToolSet
            {
                unset($toolsRef, $turnNo, $runId);

                return new ActiveToolSet(toolNames: $this->toolNames);
            }
        };
    }

    private function toolboxFromRegistry(ToolRegistry $registry): ToolboxInterface
    {
        return new class($registry) implements ToolboxInterface {
            public function __construct(private ToolRegistry $registry)
            {
            }

            public function getTools(): array
            {
                $tools = [];
                foreach ($this->registry->activeToolDefinitions() as $definition) {
                    $tools[] = new Tool(
                        reference: new ExecutionReference(self::class),
                        name: $definition->name,
                        description: $definition->description,
                        parameters: $definition->parametersJsonSchema,
                    );
                }

                return $tools;
            }

            public function execute(ToolCall $toolCall): ToolResult
            {
                throw new \LogicException('not used');
            }
        };
    }
}
