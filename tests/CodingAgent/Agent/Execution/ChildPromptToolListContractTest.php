<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Agent\Execution;

use Ineersa\AgentCore\Application\DTO\RunStateReplayResult;
use Ineersa\AgentCore\Application\Tool\StackToolExecutionContextAccessor;
use Ineersa\AgentCore\Application\Tool\ToolContext;
use Ineersa\AgentCore\Contract\Hook\NullCancellationToken;
use Ineersa\AgentCore\Contract\Replay\RunStateRebuilderInterface;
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
use Ineersa\CodingAgent\Agent\Execution\SubagentToolSetResolver;
use Ineersa\CodingAgent\Config\AgentsConfig;
use Ineersa\CodingAgent\Config\AppConfig;
use Ineersa\CodingAgent\Config\ModelResolver;
use Ineersa\CodingAgent\Entity\DeferredSubagentBatchRepository;
use Ineersa\CodingAgent\Mcp\Catalog\McpServerCatalogEntryDTO;
use Ineersa\CodingAgent\Mcp\Catalog\McpServerCatalogStatusEnum;
use Ineersa\CodingAgent\Mcp\Catalog\McpToolCatalogDTO;
use Ineersa\CodingAgent\Mcp\Catalog\McpToolCatalogStoreInterface;
use Ineersa\CodingAgent\Mcp\Catalog\McpToolDefinitionDTO;
use Ineersa\CodingAgent\Mcp\Config\McpServerAvailabilityEnum;
use Ineersa\CodingAgent\Mcp\Config\McpServerDefinitionDTO;
use Ineersa\CodingAgent\Mcp\Context\McpContextBuilder;
use Ineersa\CodingAgent\Mcp\Tool\McpDiscoveryService;
use Ineersa\CodingAgent\Mcp\Tool\McpToolRegistrar;
use Ineersa\CodingAgent\Session\SessionScratchDirectory;
use Ineersa\CodingAgent\Skills\SkillsContextBuilder;
use Ineersa\CodingAgent\SystemPrompt\SystemPromptBuilder;
use Ineersa\CodingAgent\Tests\Agent\Execution\Support\PipelineCapturingAgentRunner;
use Ineersa\CodingAgent\Tests\Agent\Execution\Support\PromptContractTestSupport;
use Ineersa\CodingAgent\Tests\Agent\Execution\Support\SubagentExecutionServiceFactory;
use Ineersa\CodingAgent\Tests\Support\Mcp\TestMcpConfigLoaderFactory;
use Ineersa\CodingAgent\Tests\Support\StubRunRelationshipReader;
use Ineersa\CodingAgent\Tests\TestCase\PerMethodIsolatedKernelTestCase;
use Ineersa\CodingAgent\Tool\Cli\HatfieldToolsContextBuilder;
use Ineersa\CodingAgent\Tool\CodingAgentToolSetResolver;
use Ineersa\CodingAgent\Tool\ToolFilterRuntimeConfig;
use Ineersa\CodingAgent\Tool\ToolRegistryInterface;
use Ineersa\CodingAgent\Tool\ToolSurfaceModeEnum;
use Ineersa\CodingAgent\Tool\ToolSurfaceToolSetResolver;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A child's system prompt carries the guidelines of exactly the tools its
 * requests declare: those resolve() returns for the child once its run_started
 * exists.
 *
 * Extends {@see PerMethodIsolatedKernelTestCase} because it registers a fixture
 * extension tool in the container's registry.
 */
final class ChildPromptToolListContractTest extends PerMethodIsolatedKernelTestCase
{
    private const string PARENT = 'parent-tool-list';
    private const string EXTENSION_TOOL = 'fixture_extension_tool';

