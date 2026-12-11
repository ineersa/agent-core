<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Runtime\InProcess;

use Ineersa\AgentCore\Application\Handler\CoordinationActionValidator;
use Ineersa\AgentCore\Application\Handler\HookDispatcher;
use Ineersa\AgentCore\Application\Handler\RunLockManager;
use Ineersa\AgentCore\Application\Handler\RunTracer;
use Ineersa\AgentCore\Application\Handler\StepDispatcher;
use Ineersa\AgentCore\Application\Pipeline\RunCommit;
use Ineersa\AgentCore\Application\Pipeline\RunMessageProcessor;
use Ineersa\AgentCore\Application\Pipeline\RunOrchestrator;
use Ineersa\AgentCore\Application\Pipeline\StartRunHandler;
use Ineersa\AgentCore\Contract\AgentRunnerInterface;
use Ineersa\AgentCore\Contract\History\HistoryTailDiscardInterface;
use Ineersa\AgentCore\Contract\Tool\ToolSetResolverInterface;
use Ineersa\AgentCore\Domain\Event\EventFactory;
use Ineersa\AgentCore\Domain\Message\AgentMessage;
use Ineersa\AgentCore\Domain\Message\StartRun;
use Ineersa\AgentCore\Domain\Message\StartRunPayload;
use Ineersa\AgentCore\Domain\Run\RunState;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\AgentCore\Domain\Run\StartRunInput;
use Ineersa\AgentCore\Tests\Support\InMemoryCommandStore;
use Ineersa\AgentCore\Tests\Support\InMemoryEventStore;
use Ineersa\AgentCore\Tests\Support\TestActiveRunContext;
use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\AgentCore\Tests\Support\TestMessageBus;
use Ineersa\AgentCore\Tests\Support\TestSerializerFactory;
use Ineersa\AgentCore\Tests\Support\TestTransitionFinalizerFactory;
use Ineersa\CodingAgent\Agent\Tool\NotifyParentTool;
use Ineersa\CodingAgent\Application\Message\AttachRun;
use Ineersa\CodingAgent\Config\CodeModeConfig;
use Ineersa\CodingAgent\Mcp\Config\McpConfigLoader;
use Ineersa\CodingAgent\Mcp\Context\McpContextBuilder;
use Ineersa\CodingAgent\Mcp\Tool\McpToolHandler;
use Ineersa\CodingAgent\Mcp\Tool\McpToolHandlerFactory;
use Ineersa\CodingAgent\Repository\RunOperationalProjectionRepository;
use Ineersa\CodingAgent\Runtime\Contract\StartRunRequest;
use Ineersa\CodingAgent\Runtime\InProcess\InProcessAgentSessionClient;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Tests\Agent\Execution\Support\PromptContractTestSupport;
use Ineersa\CodingAgent\Tests\Agent\Execution\Support\ProviderBoundaryCaptureSupport;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\CodingAgent\Tests\TestCase\PerMethodIsolatedKernelTestCase;
use Ineersa\CodingAgent\Tool\Cli\HatfieldCliCommand;
use Ineersa\CodingAgent\Tool\ToolFilterRuntimeConfig;
use Ineersa\CodingAgent\Tool\ToolRegistryInterface;
use Ineersa\CodingAgent\Tool\ToolSurfaceModeEnum;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\NullLogger;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Uid\Uuid;

/**
 * GF-05 parent-run regression: freeze parent message order and tool surface.
 *
 * Extends {@see PerMethodIsolatedKernelTestCase} because the test mutates the
 * live container via Container::set(AgentRunnerInterface). That base captures
 * and restores the exact exception-handler stack so ParaTest does not mark
 * these methods risky.
 *
 * @group gf-05-prompt-contract
 */
#[Group('gf-05-prompt-contract')]
final class ParentPromptUserContextRegressionTest extends PerMethodIsolatedKernelTestCase
{
    private ParentRegressionCapturingRunner $pipelineRunner;

