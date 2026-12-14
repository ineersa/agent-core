<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Extension;

use Doctrine\ORM\EntityManagerInterface;
use Ineersa\AgentCore\Application\Handler\ToolExecutionResultStore;
use Ineersa\AgentCore\Application\Tool\StackToolExecutionContextAccessor;
use Ineersa\AgentCore\Application\Tool\ToolContext;
use Ineersa\AgentCore\Contract\DTO\RunOperationalStatusDTO;
use Ineersa\AgentCore\Contract\EventStoreInterface;
use Ineersa\AgentCore\Contract\Hook\CancellationTokenInterface;
use Ineersa\AgentCore\Contract\RunOperationalStatusReaderInterface;
use Ineersa\AgentCore\Contract\Tool\ToolPayloadStoreInterface;
use Ineersa\AgentCore\Contract\Tool\ToolSetResolverInterface;
use Ineersa\AgentCore\Domain\Run\RunState;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\AgentCore\Tests\Support\AttributeSerializerValidatorTestFactory;
use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\AgentCore\Tests\Support\TestMessageBus;
use Ineersa\CodingAgent\Config\AppConfig;
use Ineersa\CodingAgent\Config\AppResourceLocator;
use Ineersa\CodingAgent\Config\LoggingConfig;
use Ineersa\CodingAgent\Config\SettingsPathResolver;
use Ineersa\CodingAgent\Config\TuiConfig;
use Ineersa\CodingAgent\Extension\Agent\ExtensionAgentJobDispatcher;
use Ineersa\CodingAgent\Extension\Agent\ExtensionAgentJobRegistry;
use Ineersa\CodingAgent\Extension\ChildRunExtensionAllowlistReaderInterface;
use Ineersa\CodingAgent\Extension\Exception\IsolatedSessionNotificationRefusedException;
use Ineersa\CodingAgent\Extension\ExtensionHookRegistry;
use Ineersa\CodingAgent\Extension\ExtensionRecurringJobRegistry;
use Ineersa\CodingAgent\Extension\ExtensionToolHandlerAdapter;
use Ineersa\CodingAgent\Extension\ExtensionToolInvoker;
use Ineersa\CodingAgent\Extension\ExtensionToolRegistryBridge;
use Ineersa\CodingAgent\Markdown\MarkdownFrontmatterExtractor;
use Ineersa\CodingAgent\Repository\RunOperationalProjectionRepository;
use Ineersa\CodingAgent\Repository\RunRelationshipReaderInterface;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Skills\SkillDiscovery;
use Ineersa\CodingAgent\Skills\SkillsConfig;
use Ineersa\CodingAgent\Skills\Validation\SkillFrontmatterValidator;
use Ineersa\CodingAgent\Tests\Extension\Support\NoOpExtensionToolHandler;
use Ineersa\CodingAgent\Tests\Extension\Support\RecordingExtensionToolHandler;
use Ineersa\CodingAgent\Tests\Support\ExplicitSessionStoreFactory;
use Ineersa\CodingAgent\Tests\Support\IsolatedSessionStoreTrait;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use Ineersa\CodingAgent\Tool\ToolRegistry;
use Ineersa\CodingAgent\Tool\ToolRegistryInterface;
use Ineersa\Hatfield\ExtensionApi\Agent\AgentCallRequestDTO;
use Ineersa\Hatfield\ExtensionApi\Agent\AgentRunnerInterface;
use Ineersa\Hatfield\ExtensionApi\Command\CommandContextInterface;
use Ineersa\Hatfield\ExtensionApi\Command\CommandDefinitionDTO;
use Ineersa\Hatfield\ExtensionApi\Command\CommandRegistryInterface;
use Ineersa\Hatfield\ExtensionApi\Command\ExtensionCommandHandlerInterface;
use Ineersa\Hatfield\ExtensionApi\Exec\ExecInterface;
use Ineersa\Hatfield\ExtensionApi\Exec\ExecOptionsDTO;
use Ineersa\Hatfield\ExtensionApi\Exec\ExecResultDTO;
use Ineersa\Hatfield\ExtensionApi\Prompt\PromptContributorInterface;
use Ineersa\Hatfield\ExtensionApi\Session\OwnerNotificationDTO;
use Ineersa\Hatfield\ExtensionApi\Session\SessionContextInterface;
use Ineersa\Hatfield\ExtensionApi\Session\SessionEventReaderInterface;
use Ineersa\Hatfield\ExtensionApi\Tool\ContextualExtensionToolHandlerInterface;
use Ineersa\Hatfield\ExtensionApi\Tool\ExtensionToolHandlerInterface;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolCallContextDTO;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolCallDecisionDTO;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolCallHookInterface;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolCallRewriteHookInterface;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolInvocationContextDTO;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolRegistrationDTO;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolResultContextDTO;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolResultDecisionDTO;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolResultHookInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;