    /**
     * @param list<string> $tools
     * @param list<string> $expectedMcp
     */
    #[DataProvider('surfaces')]
    public function testChildPromptCarriesGuidelinesOfExactlyTheResolvedProviderTools(ToolSurfaceModeEnum $surface, array $tools, array $expectedMcp): void
    {
        $container = self::getContainer();
        $registry = $container->get(ToolRegistryInterface::class);
        // The child's tool list names this tool, but its owner is not among the
        // child's extensions, so the extension filter removes it.
        $registry->registerTool(
            name: self::EXTENSION_TOOL,
            description: 'Fixture extension tool',
            handler: new class {
                public function __invoke(array $arguments): string
                {
                    return 'ok';
                }
            },
            promptLine: '- fixture_extension_tool: FIXTURE_EXTENSION_LINE',
            promptGuidelines: ['FIXTURE_EXTENSION_GUIDE'],
            parametersJsonSchema: ['type' => 'object', 'properties' => []],
            extensionOwnerClass: 'Fixture\\UnselectedExtension',
        );
        $filters = $container->get(ToolFilterRuntimeConfig::class);
        $filters->surface = $surface;
        $filters->applyToRegistry($registry);
        $loader = TestMcpConfigLoaderFactory::loaderForServers([
            'websearch' => new McpServerDefinitionDTO('websearch', url: 'https://example.test/search'),
            'datadog' => new McpServerDefinitionDTO('datadog', url: 'https://example.test/logs', availability: McpServerAvailabilityEnum::Specific),
        ]);
        $store = $container->get(McpToolCatalogStoreInterface::class);
        $store->write(self::PARENT, $this->catalog());
        $registrar = $container->get(McpToolRegistrar::class);
        $registrar->registerUsingCatalogFrom(self::PARENT, self::PARENT);

        $eventStore = new InMemoryEventStore();
        $runner = PipelineCapturingAgentRunner::create($eventStore);
        $metadata = new RunStartedMetadataReader($eventStore, AttributeSerializerValidatorTestFactory::denormalizer());
        $service = SubagentExecutionServiceFactory::build([
            'catalog' => new AgentDefinitionCatalog([new AgentDefinitionDTO(name: 'lister', description: 'Lister', tools: $tools, instructions: 'List.')]),
            'policyResolver' => new AgentToolPolicyResolver($registry, new AgentMcpToolsResolver($store, $loader), new AgentsConfig()),
            'toolFilters' => $filters,
            'promptBuilder' => new AgentPromptBuilder($container->get(SystemPromptBuilder::class)),
            'skillsContextBuilder' => $container->get(SkillsContextBuilder::class),
            'artifactRegistry' => $container->get(AgentArtifactRegistry::class),
            'agentRunner' => $runner,
            'runStateRebuilder' => $this->parentState(),
            'eventStore' => $eventStore,
            'metadataReader' => $metadata,
            'relationshipReader' => StubRunRelationshipReader::topLevel(self::PARENT),
            'childRunDirectory' => $container->get(AgentChildRunDirectory::class),
            'contextAccessor' => $container->get(StackToolExecutionContextAccessor::class),
            'logger' => $container->get('logger'),
            'agentsConfig' => new AgentsConfig(subagentToolTimeoutSeconds: 2),
            'childProgressSummaryBuilder' => new SubagentChildProgressSummaryBuilder(),
            'appConfig' => $container->get(AppConfig::class),
            'modelResolver' => $container->get(ModelResolver::class),
            'mcpContext' => new McpContextBuilder($loader, $container->get('logger'), $filters, $registry),
            'hatfieldToolsContext' => $container->get(HatfieldToolsContextBuilder::class),
            'scratch' => $container->get(SessionScratchDirectory::class),
            'batchRepository' => $container->get(DeferredSubagentBatchRepository::class),
            'lifecycleListener' => $container->get(SubagentChildRunBatchLifecycleListener::class),
            'childExtensionSelection' => $container->get(ChildExtensionSelectionService::class),
            'toolRegistry' => $registry,
        ], new ExecuteToolCall(self::PARENT, 1, 'list-step', 1, hash('sha256', 'list'), 'list-call', 'subagent', ['agent' => 'lister', 'task' => 'List tools'], 0, parentModel: 'test-model'));
        $container->get(StackToolExecutionContextAccessor::class)->with(new ToolContext(
            runId: self::PARENT, turnNo: 1, toolCallId: 'list-call', toolName: 'subagent',
            cancellationToken: new NullCancellationToken(), timeoutSeconds: 120, orderIndex: 0, parentModel: 'test-model',
            launchContext: new ToolLaunchContextDTO(producingRunId: self::PARENT, producingTurnNo: 1, producingModel: 'test-model', agentsContext: ''),
        ), static fn () => $service->execute(self::PARENT, 'lister', 'List tools'));

        $child = $runner->lastStartInput?->runId;
        $this->assertNotNull($child);
        $prompt = PromptContractTestSupport::messageText($runner->lastStartInput->messages[0]);

        // A raw name unknown at launch must not become a grant when the catalog changes.
        $store->write(self::PARENT, $this->catalog(withLateTool: true));
        $registrar->registerUsingCatalogFrom($child, self::PARENT);
        $active = (new ToolSurfaceToolSetResolver(new SubagentToolSetResolver(
            $container->get(CodingAgentToolSetResolver::class),
            $metadata,
            $registry,
        ), $filters))->resolve('registered', 1, $child);
        $provider = $active->toolNames;
        $cli = ToolSurfaceModeEnum::Cli === $surface;
        $ordinary = array_intersect($cli ? ['bash'] : ['bash', 'read'], $tools);
        $this->assertEqualsCanonicalizing([...$ordinary, ...$expectedMcp], $active->allowListNames);
        $this->assertEqualsCanonicalizing($cli ? $ordinary : $active->allowListNames, $provider);

        $discovery = $container->get(McpDiscoveryService::class);
        $matches = $discovery->searchTools($active, $child, 'look')->matches;
        $this->assertEqualsCanonicalizing($expectedMcp, array_column($matches, 'name'));
        foreach (['datadog', 'websearch'] as $server) {
            $selected = \in_array($server.'_lookup', $expectedMcp, true);
            $this->assertSame($cli && $selected, str_contains($prompt, "\n".$server."\n"));
        }
        $this->assertStringNotContainsString('FIXTURE_EXTENSION_GUIDE', $prompt);
        foreach ($registry->activeToolDefinitions() as $tool) {
            if ([] !== $tool->promptGuidelines) {
                $this->assertSame(\in_array($tool->name, $provider, true), str_contains($prompt, '<tool name="'.$tool->name.'">'), $tool->name);
            }
        }
    }

