<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Tool;

use Ineersa\AgentCore\Application\Handler\RunTracer;
use Ineersa\AgentCore\Application\Handler\ToolCallResultFactory;
use Ineersa\AgentCore\Application\Handler\ToolExecutionResultStore;
use Ineersa\AgentCore\Application\Handler\ToolExecutor;
use Ineersa\AgentCore\Application\Tool\StackToolExecutionContextAccessor;
use Ineersa\AgentCore\Application\Tool\ToolResponseRegistry;
use Ineersa\AgentCore\Contract\Hook\CancellationTokenInterface;
use Ineersa\AgentCore\Contract\Tool\ToolCallException;
use Ineersa\AgentCore\Domain\Message\AgentMessageNormalizer;
use Ineersa\AgentCore\Domain\Message\ExecuteToolCall;
use Ineersa\AgentCore\Infrastructure\Serialization\ToolResponseNormalizer;
use Ineersa\AgentCore\Infrastructure\SymfonyAi\AgentMessageConverter;
use Ineersa\AgentCore\Infrastructure\SymfonyAi\ConversationHistoryConversion;
use Ineersa\AgentCore\Tests\Support\AttributeSerializerValidatorTestFactory;
use Ineersa\AgentCore\Tests\Support\Builder\ToolCallBuilder;
use Ineersa\AgentCore\Tests\Support\PlatformCollaborators;
use Ineersa\CodingAgent\Agent\Artifact\AgentRetrieveArgumentsDTO;
use Ineersa\CodingAgent\Agent\Tool\AgentResumeToolHandler;
use Ineersa\CodingAgent\Agent\Tool\ForkToolHandler;
use Ineersa\CodingAgent\Agent\Tool\SubagentToolHandler;
use Ineersa\CodingAgent\Extension\ExtensionHookRegistry;
use Ineersa\CodingAgent\Extension\ExtensionToolHookEventSubscriber;
use Ineersa\CodingAgent\Mcp\Tool\McpToolResponseAdapter;
use Ineersa\CodingAgent\Tests\Tool\Support\NativeToolSchemaProbe;
use Ineersa\CodingAgent\Tool\Arguments\BashArgumentsDTO;
use Ineersa\CodingAgent\Tool\Arguments\CodeModeArgumentsDTO;
use Ineersa\CodingAgent\Tool\Arguments\ForkArgumentsDTO;
use Ineersa\CodingAgent\Tool\Arguments\ViewImageArgumentsDTO;
use Ineersa\CodingAgent\Tool\BashTool;
use Ineersa\CodingAgent\Tool\CodeModeTool;
use Ineersa\CodingAgent\Tool\DTO\AgentResumeArgumentsDTO;
use Ineersa\CodingAgent\Tool\DTO\SubagentArgumentsDTO;
use Ineersa\CodingAgent\Tool\RawAwareToolCallArgumentResolver;
use Ineersa\CodingAgent\Tool\RegistryBackedToolbox;
use Ineersa\CodingAgent\Tool\ToolFilterRuntimeConfig;
use Ineersa\CodingAgent\Tool\ToolRegistry;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolCallContextDTO;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolCallRewriteHookInterface;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolResultContextDTO;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolResultDecisionDTO;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolResultHookInterface;
use Mcp\Schema\Result\CallToolResult;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\AI\Agent\Toolbox\Attribute\MapToolArguments;
use Symfony\AI\Agent\Toolbox\Event\ToolCallArgumentsResolved;
use Symfony\AI\Agent\Toolbox\Event\ToolCallFailed;
use Symfony\AI\Agent\Toolbox\Event\ToolCallRequested;
use Symfony\AI\Agent\Toolbox\Event\ToolCallSucceeded;
use Symfony\AI\Agent\Toolbox\EventListener\ValidateToolCallArgumentsListener;
use Symfony\AI\Agent\Toolbox\Exception\InvalidToolCallArgumentsException;
use Symfony\AI\Agent\Toolbox\Exception\ToolConfigurationException;
use Symfony\AI\Agent\Toolbox\Exception\ToolNotFoundException;
use Symfony\AI\Agent\Toolbox\FaultTolerantToolbox;
use Symfony\AI\Agent\Toolbox\ToolCallArgumentResolver;
use Symfony\AI\Agent\Toolbox\ToolCallArgumentResolverInterface;
use Symfony\AI\Agent\Toolbox\ToolResult;
use Symfony\AI\Platform\Contract\Normalizer\ToolNormalizer;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Tool\Tool;
use Symfony\Component\Clock\MonotonicClock;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\PropertyInfo\Extractor\PhpDocExtractor;
use Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor;
use Symfony\Component\PropertyInfo\PropertyInfoExtractor;
use Symfony\Component\Serializer\Exception\NotNormalizableValueException;
use Symfony\Component\Serializer\NameConverter\CamelCaseToSnakeCaseNameConverter;
use Symfony\Component\Serializer\Normalizer\ArrayDenormalizer;
use Symfony\Component\Serializer\Normalizer\BackedEnumNormalizer;
use Symfony\Component\Serializer\Normalizer\DateTimeNormalizer;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;
use Symfony\Component\Validator\ValidatorBuilder;

/**
 * Tests for RegistryBackedToolbox.
 *
 * RegistryBackedToolbox is a thin registry/rewrite decorator that delegates
 * execution to the native Symfony AI Toolbox. DTO-typed tools expose flat
 * provider arguments via Symfony AI `#[MapToolArguments]` (DTO object schema
 * at the Tool root, whole-payload denormalization); raw-array tools (MCP,
 * extension adapters) receive the flat provider map through the
 * raw-arguments resolver.
 */
final class RegistryBackedToolboxTest extends TestCase
{
    #[TestWith([BashTool::class, BashArgumentsDTO::class, ['command' => 'true']])]
    #[TestWith([CodeModeTool::class, CodeModeArgumentsDTO::class, ['script' => 'return 1;']])]
    #[TestWith([SubagentToolHandler::class, SubagentArgumentsDTO::class, ['agent' => 'scout', 'task' => 'inspect']])]
    #[TestWith([ForkToolHandler::class, ForkArgumentsDTO::class, ['task' => 'inspect']])]
    #[TestWith([AgentResumeToolHandler::class, AgentResumeArgumentsDTO::class, ['task' => 'inspect', 'artifact_id' => 'agent_test']])]
    /** @param class-string $handler @param class-string $dto @param array<string, mixed> $arguments */
    public function testBackgroundLaunchSchemaAndStrictArguments(string $handler, string $dto, array $arguments): void
    {
        $schema = NativeToolSchemaProbe::schemaFactory()->buildParameters($handler, '__invoke');
        $this->assertSame('boolean', $schema['properties']['backgrounded']['type']);
        $this->assertSame('Run in the background so you can continue other work without waiting for completion. Default false.', $schema['properties']['backgrounded']['description']);
        $this->assertNotContains('backgrounded', $schema['required'] ?? []);
        $serializer = AttributeSerializerValidatorTestFactory::denormalizer();
        $this->assertFalse($serializer->denormalize($arguments, $dto)->backgrounded);
        foreach ([false, true] as $value) {
            $this->assertSame($value, $serializer->denormalize([...$arguments, 'backgrounded' => $value], $dto)->backgrounded);
        }
        foreach (['true', 1, null, []] as $invalid) {
            try {
                $serializer->denormalize([...$arguments, 'backgrounded' => $invalid], $dto);
                $this->fail('Non-boolean backgrounded must be rejected.');
            } catch (NotNormalizableValueException $exception) {
                $this->assertStringContainsString('backgrounded', $exception->getMessage());
            }
        }
    }

    /* ───────── getTools() ───────── */

    public function testZeroArgumentNativeToolsPreserveFrameworkMetadataAndExecute(): void
    {
        $handler = new class {
            public function __invoke(): array
            {
                return ['goal' => null];
            }
        };
        $registry = new ToolRegistry();
        $registry->registerTool(name: 'get_goal', description: 'Read goal', handler: $handler, promptLine: 'get_goal');
        $toolbox = $this->createToolbox($registry);
        $this->assertNull($toolbox->getTools()[0]->getParameters());
        $this->assertSame(['goal' => null], $toolbox->execute(new ToolCall('goal-call', 'get_goal', []))->getResult());
    }