/**
 * Tests for ExtensionToolRegistryBridge — the adapter that maps public
 * ExtensionApi ToolRegistrationDTOs into the CodingAgent ToolRegistry
 * permanent tool registrations. Kernel-backed for the run identity lookups
 * that read session and relationship rows.
 */
final class ExtensionToolRegistryBridgeTest extends IsolatedKernelTestCase
{
    use ExtensionHostCapabilitiesFixtureTrait;
    use IsolatedSessionStoreTrait;

    public function testChildIdentityUsesOperationalRelationshipsForBothChildKinds(): void
    {
        $relationships = $this->createMock(RunRelationshipReaderInterface::class);
        $relationships->expects($this->exactly(3))->method('isAgentChild')->willReturnMap([
            ['main-run', false], ['subagent-run', true], ['fork-run', true],
        ]);
        $bridge = $this->bridgeFor(new ToolRegistry(), runRelationships: $relationships);

        $this->assertFalse($bridge->isChildRun('main-run'));
        $this->assertTrue($bridge->isChildRun('subagent-run'));
        $this->assertTrue($bridge->isChildRun('fork-run'));
    }

    public function testUnknownIdentityIsNotReportedAsMain(): void
    {
        $relationships = $this->createMock(RunRelationshipReaderInterface::class);
        $relationships->expects($this->once())->method('isAgentChild')->with('unknown')
            ->willThrowException(new \RuntimeException('Unknown identity'));
        $bridge = $this->bridgeFor(new ToolRegistry(), runRelationships: $relationships);

        $this->expectException(\RuntimeException::class);
        $bridge->isChildRun('unknown');
    }

    public function testTemporaryIdentityNeverReadsAnUnresolvableRootAsKept(): void
    {
        $relationships = $this->createStub(RunRelationshipReaderInterface::class);
        $relationships->method('readParentRunId')->willReturnMap([
            ['native-child', 'native-parent'], ['native-parent', 'native-child'], ['orphan', 'nowhere'],
        ]);
        $bridge = $this->bridgeFor(new ToolRegistry(), runRelationships: $relationships);

        // No session row anywhere: an unknown root is never reported as kept.
        foreach (['nowhere', 'native-child', 'orphan'] as $runId) {
            try {
                $bridge->isTemporarySession($runId);
                $this->fail(\sprintf('Run "%s" has no root session and must not look kept.', $runId));
            } catch (\RuntimeException $exception) {
                $this->assertStringContainsString('cannot be established', $exception->getMessage());
            }
        }
    }

    public function testTemporaryStatusIsTheOneOfTheRootSessionOfAnyRun(): void
    {
        $store = self::getContainer()->get(HatfieldSessionStore::class);
        $projection = self::getContainer()->get(RunOperationalProjectionRepository::class);
        $bridge = self::getContainer()->get(ExtensionToolRegistryBridge::class);

        $temporary = $store->createSession('temporary', temporary: true);
        $kept = $store->createSession('kept');
        // A persisted child row carries its parent session row.
        $child = $store->createSession('child');
        $store->updateMetadata($child, ['parent_id' => $temporary]);
        // Native children have no row: only the operational parent link leads to the root.
        $projection->replace(new RunState('native-child', RunStatus::Running, parentRunId: $temporary));
        $projection->replace(new RunState('native-grandchild', RunStatus::Running, parentRunId: 'native-child'));
        $projection->replace(new RunState('kept-native-child', RunStatus::Running, parentRunId: $kept));

        $this->assertTrue($bridge->isTemporarySession($temporary));
        $this->assertTrue($bridge->isTemporarySession($child), 'A persisted child inherits its parent session status');
        $this->assertTrue($bridge->isTemporarySession('native-child'), 'A native child inherits its root session status');
        $this->assertTrue($bridge->isTemporarySession('native-grandchild'));
        $this->assertFalse($bridge->isTemporarySession($kept));
        $this->assertFalse($bridge->isTemporarySession('kept-native-child'));
    }