    #[DataProvider('parentFilters')]
    public function testConfiguredMcpChannelReachesFirstProviderRequestWithoutACatalog(string $allowed, string $excluded, bool $visible): void
    {
        $container = self::getContainer();
        $bus = new TestMessageBus();
        $container->set('agent.command.bus', $bus);
        $filters = new ToolFilterRuntimeConfig(new CodeModeConfig(true));
        $container->set(ToolFilterRuntimeConfig::class, $filters);
        $registry = $container->get(ToolRegistryInterface::class);
        foreach (['fixture', 'specialist'] as $server) {
            if (str_contains($allowed.','.$excluded, $server.'_read')) {
                $registry->addDynamicTool(name: $server.'_read', description: 'Read fixture', parametersJsonSchema: ['type' => 'object', 'properties' => []], handler: $container->get(McpToolHandlerFactory::class)->create($server, 'read'));
            }
        }
        $filters->applyFromCli($allowed, $excluded, $registry);
        TestDirectoryIsolation::createHatfieldTree($this->isolatedCwd());
        $path = $this->isolatedCwd().'/.hatfield/mcp.json';
        $this->assertSame($this->isolatedCwd().'/.hatfield', realpath(\dirname($path)));
        $this->assertFalse(is_link($path));
        file_put_contents($path, json_encode(['mcpServers' => [
            'fixture' => ['command' => 'not-launched', 'discovery' => 'codemode', 'description' => 'Fixture capability'],
            'specialist' => ['command' => 'not-launched', 'discovery' => 'codemode', 'availability' => 'specific', 'description' => 'Private capability'],
        ]], \JSON_THROW_ON_ERROR));
        $container->set(McpContextBuilder::class, new McpContextBuilder($container->get(McpConfigLoader::class), new CodeModeConfig(true), new NullLogger(), $filters, $container->get(ToolRegistryInterface::class)));
        $run = $container->get(HatfieldSessionStore::class)->createSession('configured MCP');
        $container->get(InProcessAgentSessionClient::class)->start(new StartRunRequest('Use the fixture', $run));
        $canonical = $this->pipelineRunner->lastStartInput->messages;
        $hasContext = static fn (array $messages): bool => [] !== array_filter($messages, static fn (AgentMessage $message): bool => 'mcp_servers' === ($message->metadata['source'] ?? null));
        $this->assertSame($visible, $hasContext($canonical));
        $this->assertStringNotContainsString('Private capability', json_encode($canonical, \JSON_THROW_ON_ERROR));
        $container->get(InProcessAgentSessionClient::class)->attach($run);
        $attachments = array_values(array_filter($bus->messages, static fn (object $message): bool => $message instanceof AttachRun));
        $this->assertCount(1, $attachments);
        $this->assertSame($visible, $hasContext($attachments[0]->messages));
        if (!$visible) {
            $this->assertStringNotContainsString('Fixture capability', json_encode($canonical, \JSON_THROW_ON_ERROR));

            return;
        }
        // MCP context, then the code mode functions when the tool set has any, then the
        // hatfield tools when it has bash, then the scratch directory and the user message.
        $this->assertSame('scratch_directory', $canonical[\count($canonical) - 2]->metadata['source']);
        $withBash = '' === $allowed && 'bash' !== $excluded;
        $this->assertSame($withBash, 'hatfield_tools' === $canonical[\count($canonical) - 3]->metadata['source']);
        $offset = $withBash ? 4 : 3;
        $withFunctions = 'code_mode_runtime' === $canonical[\count($canonical) - $offset]->metadata['source'];
        $this->assertSame('' === $allowed && 'code_mode' !== $excluded, $withFunctions);
        if ($withFunctions) {
            $this->assertStringContainsString('function read(string $path', PromptContractTestSupport::messageText($canonical[\count($canonical) - $offset]));
            ++$offset;
        }
        $context = $canonical[\count($canonical) - $offset];
        $this->assertSame('mcp_servers', $context->metadata['source']);
        $this->assertSame('user-context', $context->role);
        $this->assertSame('user', $canonical[array_key_last($canonical)]->role);
        $this->assertStringContainsString('fixture: Fixture capability', PromptContractTestSupport::messageText($context));
        $this->assertStringNotContainsString('Fixture capability', PromptContractTestSupport::messageText($canonical[0]));
        $capture = ProviderBoundaryCaptureSupport::create($container->get(ToolboxInterface::class));
        $capture->captureForRun($run, $canonical);
        $provider = $capture->capturedProviderMessages();
        $this->assertStringContainsString('Fixture capability', $provider[\count($provider) - $offset]['text']);
        $started = PromptContractTestSupport::findRunStartedEvent($this->pipelineRunner->eventStore, $run);
        $this->assertNotNull($started);
        PromptContractTestSupport::assertCanonicalMatchesRunStartedMessages($canonical, PromptContractTestSupport::messagesFromRunStartedPayload($started->payload));

        // A later attach must rebuild from current filters, not keep the launch grant.
        $filters->applyFromCli('read,code_mode', '', $registry);
        $container->get(InProcessAgentSessionClient::class)->attach($run);
        $attachments = array_values(array_filter($bus->messages, static fn (object $message): bool => $message instanceof AttachRun));
        $this->assertCount(2, $attachments);
        $this->assertFalse($hasContext($attachments[1]->messages));
    }