    public function testSdkFailureSurvivesLateCancellationAndModelProjection(): void
    {
        $token = new class implements CancellationTokenInterface {
            public bool $cancelled = false;

            public function isCancellationRequested(): bool
            {
                return $this->cancelled;
            }
        };
        $sdk = CallToolResult::fromArray([
            'content' => [['type' => 'text', 'text' => 'diagnostic', 'annotations' => ['priority' => 0.5]]],
            'isError' => true,
            'structuredContent' => null,
            '_meta' => ['example/trace' => 'trace'],
        ]);
        $registry = new ToolRegistry();
        $registry->addDynamicTool('mcp_fixture', 'Fixture', static function (array $arguments) use ($token, $sdk): CallToolResult {
            $token->cancelled = true;

            return $sdk;
        }, []);
        $responses = new ToolResponseRegistry([new McpToolResponseAdapter()]);
        $executor = new ToolExecutor(
            new ToolExecutionResultStore(),
            $this->createToolbox($registry),
            new StackToolExecutionContextAccessor(),
            PlatformCollaborators::toolSetResolver(),
            new MonotonicClock(),
            new RunTracer(new NullLogger()),
            $responses,
        );
        $call = ToolCallBuilder::create('call')->withToolName('mcp_fixture')->withContext(['cancel_token' => $token])->build();
        $result = $executor->execute($call);
        $this->assertSame($sdk, $result);
        $this->assertTrue($result->isError);
        $json = json_encode($sdk, \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION);
        $canonical = ToolCallResultFactory::fromExecuteToolCallAndToolResult(
            new ExecuteToolCall('run', 1, 'step', 1, 'key', 'call', 'mcp_fixture', [], 0),
            $result,
            $responses,
        );
        $message = (new AgentMessageNormalizer())->toolMessage($canonical);
        $this->assertSame($sdk, $message->toolResponse);
        $this->assertSame([], $message->content);
        $converter = new AgentMessageConverter(historyConversion: new ConversationHistoryConversion(), clock: new NativeClock(), denormalizer: AttributeSerializerValidatorTestFactory::serializer());
        $this->assertSame($json, $converter->toMessageBag([$message])->getMessages()[0]->asText());
    }

    public function testGetToolsReturnsEmptyForEmptyRegistry(): void
    {
        $registry = new ToolRegistry();
        $toolbox = $this->createToolbox($registry);

        $this->assertSame([], $toolbox->getTools());
    }

    public function testGetToolsConvertsRawToolToSymfonyTool(): void
    {
        $handler = $this->dummyHandler('permanent result');
        $registry = new ToolRegistry();
        $schema = ['type' => 'object', 'properties' => ['path' => ['type' => 'string']]];

        $registry->registerTool(
            name: 'read',
            description: 'Read file contents',
            parametersJsonSchema: $schema,
            handler: $handler,
            promptLine: 'read: Read files',
            promptGuidelines: ['Use read for files'],
        );

        $toolbox = $this->createToolbox($registry);
        $tools = $toolbox->getTools();

        $this->assertCount(1, $tools);
        $this->assertSame('read', $tools[0]->getName());
        $this->assertSame('Read file contents', (new ToolNormalizer())->normalize($tools[0])['function']['description']);
        $this->assertSame($schema, $tools[0]->getParameters());
        $this->assertSame($handler::class, $tools[0]->getReference()->getClass());
        $this->assertSame('__invoke', $tools[0]->getReference()->getMethod());
        $this->assertTrue($tools[0]->getMetadataValue('raw_arguments', false));
    }

    public function testProviderDescriptionTracksOnlyVisibleOutputSchemaDefinitions(): void
    {
        $registry = new ToolRegistry();
        $handler = $this->dummyHandler('result');
        $registry->addDynamicTool('mcp_fixture', 'Fixture', $handler, [], outputJsonSchema: []);
        $toolbox = $this->createToolbox($registry);
        $normalizer = new ToolNormalizer();
        $original = $toolbox->getTools()[0];
        $description = $normalizer->normalize($original)['function']['description'];
        $this->assertStringStartsWith("Fixture\n\n", $description);
        $this->assertStringContainsString("Output schema (applies only when structured content is supplied): {}\n", $description);
        $this->assertStringContainsString('tool() returns the complete MCP response', $description);

        $schema = ['properties' => ['object' => ['const' => new \stdClass()], 'list' => ['const' => []]]];
        $registry->addDynamicTool('mcp_fixture', 'Fixture', $handler, [], outputJsonSchema: $schema);
        $updated = $toolbox->getTools()[0];
        $this->assertNotSame($original, $updated);
        $this->assertStringContainsString('{"properties":{"object":{"const":{}},"list":{"const":[]}}}', $normalizer->normalize($updated)['function']['description']);

        $registry->addDynamicTool('mcp_fixture', 'Fixture', $handler, [], outputJsonSchema: $schema);
        $this->assertSame($updated, $toolbox->getTools()[0]);

        $registry->setExcludedToolNames(['mcp_fixture']);
        $this->assertSame([], $toolbox->getTools());
    }

    #[TestWith([4096])]
    #[TestWith([4097])]
    #[TestWith([1048576])]
    public function testProviderDescriptionPreservesFullOutputSchema(int $encodedBytes): void
    {
        $schema = ['type' => 'string', 'const' => str_repeat('x', $encodedBytes - \strlen('{"type":"string","const":""}'))];
        $json = json_encode($schema, \JSON_THROW_ON_ERROR);
        $this->assertSame($encodedBytes, \strlen($json));
        $registry = new ToolRegistry();
        $registry->addDynamicTool('mcp_fixture', 'Fixture', $this->dummyHandler('result'), [], outputJsonSchema: $schema);
        $toolbox = $this->createToolbox($registry);
        $tool = $toolbox->getTools()[0];
        $description = (new ToolNormalizer())->normalize($tool)['function']['description'];

        $this->assertStringContainsString('Output schema (applies only when structured content is supplied): '.$json."\n", $description);
        $this->assertSame($schema, $registry->toolDefinition('mcp_fixture')->outputJsonSchema);
        $this->assertSame($tool, $toolbox->getTools()[0]);
    }

    public function testProviderDescriptionIncludesOutputSchemaWithReflectedInput(): void
    {
        $registry = new ToolRegistry();
        $registry->registerTool('fixture', 'Fixture', new class {
            public function __invoke(): string
            {
                return 'result';
            }
        }, 'fixture', outputJsonSchema: ['type' => 'string']);

        $tool = $this->createToolbox($registry)->getTools()[0];
        $this->assertNull($tool->getParameters());
        $this->assertStringContainsString('Output schema (applies only when structured content is supplied): {"type":"string"}', (new ToolNormalizer())->normalize($tool)['function']['description']);
    }

    public function testGetToolsPreservesEmptyJsonSchemaObjectShapes(): void
    {
        $registry = new ToolRegistry();
        $registry->addDynamicTool(
            name: 'get_widget',
            description: 'Get a dashboard widget',
            parametersJsonSchema: [
                'type' => 'object',
                'properties' => [
                    'widget_definition' => [
                        'type' => 'object',
                        'properties' => [],
                    ],
                ],
            ],
            handler: $this->dummyHandler('widget'),
        );

        $parameters = $this->createToolbox($registry)->getTools()[0]->getParameters();
        $encoded = json_encode($parameters, \JSON_THROW_ON_ERROR);

        $this->assertSame(
            '{"type":"object","properties":{"widget_definition":{"type":"object","properties":{}}}}',
            $encoded,
        );
    }

    public function testGetToolsNormalizesMissingRawSchemaToEmptyObjectSchema(): void
    {
        $registry = new ToolRegistry();
        $registry->addDynamicTool(
            name: 'no_arguments',
            description: 'Run without arguments',
            parametersJsonSchema: [],
            handler: $this->dummyHandler('done'),
        );

        $parameters = $this->createToolbox($registry)->getTools()[0]->getParameters();

        $this->assertSame('{"type":"object","properties":{}}', json_encode($parameters, \JSON_THROW_ON_ERROR));
    }