    public function testRunWithoutAnyRootSessionIsNotReportedAsKept(): void
    {
        $bridge = self::getContainer()->get(ExtensionToolRegistryBridge::class);

        $this->expectException(\RuntimeException::class);
        $bridge->isTemporarySession('missing');
    }

    // ── Basic registration flow ──

    public function testRegisterToolForwardsToRegistry(): void
    {
        $registry = new ToolRegistry();
        $bridge = $this->bridgeFor($registry);

        $bridge->registerTool(new ToolRegistrationDTO(
            name: 'ext_tool',
            description: 'An extension-provided tool',
            parametersJsonSchema: ['type' => 'object', 'properties' => ['foo' => ['type' => 'string']]],
            handler: new NoOpExtensionToolHandler(),
            promptSummary: 'ext_tool: do extension stuff',
            promptGuidelines: ['Use ext_tool for extension operations.'],
        ));

        $names = $registry->activeToolNames();
        $this->assertContains('ext_tool', $names);

        $lines = $registry->permanentToolLinesForNames($registry->activeToolNames());
        $this->assertContains('ext_tool: do extension stuff', $lines);

        $guidelines = $this->flattenGuidelines($registry->permanentGuidelinesByTool());
        $this->assertContains('Use ext_tool for extension operations.', $guidelines);
    }

    public function testRegisterToolForwardsOptionalOutputSchema(): void
    {
        $registry = new ToolRegistry();
        $bridge = $this->bridgeFor($registry);
        $schema = ['type' => ['object', 'null']];

        $bridge->registerTool(new ToolRegistrationDTO('typed_tool', 'Typed tool', [], new NoOpExtensionToolHandler(), outputSchema: $schema));
        $bridge->registerTool(new ToolRegistrationDTO('untyped_tool', 'Untyped tool', [], new NoOpExtensionToolHandler()));

        $this->assertSame($schema, $registry->toolDefinition('typed_tool')?->outputJsonSchema);
        $this->assertNull($registry->toolDefinition('untyped_tool')?->outputJsonSchema);
    }

    public function testRegisterToolDerivesPromptLineFromNameAndDescription(): void
    {
        $registry = new ToolRegistry();
        $bridge = $this->bridgeFor($registry);

        $bridge->registerTool(new ToolRegistrationDTO(
            name: 'my_tool',
            description: 'My custom tool',
            parametersJsonSchema: [],
            handler: new NoOpExtensionToolHandler(),
            // promptSummary intentionally omitted
        ));

        $lines = $registry->permanentToolLinesForNames($registry->activeToolNames());
        $this->assertContains('my_tool: My custom tool', $lines);
    }

    public function testRegisterToolWithoutGuidelines(): void
    {
        $registry = new ToolRegistry();
        $bridge = $this->bridgeFor($registry);

        $bridge->registerTool(new ToolRegistrationDTO(
            name: 'simple_tool',
            description: 'A simple tool',
            parametersJsonSchema: [],
            handler: new NoOpExtensionToolHandler(),
        ));

        $this->assertContains('simple_tool', $registry->activeToolNames());
        $this->assertSame([], $this->flattenGuidelines($registry->permanentGuidelinesByTool()));
    }

    public function testMultipleRegistrationsOrderPreserved(): void
    {
        $registry = new ToolRegistry();
        $bridge = $this->bridgeFor($registry);

        $bridge->registerTool(new ToolRegistrationDTO(
            name: 'tool_a', description: 'First', parametersJsonSchema: [], handler: new NoOpExtensionToolHandler(),
            promptSummary: 'tool_a: first',
        ));
        $bridge->registerTool(new ToolRegistrationDTO(
            name: 'tool_b', description: 'Second', parametersJsonSchema: [], handler: new NoOpExtensionToolHandler(),
            promptSummary: 'tool_b: second',
        ));
        $bridge->registerTool(new ToolRegistrationDTO(
            name: 'tool_c', description: 'Third', parametersJsonSchema: [], handler: new NoOpExtensionToolHandler(),
            promptSummary: 'tool_c: third',
        ));

        $this->assertSame(['tool_a', 'tool_b', 'tool_c'], $registry->activeToolNames());
        $this->assertSame(
            ['tool_a: first', 'tool_b: second', 'tool_c: third'],
            $registry->permanentToolLinesForNames($registry->activeToolNames()),
        );
    }

    // ── Duplicate handling via ToolRegistry ──