    /** The CLI's guideline is the same text in every `cli` run, its tool listing follows the tool set, and ACP's `direct` runs get neither. */
    public function testCliRunsShareOneGuidelineAndDirectRunsHaveNoCliPrompting(): void
    {
        $container = self::getContainer();
        $filters = $container->get(ToolFilterRuntimeConfig::class);
        $registry = $container->get(ToolRegistryInterface::class);
        $start = function (string $task) use ($container): array {
            $run = $container->get(HatfieldSessionStore::class)->createSession($task);
            $container->get(InProcessAgentSessionClient::class)->start(new StartRunRequest($task, $run));
            $messages = $this->pipelineRunner->lastStartInput->messages;
            $system = PromptContractTestSupport::messageText($messages[0]);
            $tools = array_values(array_filter($messages, static fn (AgentMessage $message): bool => 'hatfield_tools' === ($message->metadata['source'] ?? null)));

            return [1 === preg_match('~<tool name="bash">.*?</tool>~s', $system, $match) ? $match[0] : '', [] === $tools ? '' : PromptContractTestSupport::messageText($tools[0])];
        };

        [$guideline, $tools] = $start('every tool');
        foreach (HatfieldCliCommand::PROMPT_GUIDELINES as $line) {
            $this->assertStringContainsString($line, $guideline);
        }
        $this->assertStringContainsString('hatfield tools bg_status --action', $tools);

        $filters->applyFromCli('', 'bg_status', $registry);
        [$narrowGuideline, $narrowTools] = $start('fewer tools');
        $this->assertSame($guideline, $narrowGuideline);
        $this->assertStringNotContainsString('bg_status', $narrowTools);
        $this->assertStringContainsString('hatfield tools hatfield_docs', $narrowTools);

        $filters->applyFromCli('', '', $registry);
        $filters->surface = ToolSurfaceModeEnum::Direct;
        [$directGuideline, $directTools] = $start('acp');
        $this->assertStringNotContainsString('hatfield', $directGuideline);
        $this->assertSame('', $directTools);
        $this->assertStringNotContainsString('hatfield mcp', json_encode($this->pipelineRunner->lastStartInput->messages, \JSON_THROW_ON_ERROR));
    }