    public function testGetToolsForDtoToolUsesNativeGeneratedSchema(): void
    {
        $handler = new class {
            public function __invoke(
                #[MapToolArguments]
                ViewImageArgumentsDTO $arguments,
            ): string {
                return 'ok';
            }
        };
        $registry = new ToolRegistry();
        $registry->registerTool(
            name: 'view_image',
            description: 'View an image',
            handler: $handler,
            promptLine: 'view_image: View',
        );

        $toolbox = new RegistryBackedToolbox(
            $registry,
            new RawAwareToolCallArgumentResolver(new ToolCallArgumentResolver()),
            NativeToolSchemaProbe::schemaFactory(),
        );
        $tools = $toolbox->getTools();

        $this->assertCount(1, $tools);
        $tool = $tools[0];
        $this->assertSame('view_image', $tool->getName());
        $this->assertSame('View an image', $tool->getDescription());
        $this->assertFalse($tool->getMetadataValue('raw_arguments', false));

        // Flat provider schema: the DTO's object schema at the Tool root — no
        // parameter envelope, so the model passes DTO fields directly.
        $parameters = $tool->getParameters();
        $this->assertSame('object', $parameters['type']);
        $this->assertArrayNotHasKey('arguments', $parameters['properties']);
        $this->assertArrayHasKey('path', $parameters['properties']);
        $this->assertSame('string', $parameters['properties']['path']['type']);
        $this->assertSame(
            'Path to the image file (absolute, or relative to the working directory)',
            $parameters['properties']['path']['description'],
        );
        // The constructor requires path; its nullable, defaulted fields are optional.
        $this->assertSame(['path'], $parameters['required']);
        $this->assertFalse($parameters['additionalProperties']);
    }

    public function testGetToolsForMappedDtoWithSingleNestedObjectPropertyKeepsFlatRoot(): void
    {
        $handler = new class {
            public function __invoke(
                #[MapToolArguments]
                NestedObjectPropertyArgumentsDTO $arguments,
            ): string {
                return $arguments->filter->path;
            }
        };
        $registry = new ToolRegistry();
        $registry->registerTool(
            name: 'nested_filter',
            description: 'Nested filter',
            handler: $handler,
            promptLine: 'nested_filter: Nested',
        );

        $parameters = $this->createToolbox($registry)->getTools()[0]->getParameters();

        // A mapped DTO with one nested-object property must stay flat at the
        // Tool root. The old nested-envelope heuristic would reject this shape.
        $this->assertSame('object', $parameters['type']);
        $this->assertArrayHasKey('filter', $parameters['properties']);
        $this->assertSame('object', $parameters['properties']['filter']['type']);
        $this->assertArrayHasKey('path', $parameters['properties']['filter']['properties']);
        $this->assertArrayNotHasKey('required', $parameters);
    }

    public function testGetToolsAllowsNativeUnmappedParameterSchema(): void
    {
        $handler = new class {
            public function __invoke(ViewImageArgumentsDTO $arguments): string
            {
                return 'ok';
            }
        };
        $registry = new ToolRegistry();
        $registry->registerTool(
            name: 'view_image',
            description: 'View an image',
            handler: $handler,
            promptLine: 'view_image: View',
        );

        $parameters = $this->createToolbox($registry)->getTools()[0]->getParameters();

        $this->assertArrayHasKey('arguments', $parameters['properties']);
        $this->assertSame('object', $parameters['properties']['arguments']['type']);
    }

    public function testGetToolsSurfacesNativeInvalidMapToolArgumentsConfiguration(): void
    {
        $handler = new class {
            public function __invoke(
                #[MapToolArguments]
                ViewImageArgumentsDTO $arguments,
                string $extra,
            ): string {
                return 'ok';
            }
        };
        $registry = new ToolRegistry();
        $registry->registerTool(
            name: 'view_image',
            description: 'View an image',
            handler: $handler,
            promptLine: 'view_image: View',
        );

        $this->expectException(ToolConfigurationException::class);
        $this->expectExceptionMessage('Invalid #[MapToolArguments] usage');
        $this->createToolbox($registry)->getTools();
    }

    public function testGetToolsIncludesDynamicAfterPermanent(): void
    {
        $registry = new ToolRegistry();

        $registry->registerTool(
            name: 'perm',
            description: 'Permanent',
            parametersJsonSchema: [],
            handler: $this->dummyHandler('perm'),
            promptLine: 'perm',
        );
        $registry->addDynamicTool(
            name: 'dyn',
            description: 'Dynamic',
            parametersJsonSchema: [],
            handler: $this->dummyHandler('dyn'),
        );

        $toolbox = $this->createToolbox($registry);
        $tools = $toolbox->getTools();

        $this->assertCount(2, $tools);
        $this->assertSame('perm', $tools[0]->getName());
        $this->assertSame('dyn', $tools[1]->getName());
    }

    public function testGetToolsPreservesOrder(): void
    {
        $registry = new ToolRegistry();

        $registry->registerTool(name: 'a', description: 'A', parametersJsonSchema: [], handler: $this->dummyHandler('a'), promptLine: 'a');
        $registry->registerTool(name: 'b', description: 'B', parametersJsonSchema: [], handler: $this->dummyHandler('b'), promptLine: 'b');
        $registry->registerTool(name: 'c', description: 'C', parametersJsonSchema: [], handler: $this->dummyHandler('c'), promptLine: 'c');

        $toolbox = $this->createToolbox($registry);
        $names = array_map(static fn ($t) => $t->getName(), $toolbox->getTools());

        $this->assertSame(['a', 'b', 'c'], $names);
    }

    /* ───────── execute(): raw-array tools ───────── */

    public function testExecuteCallsRawHandlerWithFlatArguments(): void
    {
        $registry = new ToolRegistry();
        $handler = $this->capturingHandler();

        $registry->registerTool(
            name: 'search',
            description: 'Search',
            parametersJsonSchema: [],
            handler: $handler,
            promptLine: 'search: Search',
        );

        $toolbox = $this->createToolbox($registry);
        $toolCall = new ToolCall('call-1', 'search', ['query' => 'hello']);

        $result = $toolbox->execute($toolCall);

        $this->assertSame('ok', $result->getResult());
        $this->assertSame(['query' => 'hello'], $handler->lastArgs);
    }

    public function testExecuteForDynamicTool(): void
    {
        $registry = new ToolRegistry();

        $registry->addDynamicTool(
            name: 'fg_tool',
            description: 'Fg tool',
            parametersJsonSchema: [],
            handler: $this->dummyHandler('dynamic result'),
        );

        $toolbox = $this->createToolbox($registry);
        $result = $toolbox->execute(new ToolCall('call-2', 'fg_tool', []));

        $this->assertSame('dynamic result', $result->getResult());
    }

    public function testExecuteThrowsToolNotFoundException(): void
    {
        $registry = new ToolRegistry();
        $toolbox = $this->createToolbox($registry);

        $this->expectException(ToolNotFoundException::class);
        $toolbox->execute(new ToolCall('call-4', 'nonexistent', []));
    }

    /* ───────── execute(): typed DTO tools through native resolution ───────── */

    public function testExecuteResolvesDtoToolThroughNativeResolver(): void
    {
        $registry = new ToolRegistry();
        $handler = new class {
            public ?ViewImageArgumentsDTO $seen = null;

            public function __invoke(
                #[MapToolArguments]
                ViewImageArgumentsDTO $arguments,
            ): string {
                $this->seen = $arguments;

                return 'ok:'.$arguments->path;
            }
        };
        $registry->registerTool(
            name: 'view_image',
            description: 'View',
            handler: $handler,
            promptLine: 'view_image',
        );

        $toolbox = $this->createToolbox($registry);
        $result = $toolbox->execute(new ToolCall('call-dto', 'view_image', ['path' => 'img.png']));

        $this->assertSame('ok:img.png', $result->getResult());
        $this->assertInstanceOf(ViewImageArgumentsDTO::class, $handler->seen);
        $this->assertSame('img.png', $handler->seen->path);
    }