    public function testDuplicateIsIdempotent(): void
    {
        $registry = new ToolRegistry();
        $bridge = $this->bridgeFor($registry);

        $dto = new ToolRegistrationDTO(
            name: 'dup_tool', description: 'Duplicate', parametersJsonSchema: [], handler: new NoOpExtensionToolHandler(),
            promptSummary: 'dup_tool: description',
        );

        $bridge->registerTool($dto);
        $bridge->registerTool($dto); // identical re-registration

        $this->assertCount(1, $registry->activeToolNames());
        $this->assertCount(1, $registry->permanentToolLinesForNames($registry->activeToolNames()));
    }

    // ── Handler passthrough ──

    public function testHandlerPassthrough(): void
    {
        $registry = new ToolRegistry();
        $bridge = $this->bridgeFor($registry);

        $handler = new RecordingExtensionToolHandler();

        $bridge->registerTool(new ToolRegistrationDTO(
            name: 'callable_tool', description: 'Callable handler', parametersJsonSchema: [], handler: $handler,
        ));

        $def = $registry->toolDefinition('callable_tool');
        $this->assertNotNull($def);
        $this->assertInstanceOf(ExtensionToolHandlerAdapter::class, $def->handler);

        $result = ($def->handler)(['foo' => 'bar']);
        $this->assertSame('extension handler result', $result);
        $this->assertSame([['foo' => 'bar']], $handler->invocations);
    }

    // ── Handler validation ──

    public function testHandlerMustImplementExtensionToolHandlerInterface(): void
    {
        $this->expectException(\TypeError::class);

        new ToolRegistrationDTO(
            name: 'bad_handler_tool', description: 'Bad handler', parametersJsonSchema: [], handler: new \stdClass(),
        );
    }

    // ── Guideline deduplication via ToolRegistry ──

    // ── Error propagation from ToolRegistry ──

    public function testEmptyNameThrowsInvalidArgumentException(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Tool name and description must be non-empty strings');

        $registry = new ToolRegistry();
        $bridge = $this->bridgeFor($registry);

        $bridge->registerTool(new ToolRegistrationDTO(
            name: '', description: 'Has name but empty', parametersJsonSchema: [], handler: new NoOpExtensionToolHandler(),
        ));
    }

    // ── ToolRegistryInterface contract adherence ──

    public function testAcceptsAnyToolRegistryImplementation(): void
    {
        $mockHandler = $this->createStub(ExtensionToolHandlerInterface::class);

        $mock = $this->createMock(ToolRegistryInterface::class);
        $mock->expects($this->once())
            ->method('registerTool')
            ->with(
                'mocked_tool',
                'Mocked description',
                $this->isInstanceOf(ExtensionToolHandlerAdapter::class),
                'mocked_tool: Mocked description',
                ['type' => 'object'],
                ['Guideline'],
                $this->anything(),
                null,
                null,
            );

        $bridge = $this->bridgeFor($mock);
        $bridge->registerTool(new ToolRegistrationDTO(
            name: 'mocked_tool',
            description: 'Mocked description',
            parametersJsonSchema: ['type' => 'object'],
            handler: $mockHandler,
            // promptSummary omitted → derived from name + description
            promptGuidelines: ['Guideline'],
        ));
    }

    public function testRegisterToolPropagatesTimeoutSeconds(): void
    {
        $registry = new ToolRegistry();
        $bridge = $this->bridgeFor($registry);

        $bridge->registerTool(new ToolRegistrationDTO(
            name: 'timed_ext_tool',
            description: 'Timed extension tool',
            parametersJsonSchema: [],
            handler: new NoOpExtensionToolHandler(),
            timeoutSeconds: 45,
        ));

        $def = $registry->toolDefinition('timed_ext_tool');
        $this->assertNotNull($def);
        $this->assertSame(45, $def->timeoutSeconds);
    }