    /** @return iterable<string, array{ToolSurfaceModeEnum, list<string>, list<string>}> */
    public static function surfaces(): iterable
    {
        $tools = ['read', 'bash', self::EXTENSION_TOOL, 'websearch_late', 'mcp:datadog_*'];
        foreach (ToolSurfaceModeEnum::cases() as $surface) {
            yield $surface->value.' specialist' => [$surface, $tools, ['datadog_lookup']];
            yield $surface->value.' mixed' => [$surface, [...$tools, 'mcp:*'], ['datadog_lookup', 'websearch_lookup']];
            yield $surface->value.' reasoning only' => [$surface, [], []];
        }
    }

    private function parentState(): RunStateRebuilderInterface
    {
        $rebuilder = $this->createStub(RunStateRebuilderInterface::class);
        $rebuilder->method('rebuildIfStale')->willReturn(RunStateReplayResult::rebuilt(new RunState(
            runId: self::PARENT, status: RunStatus::Running, version: 1, turnNo: 0, lastSeq: 0, isStreaming: false,
            pendingToolCalls: [], errorMessage: null, messages: [], activeStepId: 'parent-step', model: 'test-model',
        )));

        return $rebuilder;
    }

    private function catalog(bool $withLateTool = false): McpToolCatalogDTO
    {
        $servers = [];
        foreach (['websearch', 'datadog'] as $server) {
            $tools = [new McpToolDefinitionDTO($server.'_lookup', $server, 'lookup', 'Lookup', ['type' => 'object'])];
            if ($withLateTool && 'websearch' === $server) {
                $tools[] = new McpToolDefinitionDTO('websearch_late', $server, 'late', 'Late tool', ['type' => 'object']);
            }
            $servers[$server] = new McpServerCatalogEntryDTO($server, 'http', McpServerCatalogStatusEnum::CONNECTED, tools: $tools);
        }

        return new McpToolCatalogDTO(runId: self::PARENT, servers: $servers);
    }
}