    public function testSnakeCaseProviderKeysDenormalizeToSnakeCaseDtoProperties(): void
    {
        $registry = new ToolRegistry();
        $handler = new class {
            public ?AgentRetrieveArgumentsDTO $seen = null;

            public function __invoke(
                #[MapToolArguments]
                AgentRetrieveArgumentsDTO $arguments,
            ): string {
                $this->seen = $arguments;

                return 'ok:'.$arguments->artifact_id;
            }
        };
        $registry->registerTool(
            name: 'agent_retrieve',
            description: 'Retrieve',
            handler: $handler,
            promptLine: 'agent_retrieve',
        );

        // Real resolver path with the app serializer stack (camel_case_to_snake_case
        // name converter) — no hand-written key mapping anywhere. Provider args
        // are flat; #[MapToolArguments] denormalizes the whole payload into the DTO.
        $toolbox = $this->createToolbox($registry, resolver: $this->createNameConverterResolver());
        $result = $toolbox->execute(new ToolCall('call-snake', 'agent_retrieve', ['artifact_id' => 'agent_abc', 'limit' => 5]));

        $this->assertSame('ok:agent_abc', $result->getResult());
        $this->assertInstanceOf(AgentRetrieveArgumentsDTO::class, $handler->seen);
        $this->assertSame('agent_abc', $handler->seen->artifact_id);
        $this->assertNull($handler->seen->agent_run_id);
        $this->assertSame(5, $handler->seen->limit);
    }

    public function testUnknownArgumentsAreIgnoredByNativeResolver(): void
    {
        // Native Symfony AI behavior: unknown keys are not resolved onto the DTO.
        $registry = new ToolRegistry();
        $handler = new class {
            public function __invoke(
                #[MapToolArguments]
                ViewImageArgumentsDTO $arguments,
            ): string {
                return 'ok:'.$arguments->path;
            }
        };
        $registry->registerTool(name: 'view_image', description: 'View', handler: $handler, promptLine: 'view_image');

        $toolbox = $this->createToolbox($registry);
        $result = $toolbox->execute(new ToolCall('call-unknown', 'view_image', ['path' => 'a.png', 'extra' => true]));

        $this->assertSame('ok:a.png', $result->getResult());
    }

    /* ───────── Lifecycle events ───────── */

    public function testExecuteDispatchesNativeLifecycleEventsWithNativeArgumentShapes(): void
    {
        $registry = new ToolRegistry();
        $handler = $this->dummyHandler('evented result');
        $registry->registerTool(name: 'evented', description: 'Evented', parametersJsonSchema: [], handler: $handler, promptLine: 'evented');

        $dispatcher = new EventDispatcher();
        $events = [];
        $dispatcher->addListener(ToolCallRequested::class, static function (ToolCallRequested $event) use (&$events): void {
            $events[] = ['requested', $event->getToolCall()->getName(), $event->getDefinition()->getName()];
        });
        $dispatcher->addListener(ToolCallArgumentsResolved::class, static function (ToolCallArgumentsResolved $event) use (&$events, $handler): void {
            $events[] = ['arguments_resolved', $event->getTool() === $handler, $event->getArguments()];
        });
        $dispatcher->addListener(ToolCallSucceeded::class, static function (ToolCallSucceeded $event) use (&$events, $handler): void {
            $events[] = ['succeeded', $event->getTool() === $handler, $event->getArguments(), $event->getResult()->getResult()];
        });

        $toolbox = $this->createToolbox($registry, $dispatcher);
        $result = $toolbox->execute(new ToolCall('call-events', 'evented', ['query' => 'hello']));

        $this->assertSame('evented result', $result->getResult());
        $this->assertSame([
            ['requested', 'evented', 'evented'],
            // Native #[MapToolArguments] maps the flat provider args onto the DTO.
            ['arguments_resolved', true, ['arguments' => ['query' => 'hello']]],
            // Succeeded carries the native resolved argument shape.
            ['succeeded', true, ['arguments' => ['query' => 'hello']], 'evented result'],
        ], $events);
    }

    public function testTypedToolRequestedSeesFlatArgsAndResolvedCarriesDto(): void
    {
        $registry = new ToolRegistry();
        $handler = new class {
            public function __invoke(
                #[MapToolArguments]
                ViewImageArgumentsDTO $arguments,
            ): string {
                return 'ok';
            }
        };
        $registry->registerTool(name: 'view_image', description: 'View', handler: $handler, promptLine: 'view_image');

        $dispatcher = new EventDispatcher();
        $events = [];
        $dispatcher->addListener(ToolCallRequested::class, static function (ToolCallRequested $event) use (&$events): void {
            $events[] = ['requested', $event->getToolCall()->getArguments()];
        });
        $dispatcher->addListener(ToolCallArgumentsResolved::class, static function (ToolCallArgumentsResolved $event) use (&$events): void {
            $events[] = ['resolved', $event->getArguments()];
        });

        $toolbox = $this->createToolbox($registry, $dispatcher);
        $toolbox->execute(new ToolCall('call-typed', 'view_image', ['path' => 'img.png']));

        // ToolCallRequested sees the flat provider args before resolution.
        $this->assertSame(['requested', ['path' => 'img.png']], $events[0]);
        // ToolCallArgumentsResolved carries the resolved DTO parameter map.
        $this->assertSame('resolved', $events[1][0]);
        $this->assertArrayHasKey('arguments', $events[1][1]);
        $this->assertInstanceOf(ViewImageArgumentsDTO::class, $events[1][1]['arguments']);
        $this->assertSame('img.png', $events[1][1]['arguments']->path);
    }

    public function testToolCallRequestedCanDenyAndSkipHandler(): void
    {
        $registry = new ToolRegistry();
        $handler = $this->countingHandler('should not run');
        $registry->registerTool(name: 'guarded', description: 'Guarded', parametersJsonSchema: [], handler: $handler, promptLine: 'guarded');

        $dispatcher = new EventDispatcher();
        $events = [];
        $dispatcher->addListener(ToolCallRequested::class, static function (ToolCallRequested $event) use (&$events): void {
            $events[] = 'requested';
            $event->deny('blocked by listener');
        });
        $dispatcher->addListener(ToolCallArgumentsResolved::class, static function () use (&$events): void {
            $events[] = 'arguments_resolved';
        });

        $toolbox = $this->createToolbox($registry, $dispatcher);
        $result = $toolbox->execute(new ToolCall('call-denied', 'guarded', []));

        $this->assertSame('blocked by listener', $result->getResult());
        $this->assertSame(0, $handler->calls);
        $this->assertSame(['requested'], $events);
    }

    public function testToolCallRequestedCanReplaceResultAndSkipHandler(): void
    {
        $registry = new ToolRegistry();
        $handler = $this->countingHandler('should not run');
        $registry->registerTool(name: 'replaceable', description: 'Replaceable', parametersJsonSchema: [], handler: $handler, promptLine: 'replaceable');

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(ToolCallRequested::class, static function (ToolCallRequested $event): void {
            $event->setResult(new ToolResult($event->getToolCall(), ['replaced' => true]));
        });

        $toolbox = $this->createToolbox($registry, $dispatcher);
        $result = $toolbox->execute(new ToolCall('call-replaced', 'replaceable', []));

        $this->assertSame(['replaced' => true], $result->getResult());
        $this->assertSame(0, $handler->calls);
    }

    public function testHandlerRuntimeExceptionDispatchesFailedEventAndIsWrapped(): void
    {
        $registry = new ToolRegistry();
        $exception = new \RuntimeException('boom');
        $handler = new class($exception) {
            public function __construct(
                private readonly \RuntimeException $exception,
            ) {
            }

            public function __invoke(array $arguments): mixed
            {
                throw $this->exception;
            }
        };
        $registry->registerTool(name: 'failing', description: 'Failing', parametersJsonSchema: [], handler: $handler, promptLine: 'failing');

        $dispatcher = new EventDispatcher();
        $failedEvent = null;
        $dispatcher->addListener(ToolCallFailed::class, static function (ToolCallFailed $event) use (&$failedEvent): void {
            $failedEvent = $event;
        });

        $toolbox = new FaultTolerantToolbox($this->createToolbox($registry, $dispatcher));
        try {
            $toolbox->execute(new ToolCall('call-failed', 'failing', ['path' => 'x']));
            $this->fail('Expected ToolCallException with actionable handler cause');
        } catch (ToolCallException $caught) {
            $this->assertSame('RuntimeException: boom', $caught->getMessage());
            $this->assertFalse($caught->retryable());
            $this->assertSame($exception, $caught->getPrevious());
        }
        $this->assertInstanceOf(ToolCallFailed::class, $failedEvent);
        $this->assertSame($handler, $failedEvent->getTool());
        $this->assertSame('failing', $failedEvent->getDefinition()->getName());
        $this->assertSame($exception, $failedEvent->getException());
    }