    public function testContextualHandlerReceivesCancellationTokenAndTimeoutBudget(): void
    {
        $accessor = new StackToolExecutionContextAccessor();
        $registry = new ToolRegistry();
        $bridge = $this->bridgeFor($registry, toolContextAccessor: $accessor);

        $seen = new \stdClass();
        $seen->context = null;
        $handler = new class($seen) implements ContextualExtensionToolHandlerInterface {
            public function __construct(private readonly object $seen)
            {
            }

            public function __invoke(array $arguments, ToolInvocationContextDTO $context): mixed
            {
                $this->seen->context = $context;

                return ['ok' => true, 'args' => $arguments];
            }
        };

        $bridge->registerTool(new ToolRegistrationDTO(
            name: 'contextual_ext',
            description: 'Contextual extension tool',
            parametersJsonSchema: [],
            handler: $handler,
            timeoutSeconds: 90,
        ));

        $def = $registry->toolDefinition('contextual_ext');
        $this->assertNotNull($def);

        $token = new class implements CancellationTokenInterface {
            public function isCancellationRequested(): bool
            {
                return true;
            }
        };

        $result = $accessor->with(new ToolContext(
            runId: 'run-ext-context',
            turnNo: 2,
            toolCallId: 'call-ext-1',
            toolName: 'contextual_ext',
            cancellationToken: $token,
            timeoutSeconds: 90,
            orderIndex: 0,
        ), static fn () => ($def->handler)(['path' => 'x']));

        $this->assertSame(['ok' => true, 'args' => ['path' => 'x']], $result);
        $this->assertInstanceOf(ToolInvocationContextDTO::class, $seen->context);
        $this->assertSame('run-ext-context', $seen->context->runId);
        $this->assertSame(90, $seen->context->timeoutSeconds);
        $this->assertNotNull($seen->context->cancellationToken);
        $this->assertTrue($seen->context->cancellationToken->isCancellationRequested());
    }

    // ── Hook registration via ExtensionToolRegistryBridge ──

    public function testRegisterToolCallHookForwardsToRegistry(): void
    {
        $hookRegistry = new ExtensionHookRegistry();
        $bridge = $this->bridgeFor(new ToolRegistry(), hookRegistry: $hookRegistry);

        $hook = $this->dummyToolCallHook();
        $bridge->registerToolCallHook($hook);

        $this->assertSame([$hook], $hookRegistry->toolCallHooks());
    }

    public function testRegisterToolResultHookForwardsToRegistry(): void
    {
        $hookRegistry = new ExtensionHookRegistry();
        $bridge = $this->bridgeFor(new ToolRegistry(), hookRegistry: $hookRegistry);

        $hook = $this->dummyToolResultHook();
        $bridge->registerToolResultHook($hook);

        $this->assertSame([$hook], $hookRegistry->toolResultHooks());
    }

    public function testHookRegistrationOrderPreserved(): void
    {
        $hookRegistry = new ExtensionHookRegistry();
        $bridge = $this->bridgeFor(new ToolRegistry(), hookRegistry: $hookRegistry);

        $hookA = $this->dummyToolCallHook('hook_a');
        $hookB = $this->dummyToolCallHook('hook_b');
        $hookC = $this->dummyToolCallHook('hook_c');

        $bridge->registerToolCallHook($hookA);
        $bridge->registerToolCallHook($hookB);
        $bridge->registerToolCallHook($hookC);

        $this->assertSame([$hookA, $hookB, $hookC], $hookRegistry->toolCallHooks());
    }

    public function testToolResultHookRegistrationOrderPreserved(): void
    {
        $hookRegistry = new ExtensionHookRegistry();
        $bridge = $this->bridgeFor(new ToolRegistry(), hookRegistry: $hookRegistry);

        $hookA = $this->dummyToolResultHook('result_a');
        $hookB = $this->dummyToolResultHook('result_b');

        $bridge->registerToolResultHook($hookA);
        $bridge->registerToolResultHook($hookB);

        $this->assertSame([$hookA, $hookB], $hookRegistry->toolResultHooks());
    }

    public function testHooksCoexistWithToolRegistration(): void
    {
        $registry = new ToolRegistry();
        $hookRegistry = new ExtensionHookRegistry();
        $bridge = $this->bridgeFor($registry, $hookRegistry);

        // Register a tool
        $bridge->registerTool(new ToolRegistrationDTO(
            name: 'coexist_tool',
            description: 'Tool that coexists with hooks',
            parametersJsonSchema: [],
            handler: new NoOpExtensionToolHandler(),
        ));

        // Register hooks
        $callHook = $this->dummyToolCallHook('coexist_call');
        $resultHook = $this->dummyToolResultHook('coexist_result');
        $bridge->registerToolCallHook($callHook);
        $bridge->registerToolResultHook($resultHook);

        // Verify tools work
        $this->assertContains('coexist_tool', $registry->activeToolNames());

        // Verify hooks are stored
        $this->assertSame([$callHook], $hookRegistry->toolCallHooks());
        $this->assertSame([$resultHook], $hookRegistry->toolResultHooks());
    }