    public static function parentFilters(): iterable
    {
        yield 'unrestricted' => ['', '', true];
        yield 'native only' => ['read,code_mode', '', false];
        // Bash runs `hatfield mcp`, which reaches every server.
        yield 'code mode excluded' => ['', 'code_mode', true];
        yield 'code mode not allowlisted' => ['read', '', false];
        yield 'unrelated exclusion' => ['', 'bash', true];
        yield 'permitted MCP allowlist' => ['code_mode,fixture_read', '', true];
        yield 'MCP denylist' => ['', 'fixture_read', false];
        yield 'MCP exclusion wins' => ['code_mode,fixture_read', 'fixture_read', false];
        yield 'parent cannot grant specific server' => ['code_mode,specialist_read', '', false];
    }

    public function testParentPromptCarriesGuidelinesOfExactlyTheResolvedProviderToolsExceptMcp(): void
    {
        $container = self::getContainer();
        $bus = new TestMessageBus();
        $container->set('agent.command.bus', $bus);
        $run = $container->get(HatfieldSessionStore::class)->createSession('tool list');
        $client = $container->get(InProcessAgentSessionClient::class);
        $client->start(new StartRunRequest('tool list', $run));
        $started = PromptContractTestSupport::messageText($this->pipelineRunner->lastStartInput->messages[0]);
        $client->attach($run);
        $attachments = array_values(array_filter($bus->messages, static fn (object $message): bool => $message instanceof AttachRun));
        $this->assertCount(1, $attachments);
        $attached = PromptContractTestSupport::messageText($attachments[0]->messages[0]);

        // The set the run's requests declare, once the run exists. This runner
        // does not project, so record the run's state as the projection would.
        $container->get(RunOperationalProjectionRepository::class)->replace(new RunState($run, RunStatus::Running));
        $registry = $container->get(ToolRegistryInterface::class);
        $provider = array_values(array_filter(
            $container->get(ToolSetResolverInterface::class)->resolve('registered', null, $run)->toolNames,
            static fn (string $name): bool => !$registry->toolDefinition($name)?->handler instanceof McpToolHandler,
        ));
        $this->assertNotContains(NotifyParentTool::NAME, $provider);
        foreach (['new session' => $started, 'attached session' => $attached] as $case => $prompt) {
            foreach ($registry->activeToolDefinitions() as $tool) {
                if ([] !== $tool->promptGuidelines) {
                    $this->assertSame(\in_array($tool->name, $provider, true), str_contains($prompt, '<tool name="'.$tool->name.'">'), \sprintf('%s: %s', $case, $tool->name));
                }
            }
        }
    }

    public function testParentStartRunPreservesMessageOrderAndProviderRepresentation(): void
    {
        $sessionId = self::getContainer()->get(HatfieldSessionStore::class)->createSession('parent user task');
        self::getContainer()->get(InProcessAgentSessionClient::class)->start(new StartRunRequest(
            prompt: 'parent user task',
            runId: $sessionId,
        ));

        $this->assertNotNull($this->pipelineRunner->lastStartInput);
        $canonical = $this->pipelineRunner->lastStartInput->messages;
        $this->assertNotEmpty($canonical);
        $this->assertSame('system', $canonical[0]->role);

        $runStarted = PromptContractTestSupport::findRunStartedEvent($this->pipelineRunner->eventStore, $sessionId);
        $this->assertNotNull($runStarted);
        PromptContractTestSupport::assertCanonicalMatchesRunStartedMessages(
            $canonical,
            PromptContractTestSupport::messagesFromRunStartedPayload($runStarted->payload),
        );

        $keys = PromptContractTestSupport::roleSourceKeys(PromptContractTestSupport::summarizeMessages($canonical));
        $this->assertSame(
            ['system:', 'user-context:skills_context', 'user-context:agents_definitions_context', 'user-context:code_mode_runtime', 'user-context:hatfield_tools', 'user-context:scratch_directory', 'user:'],
            $keys,
            'Frozen parent order without bare AGENTS.md: system → skills_context → agents_definitions_context → code_mode_runtime → hatfield_tools → scratch_directory → user.',
        );
        $this->assertStringContainsString(self::getContainer()->get(HatfieldSessionStore::class)->resolveScratchDirectory($sessionId), PromptContractTestSupport::messageText($canonical[5]));

        $skillsText = PromptContractTestSupport::messageText($canonical[1]);
        $this->assertStringContainsString('gf05-test-skill', $skillsText);
        $agentsDefText = PromptContractTestSupport::messageText($canonical[2]);
        $this->assertStringContainsString('gf05-test-agent', $agentsDefText);

        $capture = ProviderBoundaryCaptureSupport::create(self::getContainer()->get(ToolboxInterface::class));
        $capture->captureForRun($sessionId, $canonical);
        $providerMessages = $capture->capturedProviderMessages();
        $this->assertNotEmpty($providerMessages);
        $this->assertSame('system', $providerMessages[0]['role']);
        $this->assertSame('user', $providerMessages[array_key_last($providerMessages)]['role']);
        $this->assertStringContainsString('gf05-test-skill', $providerMessages[1]['text']);
        $this->assertStringContainsString('gf05-test-agent', $providerMessages[2]['text']);

        $registry = self::getContainer()->get(ToolRegistryInterface::class);
        $active = $registry->activeToolNames();
        $this->assertNotEmpty($active);
        $providerTools = $capture->capturedProviderToolSchemas();
        $this->assertNotEmpty($providerTools);
    }