    public function testHandlerToolCallExceptionSurvivesFaultTolerantToolbox(): void
    {
        $registry = new ToolRegistry();
        $exception = new ToolCallException('Something went wrong', retryable: true, hint: 'Try again with different input');
        $handler = new class($exception) {
            public function __construct(
                private readonly ToolCallException $exception,
            ) {
            }

            public function __invoke(array $arguments): mixed
            {
                throw $this->exception;
            }
        };
        $registry->registerTool(name: 'failing', description: 'Failing', parametersJsonSchema: [], handler: $handler, promptLine: 'failing');

        $dispatcher = new EventDispatcher();
        $failedEvent = null;
        $dispatcher->addListener(ToolCallFailed::class, static function (ToolCallFailed $event) use (&$failedEvent): void {
            $failedEvent = $event;
        });

        $toolbox = new FaultTolerantToolbox($this->createToolbox($registry, $dispatcher));

        try {
            $toolbox->execute(new ToolCall('call-failing', 'failing', ['path' => 'x']));
            $this->fail('Expected the ToolCallException to propagate unchanged.');
        } catch (ToolCallException $caught) {
            // FaultTolerantToolbox only converts ToolExecutionExceptionInterface, so
            // ToolCallException must reach ToolExecutor with full fidelity.
            $this->assertSame($exception, $caught);
            $this->assertSame('Something went wrong', $caught->getMessage());
            $this->assertTrue($caught->retryable());
            $this->assertSame('Try again with different input', $caught->hint());
        }

        $this->assertSame($exception, $failedEvent?->getException());
    }

    /* ───────── Fault tolerance for invalid arguments ───────── */

    public function testMissingMandatoryArgumentPreservesNativeFailure(): void
    {
        $registry = new ToolRegistry();
        $handler = new class {
            public function __invoke(
                #[MapToolArguments]
                ViewImageArgumentsDTO $arguments,
            ): string {
                return 'nope';
            }
        };
        $registry->registerTool(name: 'view_image', description: 'View', handler: $handler, promptLine: 'view_image');

        // A required constructor parameter is missing before DTO validation
        // can run. The resolver preserves the field name in the error.
        $toolbox = $this->createToolbox($registry);
        try {
            $toolbox->execute(new ToolCall('call-missing', 'view_image', []));
            $this->fail('Expected native argument failure for the missing path.');
        } catch (InvalidToolCallArgumentsException $e) {
            $this->assertStringContainsString('path', $e->getMessage());
        }
    }

    public function testDtoConstraintViolationBecomesFaultTolerantResultWithViolations(): void
    {
        $registry = new ToolRegistry();
        $handler = new class {
            public function __invoke(
                #[MapToolArguments]
                ViewImageArgumentsDTO $arguments,
            ): string {
                return 'nope';
            }
        };
        $registry->registerTool(name: 'view_image', description: 'View', handler: $handler, promptLine: 'view_image');

        // Production wires ValidateToolCallArgumentsListener on the app dispatcher
        // (config/services.yaml) with the container validator (service-aware
        // constraint validator factory); mirror both here.
        $validator = (new ValidatorBuilder())
            ->enableAttributeMapping()
            ->getValidator();

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(ToolCallArgumentsResolved::class, new ValidateToolCallArgumentsListener($validator));

        $toolbox = new FaultTolerantToolbox($this->createToolbox($registry, $dispatcher));
        $result = $toolbox->execute(new ToolCall('call-blank', 'view_image', ['path' => ' ']));

        // ValidateToolCallArgumentsListener rejects the DTO; the violations
        // are stringified into the model-visible result.
        $message = (string) $result->getResult();
        $this->assertStringContainsString('The "path" argument is required and must be a non-empty string.', $message);
    }

    public function testDenormalizerFailurePreservesNativeExceptionChain(): void
    {
        $registry = new ToolRegistry();
        $registry->registerTool(
            name: 'fragile',
            description: 'Fragile',
            handler: new class {
                public function __invoke(
                    #[MapToolArguments]
                    FragileCountArgumentsDTO $arguments,
                ): string {
                    return 'count:'.$arguments->count;
                }
            },
            promptLine: 'fragile',
        );

        // Native failures retain the serializer cause for executor diagnostics.
        $toolbox = $this->createToolbox($registry);

        try {
            $toolbox->execute(new ToolCall('call-fragile', 'fragile', ['count' => 'abc']));
            $this->fail('Expected native argument failure with the denormalization message.');
        } catch (InvalidToolCallArgumentsException $e) {
            $this->assertStringContainsString('The type of the "count" attribute for class "Ineersa\CodingAgent\Tests\Tool\FragileCountArgumentsDTO" must be one of "int" ("string" given).', $e->getMessage());
            $this->assertInstanceOf(NotNormalizableValueException::class, $e->getPrevious());
        }
    }

    /* ───────── Visibility filtering (excluded/allowlist) ───────── */

    public function testDisabledForkIsHiddenAndNotCallableWithoutDisablingSubagents(): void
    {
        $registry = new ToolRegistry();
        $handler = $this->countingHandler('should not run');
        foreach (['fork', 'subagent', 'agent_resume', 'code_mode'] as $name) {
            $registry->registerTool(
                name: $name,
                description: $name,
                parametersJsonSchema: [],
                handler: $handler,
                promptLine: $name,
                promptGuidelines: ['Guidance for '.$name],
            );
        }

        $filters = new ToolFilterRuntimeConfig();
        $filters->applyFromCli('fork,subagent,agent_resume', '', $registry);

        $this->assertSame(['subagent', 'agent_resume'], $registry->activeToolNames());
        $this->assertSame(['subagent', 'agent_resume'], $registry->permanentToolLines());
        $this->assertSame(['subagent', 'agent_resume'], array_keys($registry->permanentGuidelinesByTool()));

        try {
            $this->createToolbox($registry)->execute(new ToolCall('call-fork', 'fork', []));
            $this->fail('Expected ToolNotFoundException.');
        } catch (ToolNotFoundException) {
            $this->assertSame(0, $handler->calls);
        }
    }

    public function testExecuteThrowsToolNotFoundExceptionForExcludedTool(): void
    {
        $registry = new ToolRegistry();
        $handler = $this->countingHandler('should not run');

        $registry->registerTool(name: 'bash', description: 'Bash', parametersJsonSchema: [], handler: $handler, promptLine: 'bash: Shell');
        $registry->setExcludedToolNames(['bash']);

        // Excluded tool must remain invisible to active listings
        $this->assertSame([], $registry->activeToolNames());

        $toolbox = $this->createToolbox($registry);

        try {
            $toolbox->execute(new ToolCall('call-excluded', 'bash', []));
            $this->fail('Expected ToolNotFoundException.');
        } catch (ToolNotFoundException) {
            // Handler must NOT be invoked
            $this->assertSame(0, $handler->calls);
        }
    }

    public function testExecuteThrowsToolNotFoundExceptionForAllowlistFilteredTool(): void
    {
        $registry = new ToolRegistry();
        $handler = $this->countingHandler('should not run');

        $registry->registerTool(name: 'bash', description: 'Bash', parametersJsonSchema: [], handler: $handler, promptLine: 'bash: Shell');
        $registry->registerTool(name: 'read', description: 'Read', parametersJsonSchema: [], handler: $this->dummyHandler('ok'), promptLine: 'read: Read');

        // Only 'read' is allowed
        $registry->setAllowedToolNames(['read']);

        $this->assertSame(['read'], $registry->activeToolNames());

        $toolbox = $this->createToolbox($registry);

        // 'bash' is registered but not in the allowlist
        try {
            $toolbox->execute(new ToolCall('call-allowlisted', 'bash', []));
            $this->fail('Expected ToolNotFoundException.');
        } catch (ToolNotFoundException) {
            // Handler must NOT be invoked
            $this->assertSame(0, $handler->calls);
        }
    }

    public function testExecuteStillWorksForAllowedToolInAllowlist(): void
    {
        $registry = new ToolRegistry();
        $handler = $this->dummyHandler('allowlisted result');

        $registry->registerTool(name: 'read', description: 'Read', parametersJsonSchema: [], handler: $handler, promptLine: 'read: Read');
        $registry->registerTool(name: 'bash', description: 'Bash', parametersJsonSchema: [], handler: $this->dummyHandler('should not be called'), promptLine: 'bash: Shell');

        $registry->setAllowedToolNames(['read']);

        $toolbox = $this->createToolbox($registry);
        $result = $toolbox->execute(new ToolCall('call-allowed', 'read', []));

        $this->assertSame('allowlisted result', $result->getResult());
    }