    public function testSharedHookRegistryAcrossMultipleExtensions(): void
    {
        $hookRegistry = new ExtensionHookRegistry();
        $bridge = $this->bridgeFor(new ToolRegistry(), hookRegistry: $hookRegistry);

        // Simulate two extensions each registering hooks
        $ext1Hook = $this->dummyToolCallHook('ext1');
        $ext2Hook = $this->dummyToolCallHook('ext2');

        $bridge->registerToolCallHook($ext1Hook);
        $bridge->registerToolCallHook($ext2Hook);

        $this->assertCount(2, $hookRegistry->toolCallHooks());
        $this->assertSame($ext1Hook, $hookRegistry->toolCallHooks()[0]);
        $this->assertSame($ext2Hook, $hookRegistry->toolCallHooks()[1]);
    }

    // ── NEW: registerPromptContributor() ──

    public function testRegisterPromptContributorStoresInHookRegistry(): void
    {
        $hookRegistry = new ExtensionHookRegistry();
        $bridge = $this->bridgeFor(new ToolRegistry(), hookRegistry: $hookRegistry);

        $contributor = new readonly class implements PromptContributorInterface {
            public function contribute(): string
            {
                return '# Task workflow rules';
            }
        };

        $bridge->registerPromptContributor($contributor);

        $this->assertSame([$contributor], $hookRegistry->promptContributors());
    }

    public function testRegisterMultiplePromptContributorsOrderPreserved(): void
    {
        $hookRegistry = new ExtensionHookRegistry();
        $bridge = $this->bridgeFor(new ToolRegistry(), hookRegistry: $hookRegistry);

        $c1 = new readonly class implements PromptContributorInterface {
            public function contribute(): string
            {
                return 'first';
            }
        };
        $c2 = new readonly class implements PromptContributorInterface {
            public function contribute(): string
            {
                return 'second';
            }
        };

        $bridge->registerPromptContributor($c1);
        $bridge->registerPromptContributor($c2);

        $this->assertSame([$c1, $c2], $hookRegistry->promptContributors());
    }

    // ── NEW: registerCommand() ──

    public function testRegisterCommandForwardsToCommandRegistry(): void
    {
        $cmdRegistry = $this->dummyCommandRegistry();
        $bridge = $this->bridgeFor(new ToolRegistry(), commandRegistry: $cmdRegistry);

        $definition = new CommandDefinitionDTO(
            name: 'tasks',
            aliases: ['t'],
            description: 'List tasks',
            usage: '/tasks [filter]',
            acceptsArguments: true,
        );

        $handler = new readonly class implements ExtensionCommandHandlerInterface {
            public function handle(string $args, CommandContextInterface $context): void
            {
            }
        };

        $bridge->registerCommand($definition, $handler);

        $this->assertCount(1, $cmdRegistry->registered);
        $this->assertSame($definition, $cmdRegistry->registered[0]['definition']);
        $this->assertSame($handler, $cmdRegistry->registered[0]['handler']);
    }

    // ── NEW: registerToolCallRewriteHook() ──

    public function testRegisterToolCallRewriteHookStoresInHookRegistry(): void
    {
        $hookRegistry = new ExtensionHookRegistry();
        $bridge = $this->bridgeFor(new ToolRegistry(), hookRegistry: $hookRegistry);

        $hook = new readonly class implements ToolCallRewriteHookInterface {
            public function rewriteArguments(ToolCallContextDTO $context): ?array
            {
                $args = $context->arguments;
                $args['rewritten'] = true;

                return $args;
            }
        };

        $bridge->registerToolCallRewriteHook('bash', $hook);

        $hooks = $hookRegistry->rewriteHooksForTool('bash');
        $this->assertCount(1, $hooks);
        $this->assertSame($hook, $hooks[0]);
    }

    public function testRegisterToolCallRewriteHookWildcard(): void
    {
        $hookRegistry = new ExtensionHookRegistry();
        $bridge = $this->bridgeFor(new ToolRegistry(), hookRegistry: $hookRegistry);

        $hook = new readonly class implements ToolCallRewriteHookInterface {
            public function rewriteArguments(ToolCallContextDTO $context): ?array
            {
                return $context->arguments;
            }
        };

        $bridge->registerToolCallRewriteHook('*', $hook);

        $hooks = $hookRegistry->rewriteHooksForTool('bash');
        $this->assertCount(1, $hooks);
        $this->assertSame($hook, $hooks[0]);
    }