    public function testParentStartInjectsBareRootAgentsMdIntoEffectiveContext(): void
    {
        $sentinel = 'GF05_BARE_ROOT_AGENTS_SENTINEL_'.bin2hex(random_bytes(4));
        file_put_contents($this->isolatedCwd().'/AGENTS.md', $sentinel."\n");

        $sessionId = self::getContainer()->get(HatfieldSessionStore::class)->createSession('parent user task');
        self::getContainer()->get(InProcessAgentSessionClient::class)->start(new StartRunRequest(
            prompt: 'parent user task',
            runId: $sessionId,
        ));

        $canonical = $this->pipelineRunner->lastStartInput?->messages ?? [];
        $this->assertNotEmpty($canonical);

        $runStarted = PromptContractTestSupport::findRunStartedEvent($this->pipelineRunner->eventStore, $sessionId);
        $this->assertNotNull($runStarted);
        $runStartedMessages = PromptContractTestSupport::messagesFromRunStartedPayload($runStarted->payload);
        PromptContractTestSupport::assertCanonicalMatchesRunStartedMessages($canonical, $runStartedMessages);

        PromptContractTestSupport::assertSentinelCountInAgentsContext($canonical, $sentinel, 1);
        PromptContractTestSupport::assertSentinelCountInAgentsContext($runStartedMessages, $sentinel, 1);

        $keys = PromptContractTestSupport::roleSourceKeys(PromptContractTestSupport::summarizeMessages($canonical));
        $this->assertSame(
            ['system:', 'user-context:agents_context', 'user-context:skills_context', 'user-context:agents_definitions_context', 'user-context:code_mode_runtime', 'user-context:hatfield_tools', 'user-context:scratch_directory', 'user:'],
            $keys,
            'Parent with bare AGENTS.md: system → agents_context → skills_context → agents_definitions_context → code_mode_runtime → hatfield_tools → scratch_directory → user.',
        );

        $capture = ProviderBoundaryCaptureSupport::create(self::getContainer()->get(ToolboxInterface::class));
        $capture->captureForRun($sessionId, $canonical);
        PromptContractTestSupport::assertProviderUserMessagesContainSentinelOnce($capture->capturedProviderMessages(), $sentinel);
    }

    /**
     * OS temp (not project var/tmp): AgentsContextDiscovery walks ancestors to
     * filesystem root. A project-tree cwd would always inject monorepo AGENTS.md
     * and break the "without bare AGENTS.md" freeze contract.
     */
    protected function createIsolatedWorkingDirectory(): string
    {
        return TestDirectoryIsolation::createOsTempDir('hatfield-test', 0o750);
    }