    /* ───────── Rewrite phase ───────── */

    public function testRewriteHookMutatesArgumentsBeforeNativeExecution(): void
    {
        $registry = new ToolRegistry();
        $handler = $this->capturingHandler();
        $registry->registerTool(name: 'bash', description: 'Bash', parametersJsonSchema: [], handler: $handler, promptLine: 'bash');

        $rewriteProvider = $this->stubRewriteProvider('bash', [
            new readonly class implements ToolCallRewriteHookInterface {
                public function rewriteArguments(ToolCallContextDTO $context): ?array
                {
                    $args = $context->arguments;
                    $args['command'] = 'NO_COLOR=1 '.$args['command'];

                    return $args;
                }
            },
        ]);

        $toolbox = $this->createToolbox($registry, rewriteHookProvider: $rewriteProvider);
        $toolbox->execute(new ToolCall('call-rw-1', 'bash', ['command' => 'castor test']));

        $this->assertSame(['command' => 'NO_COLOR=1 castor test'], $handler->lastArgs);
    }

    public function testRewriteHookNullReturnLeavesArgsUnchanged(): void
    {
        $registry = new ToolRegistry();
        $handler = $this->capturingHandler();
        $registry->registerTool(name: 'bash', description: 'Bash', parametersJsonSchema: [], handler: $handler, promptLine: 'bash');

        $rewriteProvider = $this->stubRewriteProvider('bash', [
            new readonly class implements ToolCallRewriteHookInterface {
                public function rewriteArguments(ToolCallContextDTO $context): ?array
                {
                    return null; // no-op
                }
            },
        ]);

        $toolbox = $this->createToolbox($registry, rewriteHookProvider: $rewriteProvider);
        $toolbox->execute(new ToolCall('call-rw-2', 'bash', ['command' => 'castor test']));

        $this->assertSame(['command' => 'castor test'], $handler->lastArgs);
    }

    public function testRewriteHookEventSeesRewrittenArgs(): void
    {
        $registry = new ToolRegistry();
        $handler = $this->capturingHandler();
        $registry->registerTool(name: 'bash', description: 'Bash', parametersJsonSchema: [], handler: $handler, promptLine: 'bash');

        $rewriteProvider = $this->stubRewriteProvider('bash', [
            new readonly class implements ToolCallRewriteHookInterface {
                public function rewriteArguments(ToolCallContextDTO $context): ?array
                {
                    $args = $context->arguments;
                    $args['command'] = 'NO_COLOR=1 '.$args['command'];

                    return $args;
                }
            },
        ]);

        $dispatcher = new EventDispatcher();
        $requestedArgs = null;
        $dispatcher->addListener(ToolCallRequested::class, static function (ToolCallRequested $event) use (&$requestedArgs): void {
            $requestedArgs = $event->getToolCall()->getArguments();
        });

        $toolbox = $this->createToolbox($registry, $dispatcher, $rewriteProvider);
        $toolbox->execute(new ToolCall('call-rw-3', 'bash', ['command' => 'castor test']));

        // The native ToolCallRequested event must see the rewritten arguments.
        $this->assertSame(['command' => 'NO_COLOR=1 castor test'], $requestedArgs);
    }

    public function testMultipleRewriteHooksComposeLeftToRight(): void
    {
        $registry = new ToolRegistry();
        $handler = $this->capturingHandler();
        $registry->registerTool(name: 'bash', description: 'Bash', parametersJsonSchema: [], handler: $handler, promptLine: 'bash');

        $rewriteProvider = $this->stubRewriteProvider('bash', [
            new readonly class implements ToolCallRewriteHookInterface {
                public function rewriteArguments(ToolCallContextDTO $context): ?array
                {
                    $args = $context->arguments;
                    $args['prefix'] = ($args['prefix'] ?? '').'first|';

                    return $args;
                }
            },
            new readonly class implements ToolCallRewriteHookInterface {
                public function rewriteArguments(ToolCallContextDTO $context): ?array
                {
                    $args = $context->arguments;
                    $args['prefix'] = ($args['prefix'] ?? '').'second';

                    return $args;
                }
            },
        ]);

        $toolbox = $this->createToolbox($registry, rewriteHookProvider: $rewriteProvider);
        $toolbox->execute(new ToolCall('call-rw-4', 'bash', ['command' => 'test']));

        $this->assertSame(
            ['command' => 'test', 'prefix' => 'first|second'],
            $handler->lastArgs,
        );
    }

    public function testWildcardRewriteHookAppliesToAllTools(): void
    {
        $registry = new ToolRegistry();
        $handler = $this->capturingHandler();
        $registry->registerTool(name: 'bash', description: 'Bash', parametersJsonSchema: [], handler: $handler, promptLine: 'bash');

        $wildcardHook = new readonly class implements ToolCallRewriteHookInterface {
            public function rewriteArguments(ToolCallContextDTO $context): ?array
            {
                $args = $context->arguments;
                $args['injected'] = true;

                return $args;
            }
        };

        $rewriteProvider = new ExtensionHookRegistry();
        $rewriteProvider->addToolCallRewriteHook('*', $wildcardHook);

        $toolbox = $this->createToolbox($registry, rewriteHookProvider: $rewriteProvider);
        $toolbox->execute(new ToolCall('call-rw-5', 'bash', ['command' => 'test']));

        $this->assertSame(
            ['command' => 'test', 'injected' => true],
            $handler->lastArgs,
        );
    }

    public function testRewriteDoesNotRunForUnregisteredTool(): void
    {
        $registry = new ToolRegistry();
        $handler = $this->capturingHandler();
        $registry->registerTool(name: 'read', description: 'Read', parametersJsonSchema: [], handler: $handler, promptLine: 'read');

        $rewriteProvider = $this->stubRewriteProvider('bash', [
            new readonly class implements ToolCallRewriteHookInterface {
                public function rewriteArguments(ToolCallContextDTO $context): ?array
                {
                    $args = $context->arguments;
                    $args['rewritten'] = true;

                    return $args;
                }
            },
        ]);

        $toolbox = $this->createToolbox($registry, rewriteHookProvider: $rewriteProvider);
        $toolbox->execute(new ToolCall('call-rw-6', 'read', ['path' => 'x']));

        // Rewrite was registered for 'bash', not 'read' — args unchanged
        $this->assertSame(['path' => 'x'], $handler->lastArgs);
    }

    public function testRewriteWithoutRewriteProvider(): void
    {
        // Ensure backward compat: null provider doesn't break execution
        $registry = new ToolRegistry();
        $handler = $this->capturingHandler();
        $registry->registerTool(name: 'tool', description: 'Tool', parametersJsonSchema: [], handler: $handler, promptLine: 'tool');

        $toolbox = $this->createToolbox($registry, rewriteHookProvider: null);
        $toolbox->execute(new ToolCall('call-rw-7', 'tool', ['arg' => 'val']));

        $this->assertSame(['arg' => 'val'], $handler->lastArgs);
    }

    public function testRewriteOfDtoToolRewritesFlatArgumentsBeforeResolution(): void
    {
        $registry = new ToolRegistry();
        $handler = new class {
            public ?string $seen = null;

            public function __invoke(
                #[MapToolArguments]
                ViewImageArgumentsDTO $arguments,
            ): string {
                $this->seen = $arguments->path;

                return 'ok';
            }
        };
        $registry->registerTool(name: 'view_image', description: 'View', handler: $handler, promptLine: 'view_image');

        $rewriteProvider = $this->stubRewriteProvider('view_image', [
            new readonly class implements ToolCallRewriteHookInterface {
                public function rewriteArguments(ToolCallContextDTO $context): ?array
                {
                    return ['path' => 'rewritten.png'];
                }
            },
        ]);

        $toolbox = $this->createToolbox($registry, rewriteHookProvider: $rewriteProvider);
        $result = $toolbox->execute(new ToolCall('call-rw-dto', 'view_image', ['path' => 'original.png']));

        $this->assertSame('ok', $result->getResult());
        // The rewritten flat args were resolved into the DTO before invoke.
        $this->assertSame('rewritten.png', $handler->seen);
    }