    public function testRegisterToolCallRewriteHookSpecificAndWildcardBothReturned(): void
    {
        $hookRegistry = new ExtensionHookRegistry();
        $bridge = $this->bridgeFor(new ToolRegistry(), hookRegistry: $hookRegistry);

        $specific = new readonly class implements ToolCallRewriteHookInterface {
            public function rewriteArguments(ToolCallContextDTO $context): ?array
            {
                $args = $context->arguments;
                $args['from'] = 'specific';

                return $args;
            }
        };

        $wildcard = new readonly class implements ToolCallRewriteHookInterface {
            public function rewriteArguments(ToolCallContextDTO $context): ?array
            {
                $args = $context->arguments;
                $args['from'] = 'wildcard';

                return $args;
            }
        };

        $bridge->registerToolCallRewriteHook('bash', $specific);
        $bridge->registerToolCallRewriteHook('*', $wildcard);

        $hooks = $hookRegistry->rewriteHooksForTool('bash');
        $this->assertCount(2, $hooks);
        // Specific hooks first, then wildcard
        $this->assertSame($specific, $hooks[0]);
        $this->assertSame($wildcard, $hooks[1]);
    }

    /* ───────── Private helpers ───────── */

    public function testAnExtensionNotificationToAnIsolatedSessionIsRefusedAndLoggedWithoutItsContent(): void
    {
        $statuses = $this->createStub(RunOperationalStatusReaderInterface::class);
        $statuses->method('findOperationalStatus')->willReturn(new RunOperationalStatusDTO(RunStatus::Running, 1));
        // The controller of session 7 is the owner the notification names.
        $owner = new ExtensionToolInvoker(
            static fn () => throw new \LogicException('Unused fixture capability.'),
            new StackToolExecutionContextAccessor(),
            $statuses,
            $this->createStub(EventStoreInterface::class),
            new ToolExecutionResultStore(),
            $this->createStub(ToolPayloadStoreInterface::class),
            $this->createStub(DenormalizerInterface::class),
            '7',
            $this->createStub(ToolSetResolverInterface::class),
        );
        $commandBus = $this->createMock(MessageBusInterface::class);
        $commandBus->expects($this->never())->method('dispatch');
        $logger = new TestLogger();
        $bridge = $this->bridgeFor(new ToolRegistry(), toolInvoker: $owner, sessionStore: $this->isolatingSessionStore(), bridgeLogger: $logger, commandBus: $commandBus);

        try {
            $bridge->notifyOwner(new OwnerNotificationDTO('7', 'secret-identity', 'SECRET-NOTIFICATION-TEXT'));
            $this->fail('A notification reached an isolated session.');
        } catch (IsolatedSessionNotificationRefusedException $refused) {
            $this->assertSame('Session "7" is isolated: its model receives what its client sent alone, so no notification is delivered to it.', $refused->getMessage());
        }

        $this->assertSame([[
            'level' => 'info',
            'message' => 'extension.owner_notification_refused',
            'context' => ['component' => 'extension_api', 'event_type' => 'owner_notification_refused', 'run_id' => '7', 'session_id' => '7', 'reason' => 'isolated_session'],
        ]], $logger->records);
    }

    private function testAppConfig(): AppConfig
    {
        return new AppConfig(
            tui: new TuiConfig(theme: 'cyberpunk'),
            logging: new LoggingConfig(),
            cwd: getcwd() ?: '/',
        );
    }