    protected function afterKernelBoot(): void
    {
        $this->provisionDeterministicParentContextResources($this->isolatedCwd());
        $this->pipelineRunner = ParentRegressionCapturingRunner::create($this->createStub(HistoryTailDiscardInterface::class));
        self::getContainer()->set(AgentRunnerInterface::class, $this->pipelineRunner);
    }

    private function provisionDeterministicParentContextResources(string $cwd): void
    {
        $skillDir = $cwd.'/.agents/skills/gf05-test-skill';
        mkdir($skillDir, 0777, true);
        file_put_contents(
            $skillDir.'/SKILL.md',
            "---\nname: gf05-test-skill\ndescription: GF05 deterministic parent skills_context\n---\n\nGF05 skill body for parent freeze.\n",
        );

        file_put_contents(
            $cwd.'/.agents/gf05-test-agent.md',
            "---\nname: gf05-test-agent\ndescription: GF05 deterministic agents_definitions_context\ntools: read\n---\n\nGF05 agent body.\n",
        );
    }
}

/**
 * @internal
 */
final class ParentRegressionCapturingRunner implements AgentRunnerInterface
{
    public ?StartRunInput $lastStartInput = null;

    public function __construct(
        private readonly RunOrchestrator $orchestrator,
        public readonly InMemoryEventStore $eventStore,
        private readonly TestActiveRunContext $activeRunContext,
    ) {
    }

    public static function create(HistoryTailDiscardInterface $historyTailDiscard): self
    {
        $activeRunContext = new TestActiveRunContext();
        $eventStore = new InMemoryEventStore();
        $runCommit = new RunCommit(
            activeRunContext: $activeRunContext,
            eventStore: $eventStore,
            logger: new NullLogger(),
            finalizer: TestTransitionFinalizerFactory::create($eventStore, new StepDispatcher(new TestMessageBus(), new TestMessageBus(), new TestLogger(), events: new EventDispatcher())),
            hookDispatcher: new HookDispatcher([]),
            tracer: new RunTracer(new NullLogger()),
            actionValidator: new CoordinationActionValidator(),
        );
        $processor = new RunMessageProcessor(
            activeRunContext: $activeRunContext,
            runLockManager: new RunLockManager(new LockFactory(new InMemoryStore())),
            runCommit: $runCommit,
            handlers: [
                new StartRunHandler(new EventFactory(), TestSerializerFactory::normalizer()),
            ],
            commands: new InMemoryCommandStore(),
            historyTailDiscard: $historyTailDiscard,
        );

        return new self(new RunOrchestrator($processor, tracer: new RunTracer(new NullLogger())), $eventStore, $activeRunContext);
    }

    public function start(StartRunInput $input): string
    {
        $this->lastStartInput = $input;
        $runId = $input->runId ?? Uuid::v4()->toRfc4122();
        $stepId = 'start-'.hrtime(true);
        $this->activeRunContext->createNew($runId);
        $this->orchestrator->onStartRun(new StartRun(
            runId: $runId,
            turnNo: 0,
            stepId: $stepId,
            attempt: 1,
            idempotencyKey: hash('sha256', $runId.'|'.$stepId),
            payload: new StartRunPayload(
                messages: $input->messages,
                metadata: $input->metadata,
            ),
        ));

        return $runId;
    }

    public function shell(string $runId, string $rawInput): void
    {
    }

    public function steer(string $runId, AgentMessage $message): void
    {
    }

    public function followUp(string $runId, AgentMessage $message): void
    {
    }

    public function appendMessage(string $runId, AgentMessage $message): void
    {
    }

    public function cancel(string $runId, ?string $reason = null): void
    {
    }

    public function answerHuman(string $runId, string $questionId, mixed $answer): void
    {
    }

    public function compact(string $runId, ?string $customInstructions = null): void
    {
    }
}