    public function testTypedFailureDeliversRewrittenFlatArgsAndCallIdToExtensionResultHook(): void
    {
        // Behavior-level proof of the failure path: a typed DTO tool fails
        // after a rewrite hook; the extension result hook must see the exact
        // rewritten flat provider arguments and the original tool call id
        // (previously recovered via cross-event WeakMap state keyed by Tool
        // definition; now carried by the app-owned ToolCallFailedEvent).
        $seen = null;
        $resultHook = new class($seen) implements ToolResultHookInterface {
            public function __construct(private mixed &$seen)
            {
            }

            public function onToolResult(ToolResultContextDTO $context): ToolResultDecisionDTO
            {
                $this->seen = $context;

                return ToolResultDecisionDTO::keep();
            }
        };

        $hookRegistry = new ExtensionHookRegistry();
        $hookRegistry->addToolResultHook($resultHook);

        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new ExtensionToolHookEventSubscriber($hookRegistry, '/tmp', new ToolResponseNormalizer(new ToolResponseRegistry([new McpToolResponseAdapter()]))));

        $registry = new ToolRegistry();
        $registry->registerTool(
            name: 'view_image',
            description: 'View',
            handler: new class {
                public function __invoke(
                    #[MapToolArguments]
                    ViewImageArgumentsDTO $arguments,
                ): string {
                    throw new ToolCallException('rejected at runtime');
                }
            },
            promptLine: 'view_image',
        );

        $rewriteProvider = $this->stubRewriteProvider('view_image', [
            new readonly class implements ToolCallRewriteHookInterface {
                public function rewriteArguments(ToolCallContextDTO $context): ?array
                {
                    return ['path' => 'rewritten.png'];
                }
            },
        ]);

        $toolbox = $this->createToolbox($registry, $dispatcher, $rewriteProvider);

        $this->expectException(ToolCallException::class);
        $toolbox->execute(new ToolCall('call-fail-hook', 'view_image', ['path' => 'original.png']));