    private function bridgeFor(
        ToolRegistryInterface $toolRegistry,
        ?ExtensionHookRegistry $hookRegistry = null,
        ?AppConfig $appConfig = null,
        ?ExecInterface $execBridge = null,
        ?CommandRegistryInterface $commandRegistry = null,
        ?StackToolExecutionContextAccessor $toolContextAccessor = null,
        ?RunRelationshipReaderInterface $runRelationships = null,
        ?ExtensionToolInvoker $toolInvoker = null,
        ?HatfieldSessionStore $sessionStore = null,
        ?LoggerInterface $bridgeLogger = null,
        ?MessageBusInterface $commandBus = null,
    ): ExtensionToolRegistryBridge {
        $logger = new NullLogger();

        $appConfig = $appConfig ?? $this->testAppConfig();

        return new ExtensionToolRegistryBridge(
            $toolRegistry,
            $hookRegistry ?? new ExtensionHookRegistry(),
            $appConfig,
            $execBridge ?? $this->dummyExecBridge(),
            $commandRegistry ?? $this->dummyCommandRegistry(),
            $this->dummyAgentRunner(),
            $this->dummySessionEventReader(),
            new ExtensionAgentJobRegistry(),
            new ExtensionAgentJobDispatcher(new class implements MessageBusInterface {
                public function dispatch(object $message, array $stamps = []): Envelope
                {
                    return new Envelope($message);
                }
            }, $logger, 'in-memory://'),
            $toolContextAccessor ?? new StackToolExecutionContextAccessor(),
            new SkillDiscovery(
                config: new SkillsConfig(),
                pathResolver: new SettingsPathResolver($appConfig->cwd),
                appConfig: $appConfig,
                extractor: new MarkdownFrontmatterExtractor(),
                resources: new AppResourceLocator('' !== $appConfig->cwd ? $appConfig->cwd : '/tmp'),
                filesystem: new Filesystem(),
                frontmatterValidator: new SkillFrontmatterValidator(...AttributeSerializerValidatorTestFactory::create()),
                lockFactory: new LockFactory(new InMemoryStore()),
            ),
            toolInvoker: $toolInvoker ?? $this->unusedToolInvoker(),
            children: $this->createStub(ChildRunExtensionAllowlistReaderInterface::class),
            recurringJobs: new ExtensionRecurringJobRegistry(static fn () => throw new \LogicException('Unused fixture capability.'), new ExtensionAgentJobRegistry(), '', new TestMessageBus()),
            commandBus: $commandBus ?? $this->createStub(MessageBusInterface::class),
            runRelationships: $runRelationships ?? $this->createStub(RunRelationshipReaderInterface::class),
            sessions: $this->emptySessionRepository(),
            sessionContext: $this->createStub(SessionContextInterface::class),
            sessionStore: $sessionStore ?? ExplicitSessionStoreFactory::create($this->createStub(EntityManagerInterface::class), '/tmp'),
            logger: $bridgeLogger ?? new NullLogger(),
        );
    }

    private function dummyAgentRunner(): AgentRunnerInterface
    {
        return new class implements AgentRunnerInterface {
            public function run(AgentCallRequestDTO $request): void
            {
            }

            public function contextWindow(string $exactModel): ?int
            {
                return null;
            }
        };
    }

    private function dummySessionEventReader(): SessionEventReaderInterface
    {
        return new class implements SessionEventReaderInterface {
            public function readRange(string $runId, int $startSeq, int $endSeq): iterable
            {
                return [];
            }
        };
    }

    private function dummyToolCallHook(string $label = 'test'): ToolCallHookInterface
    {
        return new class($label) implements ToolCallHookInterface {
            public function __construct(private readonly string $label)
            {
            }

            public function onToolCall(ToolCallContextDTO $context): ToolCallDecisionDTO
            {
                return ToolCallDecisionDTO::allow();
            }

            public function label(): string
            {
                return $this->label;
            }
        };
    }

    private function dummyToolResultHook(string $label = 'test'): ToolResultHookInterface
    {
        return new class($label) implements ToolResultHookInterface {
            public function __construct(private readonly string $label)
            {
            }

            public function onToolResult(ToolResultContextDTO $context): ToolResultDecisionDTO
            {
                return ToolResultDecisionDTO::keep();
            }

            public function label(): string
            {
                return $this->label;
            }
        };
    }

    private function dummyExecBridge(?ExecResultDTO $result = null): ExecInterface
    {
        return new readonly class($result) implements ExecInterface {
            public function __construct(
                private ?ExecResultDTO $result,
            ) {
            }

            public function exec(string $command, array $args = [], ?ExecOptionsDTO $options = null): ExecResultDTO
            {
                return $this->result ?? new ExecResultDTO('', '', 0);
            }
        };
    }

    private function dummyCommandRegistry(): CommandRegistryInterface
    {
        return new class implements CommandRegistryInterface {
            /** @var list<array{definition: CommandDefinitionDTO, handler: ExtensionCommandHandlerInterface}> */
            public array $registered;

            public function __construct()
            {
                $this->registered = [];
            }

            public function register(CommandDefinitionDTO $definition, ExtensionCommandHandlerInterface $handler): void
            {
                $this->registered[] = ['definition' => $definition, 'handler' => $handler];
            }
        };
    }

    /**
     * @param array<string, list<string>> $grouped
     *
     * @return list<string>
     */
    private function flattenGuidelines(array $grouped): array
    {
        $flat = [];
        $seen = [];
        foreach ($grouped as $guidelines) {
            foreach ($guidelines as $guideline) {
                if (isset($seen[$guideline])) {
                    continue;
                }
                $seen[$guideline] = true;
                $flat[] = $guideline;
            }
        }

        return $flat;
    }
}