        $this->assertNotNull($seen);
        $this->assertSame('call-fail-hook', $seen->toolCallId);
        $this->assertSame('view_image', $seen->toolName);
        $this->assertTrue($seen->isError);
        $this->assertSame(['path' => 'rewritten.png'], $seen->arguments);
        $this->assertSame(ToolCallException::class, $seen->details['error_type']);
        $this->assertSame('rejected at runtime', $seen->details['message']);
    }

    public function testNestedLegacyEnvelopeInputIsRejectedWithoutCompatibilityShim(): void
    {
        $registry = new ToolRegistry();
        $handler = new class {
            public function __invoke(
                #[MapToolArguments]
                ViewImageArgumentsDTO $arguments,
            ): string {
                return 'nope';
            }
        };
        $registry->registerTool(name: 'view_image', description: 'View', handler: $handler, promptLine: 'view_image');

        // Legacy {arguments: {...}} payloads are treated as ordinary flat input:
        // the unknown `arguments` key is ignored, so the required path is
        // missing when the native resolver constructs the DTO.
        $toolbox = $this->createToolbox($registry);
        try {
            $toolbox->execute(new ToolCall('call-legacy', 'view_image', ['arguments' => ['path' => 'img.png']]));
            $this->fail('Expected native argument failure for the missing path.');
        } catch (InvalidToolCallArgumentsException $e) {
            $this->assertStringContainsString('path', $e->getMessage());
        }
    }

    /* ───────── Extension-registered tools are the same path ───────── */

    public function testExecuteForExtensionRegisteredTool(): void
    {
        // Extension tools are registered through ExtensionToolRegistryBridge which
        // calls registerTool() on the same ToolRegistry. Verify the registry
        // path works with a direct registerTool() equivalent.
        $registry = new ToolRegistry();
        $handler = $this->dummyHandler('extension result');

        $registry->registerTool(
            name: 'ext_tool',
            description: 'Extension tool',
            parametersJsonSchema: [],
            handler: $handler,
            promptLine: 'ext_tool: Extension tool',
        );

        $toolbox = $this->createToolbox($registry);
        $result = $toolbox->execute(new ToolCall('call-5', 'ext_tool', ['foo' => 'bar']));

        $this->assertSame('extension result', $result->getResult());
    }

    /* ───────── Private helpers ───────── */

    /* ── Snapshot caching: registry revision → native Toolbox/Tool reuse ── */

    public function testGetToolsReturnsSameToolInstancesAcrossCalls(): void
    {
        $registry = new ToolRegistry();
        $registry->registerTool(name: 'read', description: 'Read', parametersJsonSchema: [], handler: $this->dummyHandler('r'), promptLine: 'read');
        $registry->addDynamicTool(name: 'mcp_x', description: 'X', parametersJsonSchema: ['type' => 'object'], handler: $this->dummyHandler('x'));
        $toolbox = $this->createToolbox($registry);

        $first = $toolbox->getTools();
        $second = $toolbox->getTools();

        $this->assertCount(2, $first);
        $this->assertSame($first, $second);
        $this->assertSame($first[0], $second[0]);
        $this->assertSame($first[1], $second[1]);
    }

    public function testGetToolsStaysStableAcrossNoOpRegistryMutations(): void
    {
        $registry = new ToolRegistry();
        $handler = $this->dummyHandler('x');
        $registry->registerTool(name: 'read', description: 'Read', parametersJsonSchema: [], handler: $this->dummyHandler('r'), promptLine: 'read');
        $registry->addDynamicTool(name: 'mcp_x', description: 'X', parametersJsonSchema: ['type' => 'object'], handler: $handler);
        $registry->setAllowedToolNames(['read', 'mcp_x']);
        $toolbox = $this->createToolbox($registry);

        $before = $toolbox->getTools();

        // No-op mutations must not invalidate the snapshot: identical dynamic
        // re-add, unknown removal, and re-applied visibility filters.
        $registry->addDynamicTool(name: 'mcp_x', description: 'X', parametersJsonSchema: ['type' => 'object'], handler: $handler);
        $registry->removeDynamicTool('unknown');
        $registry->setAllowedToolNames(['mcp_x', 'read']);

        $this->assertSame($before, $toolbox->getTools());
    }

    public function testGetToolsRefreshesAfterRegistryMutation(): void
    {
        $registry = new ToolRegistry();
        $registry->registerTool(name: 'read', description: 'Read', parametersJsonSchema: [], handler: $this->dummyHandler('r'), promptLine: 'read');
        $toolbox = $this->createToolbox($registry);

        $before = $toolbox->getTools();
        $this->assertCount(1, $before);

        $registry->addDynamicTool(name: 'mcp_x', description: 'X', parametersJsonSchema: ['type' => 'object'], handler: $this->dummyHandler('x'));
        $after = $toolbox->getTools();

        $this->assertCount(2, $after);
        // Metadata is memoized per definition: the unchanged permanent
        // definition keeps its metadata object; only the new dynamic
        // definition contributes a new entry.
        $this->assertSame($before[0], $after[0], 'Unchanged definitions must keep their cached metadata');
        $this->assertSame('mcp_x', $after[1]->getName());
    }

    public function testExecuteUsesReplacementDefinitionAfterDynamicReplace(): void
    {
        $registry = new ToolRegistry();
        $registry->addDynamicTool(name: 'mcp_x', description: 'X', parametersJsonSchema: ['type' => 'object'], handler: $this->dummyHandler('old'));
        $toolbox = $this->createToolbox($registry);

        // Warm the per-definition toolbox, then replace the dynamic tool
        // with a new handler (new definition identity).
        $this->assertSame('old', $toolbox->execute(new ToolCall('c1', 'mcp_x', []))->getResult());
        $registry->addDynamicTool(name: 'mcp_x', description: 'X', parametersJsonSchema: ['type' => 'object'], handler: $this->dummyHandler('new'));

        $this->assertSame('new', $toolbox->execute(new ToolCall('c2', 'mcp_x', []))->getResult());
    }

    public function testConsecutiveExecutesDispatchSameToolMetadataObjects(): void
    {
        $registry = new ToolRegistry();
        $registry->registerTool(name: 'read', description: 'Read', parametersJsonSchema: [], handler: $this->dummyHandler('r'), promptLine: 'read');

        $dispatcher = new EventDispatcher();
        $metadata = [];
        $dispatcher->addListener(ToolCallRequested::class, static function (ToolCallRequested $event) use (&$metadata): void {
            $metadata[] = $event->getDefinition();
        });

        $toolbox = $this->createToolbox($registry, $dispatcher);
        $toolbox->execute(new ToolCall('call-1', 'read', []));
        $toolbox->execute(new ToolCall('call-2', 'read', []));

        $this->assertCount(2, $metadata);
        $this->assertSame($metadata[0], $metadata[1], 'Both executes must share the cached native Toolbox metadata');
    }

    public function testExecuteReflectsDynamicToolAdditionWithoutStaleCache(): void
    {
        $registry = new ToolRegistry();
        $registry->registerTool(name: 'read', description: 'Read', parametersJsonSchema: [], handler: $this->dummyHandler('r'), promptLine: 'read');
        $toolbox = $this->createToolbox($registry);

        // Warm the snapshot, then mutate the registry.
        $toolbox->getTools();
        $registry->addDynamicTool(name: 'mcp_x', description: 'X', parametersJsonSchema: ['type' => 'object'], handler: $this->dummyHandler('x'));

        $names = array_map(static fn (Tool $tool): string => $tool->getName(), $toolbox->getTools());
        $this->assertSame(['read', 'mcp_x'], $names);

        $result = $toolbox->execute(new ToolCall('call-x', 'mcp_x', []));
        $this->assertSame('x', $result->getResult());
    }

    public function testExecuteReflectsDynamicToolRemovalWithoutStaleCache(): void
    {
        $registry = new ToolRegistry();
        $handler = $this->dummyHandler('x');
        $registry->registerTool(name: 'read', description: 'Read', parametersJsonSchema: [], handler: $this->dummyHandler('r'), promptLine: 'read');
        $registry->addDynamicTool(name: 'mcp_x', description: 'X', parametersJsonSchema: ['type' => 'object'], handler: $handler);
        $toolbox = $this->createToolbox($registry);

        $toolbox->execute(new ToolCall('call-x', 'mcp_x', []));
        $registry->removeDynamicTool('mcp_x');

        $this->assertCount(1, $toolbox->getTools());
        $this->expectException(ToolNotFoundException::class);
        $toolbox->execute(new ToolCall('call-x', 'mcp_x', []));
    }

    public function testGetToolsReflectsVisibilityChange(): void
    {
        $registry = new ToolRegistry();
        $registry->registerTool(name: 'read', description: 'Read', parametersJsonSchema: [], handler: $this->dummyHandler('r'), promptLine: 'read');
        $toolbox = $this->createToolbox($registry);

        $this->assertCount(1, $toolbox->getTools());

        $registry->setExcludedToolNames(['read']);
        $this->assertSame([], $toolbox->getTools());

        $registry->setExcludedToolNames([]);
        $this->assertCount(1, $toolbox->getTools());
    }

    public function testSameHandlerObjectRegisteredUnderTwoNames(): void
    {
        $registry = new ToolRegistry();
        $handler = new class {
            public function __invoke(array $arguments): string
            {
                return 'shared-handler:'.($arguments['which'] ?? '?');
            }
        };
        $registry->registerTool(name: 'shared_a', description: 'A', parametersJsonSchema: [], handler: $handler, promptLine: 'a');
        $registry->registerTool(name: 'shared_b', description: 'B', parametersJsonSchema: [], handler: $handler, promptLine: 'b');
        $toolbox = $this->createToolbox($registry);

        $tools = $toolbox->getTools();
        $this->assertCount(2, $tools);
        $this->assertSame(['shared_a', 'shared_b'], array_map(static fn (Tool $tool): string => $tool->getName(), $tools));

        $this->assertSame('shared-handler:a', $toolbox->execute(new ToolCall('c1', 'shared_a', ['which' => 'a']))->getResult());
        $this->assertSame('shared-handler:b', $toolbox->execute(new ToolCall('c2', 'shared_b', ['which' => 'b']))->getResult());
    }

    public function testTwoInstancesOfSameHandlerClassGetDistinctMetadata(): void
    {
        $registry = new ToolRegistry();
        $registry->registerTool(name: 'inst_a', description: 'A', parametersJsonSchema: [], handler: new RegistryBackedToolboxSharedClassHandler('a'), promptLine: 'a');
        $registry->registerTool(name: 'inst_b', description: 'B', parametersJsonSchema: [], handler: new RegistryBackedToolboxSharedClassHandler('b'), promptLine: 'b');
        $toolbox = $this->createToolbox($registry);

        $tools = $toolbox->getTools();
        $this->assertCount(2, $tools);
        $this->assertSame('inst_a', $tools[0]->getName());
        $this->assertSame('inst_b', $tools[1]->getName());

        // Each name must execute through its own instance, not the first
        // class match.
        $this->assertSame('tag:a', $toolbox->execute(new ToolCall('c1', 'inst_a', []))->getResult());
        $this->assertSame('tag:b', $toolbox->execute(new ToolCall('c2', 'inst_b', []))->getResult());
    }

    private function createToolbox(
        ToolRegistry $registry,
        ?EventDispatcher $dispatcher = null,
        ?ExtensionHookRegistry $rewriteHookProvider = null,
        ?ToolCallArgumentResolverInterface $resolver = null,
    ): RegistryBackedToolbox {
        return new RegistryBackedToolbox(
            registry: $registry,
            argumentResolver: new RawAwareToolCallArgumentResolver($resolver ?? new ToolCallArgumentResolver()),
            schemaFactory: NativeToolSchemaProbe::schemaFactory(),
            eventDispatcher: $dispatcher,
            rewriteHookProvider: $rewriteHookProvider,
        );
    }

    /**
     * Native resolver with the app serializer stack: camel_case_to_snake_case
     * name converter + property type extractors (same as the @serializer
     * service). createToolbox() wraps it in RawAwareToolCallArgumentResolver.
     */
    private function createNameConverterResolver(): ToolCallArgumentResolver
    {
        $propertyTypeExtractor = new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()]);

        return new ToolCallArgumentResolver(new Serializer([
            new DateTimeNormalizer(),
            new BackedEnumNormalizer(),
            new ObjectNormalizer(
                nameConverter: new CamelCaseToSnakeCaseNameConverter(),
                propertyTypeExtractor: $propertyTypeExtractor,
            ),
            new ArrayDenormalizer(),
        ]));
    }

    private function dummyHandler(mixed $result): object
    {
        return new class($result) {
            public function __construct(
                private readonly mixed $result,
            ) {
            }

            public function __invoke(array $arguments): mixed
            {
                return $this->result;
            }
        };
    }

    private function countingHandler(mixed $result): object
    {
        return new class($result) {
            public int $calls = 0;

            public function __construct(
                private readonly mixed $result,
            ) {
            }

            public function __invoke(array $arguments): mixed
            {
                ++$this->calls;

                return $this->result;
            }
        };
    }

    /**
     * Handler that records the last arguments it was called with.
     */
    private function capturingHandler(): object
    {
        return new class {
            public ?array $lastArgs = null;

            public function __invoke(array $arguments): mixed
            {
                $this->lastArgs = $arguments;

                return 'ok';
            }
        };
    }

    /**
     * @param list<ToolCallRewriteHookInterface> $hooks
     */
    private function stubRewriteProvider(string $toolName, array $hooks): ExtensionHookRegistry
    {
        $registry = new ExtensionHookRegistry();
        foreach ($hooks as $hook) {
            $registry->addToolCallRewriteHook($toolName, $hook);
        }

        return $registry;
    }
}

/**
 * Named handler double so two distinct instances share one handler class
 * (anonymous classes are always distinct classes, which would not exercise
 * the same-class metadata routing).
 */
final class RegistryBackedToolboxSharedClassHandler
{
    public function __construct(
        private readonly string $tag,
    ) {
    }

    public function __invoke(array $arguments = []): string
    {
        return 'tag:'.$this->tag;
    }
}

/**
 * Nested object property used to prove mapped flat schemas may contain one
 * nested-object field without being mistaken for an unmapped envelope.
 */
final class NestedObjectFilterDTO
{
    public function __construct(
        public readonly string $path = '',
    ) {
    }
}

final class NestedObjectPropertyArgumentsDTO
{
    public function __construct(
        public readonly NestedObjectFilterDTO $filter = new NestedObjectFilterDTO(),
    ) {
    }
}

/**
 * DTO double with a scalar property so denormalization type failures
 * (NotNormalizableValueException) stay testable through the typed path.
 */
final class FragileCountArgumentsDTO
{
    public int $count = 0;
}
