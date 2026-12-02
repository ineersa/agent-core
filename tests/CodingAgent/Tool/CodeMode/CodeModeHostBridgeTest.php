<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Tool\CodeMode;

use Amp\DeferredFuture;
use Amp\TimeoutCancellation;
use Ineersa\AgentCore\Application\Handler\ToolBatchCollector;
use Ineersa\AgentCore\Application\Handler\ToolExecutionResultStore;
use Ineersa\AgentCore\Application\Tool\StackToolExecutionContextAccessor;
use Ineersa\AgentCore\Application\Tool\ToolContext;
use Ineersa\AgentCore\Contract\DTO\RunOperationalStatusDTO;
use Ineersa\AgentCore\Contract\EventStoreInterface;
use Ineersa\AgentCore\Contract\Hook\NullCancellationToken;
use Ineersa\AgentCore\Contract\RunOperationalStatusReaderInterface;
use Ineersa\AgentCore\Contract\Tool\DeferredToolCompletionRepositoryInterface;
use Ineersa\AgentCore\Contract\Tool\ToolBatchStoreInterface;
use Ineersa\AgentCore\Contract\Tool\ToolCallException;
use Ineersa\AgentCore\Contract\Tool\ToolExecutorInterface;
use Ineersa\AgentCore\Contract\Tool\ToolPayloadStoreInterface;
use Ineersa\AgentCore\Contract\Tool\ToolSetResolverInterface;
use Ineersa\AgentCore\Domain\Message\ExecuteToolCall;
use Ineersa\AgentCore\Domain\Run\RunState;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\AgentCore\Domain\Tool\DeferredToolCompletionOutcome;
use Ineersa\AgentCore\Tests\Support\TestToolBatchRegistration;
use Ineersa\CodingAgent\Agent\Artifact\AgentArtifactKindEnum;
use Ineersa\CodingAgent\Agent\Artifact\AgentArtifactRegistry;
use Ineersa\CodingAgent\Extension\Builtin\Scheduling\SchedulingExtension;
use Ineersa\CodingAgent\Extension\ExtensionHookRegistry;
use Ineersa\CodingAgent\Extension\ExtensionToolInvoker;
use Ineersa\CodingAgent\Extension\ExtensionToolRegistryBridge;
use Ineersa\CodingAgent\Mcp\Catalog\McpServerCatalogEntryDTO;
use Ineersa\CodingAgent\Mcp\Catalog\McpServerCatalogStatusEnum;
use Ineersa\CodingAgent\Mcp\Catalog\McpToolCatalogDTO;
use Ineersa\CodingAgent\Mcp\Catalog\McpToolCatalogStoreInterface;
use Ineersa\CodingAgent\Mcp\Catalog\McpToolDefinitionDTO;
use Ineersa\CodingAgent\Mcp\Client\McpConnectionManagerInterface;
use Ineersa\CodingAgent\Repository\RunOperationalProjectionRepository;
use Ineersa\CodingAgent\Runtime\Controller\CodeModeTerminalObserver;
use Ineersa\CodingAgent\Runtime\Messenger\FiberMessageExecutionStrategy;
use Ineersa\CodingAgent\Runtime\Messenger\LlmFiberConsumeCommand;
use Ineersa\CodingAgent\Runtime\Messenger\LlmFiberConsumeWaitSubscriber;
use Ineersa\CodingAgent\Runtime\Messenger\SessionSqliteQueueBrokerSupervisor;
use Ineersa\CodingAgent\Runtime\Messenger\SessionSqliteQueuePaths;
use Ineersa\CodingAgent\Runtime\Process\AppExecutableLocator;
use Ineersa\CodingAgent\Runtime\Process\RuntimeProcessConfig;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Session\SessionToolPayloadStore;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use Ineersa\CodingAgent\Tool\Arguments\CodeModeArgumentsDTO;
use Ineersa\CodingAgent\Tool\CodeMode\CodeModeDiagnosticsToolResultProcessor;
use Ineersa\CodingAgent\Tool\CodeMode\CodeModeProcessOwner;
use Ineersa\CodingAgent\Tool\CodeMode\CodeModeReplyTransportFactory;
use Ineersa\CodingAgent\Tool\CodeMode\CodeModeStandaloneRepliesService;
use Ineersa\CodingAgent\Tool\CodeMode\CodeModeTerminalIdentity;
use Ineersa\CodingAgent\Tool\CodeMode\CodeModeTerminalReportHandler;
use Ineersa\CodingAgent\Tool\CodeMode\DTO\CodeModeCallRequestDTO;
use Ineersa\CodingAgent\Tool\CodeMode\DTO\CodeModeTerminalReportDTO;
use Ineersa\CodingAgent\Tool\CodeModeTool;
use Ineersa\CodingAgent\Tool\OutputCap;
use Ineersa\CodingAgent\Tool\OutputCapToolResultProcessor;
use Ineersa\CodingAgent\Tool\ToolRegistry;
use Ineersa\Hatfield\ExtensionApi\Exec\ExecInterface;
use Ineersa\Hatfield\ExtensionApi\Exec\ExecResultDTO;
use Ineersa\Hatfield\ExtensionApi\ExtensionApiInterface;
use Ineersa\Hatfield\ExtensionApi\Lifecycle\AfterSessionStartHookContextDTO;
use Ineersa\Hatfield\ExtensionApi\Tool\DTO\ToolResponseDTO;
use Ineersa\Hatfield\ExtensionApi\Tool\ExtensionToolHandlerInterface;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolCallContextDTO;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolCallRewriteHookInterface;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolInvocationContextDTO;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolInvocationRequestDTO;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolRegistrationDTO;
use Ineersa\HatfieldExt\ObservationalMemory\Query\OmQueryService;
use Ineersa\HatfieldExt\ObservationalMemory\Runtime\OmSettings;
use Ineersa\HatfieldExt\ObservationalMemory\Tool\OmToolRegistrationFactory;
use Ineersa\HatfieldExt\TaskWorkflow\Settings\TaskProjectResolver;
use Ineersa\HatfieldExt\TaskWorkflow\Tests\Support\TransitionFixture;
use Ineersa\HatfieldExt\TaskWorkflow\Tool\ReadTaskHandler;
use Ineersa\SqliteQueue\Client;
use Ineersa\SqliteQueue\Messenger\TransportFactory;
use Psr\Log\NullLogger;
use Revolt\EventLoop;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleSignalEvent;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\RoutableMessageBus;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Messenger\Worker;
use Symfony\Component\Process\Process;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;

/**
 * @covers \Ineersa\CodingAgent\Tool\CodeMode\CodeModeHostBridge
 *
 * @requires OS Linux
 */
final class CodeModeHostBridgeTest extends IsolatedKernelTestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmpDir = TestDirectoryIsolation::createOsTempDir('code-mode-bridge');
    }

    protected function tearDown(): void
    {
        TestDirectoryIsolation::removeDirectory($this->tmpDir);
        parent::tearDown();
    }

    public function testBrokerLaunchReturnsBeforeItsNestedRequestIsHandled(): void
    {
        $container = self::getContainer();
        $entry = \dirname(__DIR__, 4).'/bin/console';
        $locator = $this->createStub(AppExecutableLocator::class);
        $locator->method('path')->willReturn($entry);
        $locator->method('command')->willReturn([\PHP_BINARY, $entry]);
        $supervisor = new SessionSqliteQueueBrokerSupervisor(new NullLogger(), new RuntimeProcessConfig($locator, $this->tmpDir));
        $paths = SessionSqliteQueuePaths::forSession($this->tmpDir, 'code-mode-broker');
        $endpoint = 'HATFIELD_SQLITE_QUEUE_ENDPOINT';
        $previous = $_SERVER[$endpoint] ?? null;
        $runId = $this->prepareTopLevelRegistration('broker-launch');
        $owner = $container->get(CodeModeProcessOwner::class);
        $tasks = new TransitionFixture();
        $client = null;
        try {
            $supervisor->start($paths);
            $_SERVER[$endpoint] = $paths->endpointPath;
            $bridge = $container->get(ExtensionToolRegistryBridge::class);
            $bridge->registerTool(new ToolRegistrationDTO(
                name: 'read_task', description: 'Read offline GitHub task fixture.',
                parametersJsonSchema: ['type' => 'object', 'properties' => ['task' => ['type' => 'string'], 'artifact' => ['type' => 'string']], 'required' => ['task']],
                handler: new ReadTaskHandler($tasks->store, $tasks->states, $tasks->settings, new TaskProjectResolver($tasks, $tasks->workspace->root)),
            ));
            $memory = $this->offlineMemory($tasks->workspace->root);
            $bridge->registerTool(OmToolRegistrationFactory::search($memory));
            $bridge->registerTool(OmToolRegistrationFactory::recall($memory));
            $bridge->registerTool(new ToolRegistrationDTO('typed_null', 'Return a declared structured null.', ['type' => 'object'], new class implements ExtensionToolHandlerInterface {
                public function __invoke(array $arguments): ToolResponseDTO
                {
                    return new ToolResponseDTO(content: [['type' => 'text', 'text' => 'nothing stored']]);
                }
            }, outputSchema: ['type' => 'null']));
            $bridge->registerTool(new ToolRegistrationDTO('native_response', 'Exercise registered DTO results.', [
                'type' => 'object', 'properties' => ['kind' => ['type' => 'string']], 'required' => ['kind'],
            ], new class implements ExtensionToolHandlerInterface {
                public function __invoke(array $arguments): ToolResponseDTO
                {
                    return match ($arguments['kind']) {
                        'text' => new ToolResponseDTO(content: [['type' => 'text', 'text' => 'one'], ['type' => 'text', 'text' => 'two']]),
                        'mixed' => new ToolResponseDTO(content: [['type' => 'text', 'text' => 'caption'], ['type' => 'image', 'data' => 'fixture']]),
                        'empty' => new ToolResponseDTO(),
                        'map' => new ToolResponseDTO(content: [['type' => 'text', 'text' => 'not the value']], structuredContent: []),
                        'error' => new ToolResponseDTO(content: [['type' => 'text', 'text' => 'actual content diagnostic']], isError: true),
                        default => throw new \RuntimeException('actual execution diagnostic'),
                    };
                }
            }));
            $catalog = $container->get(McpToolCatalogStoreInterface::class);
            $catalog->write($runId, new McpToolCatalogDTO(runId: $runId, servers: [
                'fixture' => new McpServerCatalogEntryDTO('fixture', 'stdio', McpServerCatalogStatusEnum::CONNECTED, tools: [
                    new McpToolDefinitionDTO('fixture_echo', 'fixture', 'echo', 'Echo fixture text', [
                        'type' => 'object', 'properties' => ['text' => ['type' => 'string']], 'required' => ['text'],
                    ], outputSchema: ['type' => 'object', 'properties' => ['value' => ['type' => 'string']], 'examples' => [new \stdClass(), [], (object) ['0' => (object) ['nested' => true]]]]),
                    new McpToolDefinitionDTO('fixture_empty', 'fixture', 'empty', 'Empty schema', [], outputSchema: []),
                    new McpToolDefinitionDTO('fixture_numeric', 'fixture', 'numeric', 'Numeric schema keys', [], outputSchema: ['0' => true]),
                ]),
                'denied' => new McpServerCatalogEntryDTO('denied', 'stdio', McpServerCatalogStatusEnum::CONNECTED, tools: [
                    new McpToolDefinitionDTO('denied_echo', 'denied', 'echo', 'Private fixture', []),
                ]),
            ]));
            $registry = $container->get(ToolRegistry::class);
            $this->assertNotContains('fixture_echo', $registry->activeToolNames());
            $client = Client::connect($paths->endpointPath);
            $accessor = $container->get(StackToolExecutionContextAccessor::class);
            $context = new ToolContext($runId, 1, 'broker-launch', 'code_mode', new NullCancellationToken(), 5, 0, null, stepId: 'code-mode-bridge-test-step', retainOutput: true, attachmentOwnerToolCallId: 'attachment-owner');
            $tool = $container->get(CodeModeTool::class);
            // Deliberately do not service the queue until the launcher has returned.
            $fixture = $this->tmpDir.'/nested-read.txt';
            file_put_contents($fixture, 'broker nested read');
            $otherFixture = $this->tmpDir.'/other-read.txt';
            $nestedBytes = str_repeat('distinct retained read', 60000)."\n";
            file_put_contents($otherFixture, $nestedBytes);
            $contended = $this->tmpDir.'/contended';
            $shutdownReady = $this->tmpDir.'/shutdown-ready';
            $shutdownRelease = $this->tmpDir.'/shutdown-release';
            $this->assertTrue(posix_mkfifo($shutdownRelease, 0600));
            $script = '$match = searchTools(" echo ")["matches"][0]; $definition = describeTool($match["name"]); $server = describeServer("fixture", 1);'
                .' if ($definition["inputSchema"]["required"] !== ["text"] || json_encode((object) $definition["outputSchema"], JSON_THROW_ON_ERROR) !== '.var_export('{"type":"object","properties":{"value":{"type":"string"}},"examples":[{},[],{"0":{"nested":true}}]}', true).' || $server["toolCount"] !== 3) { throw new LogicException("Incorrect MCP metadata"); }'
                .' $refuse = static function (string $op, array $args): string { try { hatfield_code_mode_broker_call($op, "fixture", $args); } catch (RuntimeException $error) { return $error->getMessage(); } throw new LogicException("Unexpected successful discovery request"); };'
                .' foreach ([["query"=>"echo","limit"=>0],["query"=>"echo","limit"=>101],["query"=>"  "],["query"=>["echo"]]] as $invalid) { if ($refuse("search_tools", $invalid) === "") { throw new LogicException("Missing validation diagnostic"); } }'
                .' if ($refuse("unknown_operation", []) !== "Invalid code-mode call request.") { throw new LogicException("Unknown discovery operation was not rejected"); }'
                .' foreach ([["describe_tool","name","denied_echo","MCP tool not available."],["describe_server","server","denied","MCP server not available."]] as [$op,$key,$denied,$expected]) { if ($refuse($op,[$key=>$denied]) !== $expected || $refuse($op,[$key=>"missing"]) !== $expected) { throw new LogicException("Discovery disclosed permission state"); } }'
                .' try { $mcp = tool($definition["name"], ["text" => "cold worker fixture"]); } catch (RuntimeException $error) { $mcp = $error->getMessage(); } try { tool("read", ["invalid list"]); } catch (RuntimeException $error) { $refusal = $error->getMessage(); }'
                .' $structured = tool("fixture_echo", ["text" => "structured-object"]);'
                .' try { tool("fixture_echo", ["text" => "structured-list"]); } catch (RuntimeException $error) { $schemaError = $error->getMessage(); }'
                .' try { tool("agent_cancel", ["artifact_id" => "unused"]); throw new LogicException("Nested agent_cancel was accepted"); } catch (RuntimeException $error) { if (!str_contains($error->getMessage(), "not supported inside code_mode")) { throw $error; } }'
                .' try { tool("code_mode", ["script" => "return 42;"]); } catch (RuntimeException $error) { $recursion = $error->getMessage(); }'
                .' $first = \Amp\async(static fn () => tool("read", ["path" => '.var_export($fixture, true).']));'
                .' $second = \Amp\async(static function () {'
                .' \Revolt\EventLoop::queue(static fn () => touch('.var_export($contended, true).'));'
                .' return tool("read", ["path" => '.var_export($otherFixture, true).']); });'
                .' register_shutdown_function(static function () { register_shutdown_function(static function () {'
                .' touch('.var_export($shutdownReady, true).'); file_get_contents('.var_export($shutdownRelease, true).'); echo "late-shutdown-diagnostics"; }); });'
                .' return [$refusal ?? null, $first->await(), $recursion ?? null, hash("sha256", $second->await()), str_repeat("x", 1100000), $mcp, strlen($structured["structuredContent"]["data"]), $schemaError ?? null];';
            $container->get(ExtensionHookRegistry::class)->addToolCallRewriteHook('code_mode', new class implements ToolCallRewriteHookInterface {
                public function rewriteArguments(ToolCallContextDTO $context): ?array
                {
                    return array_replace($context->arguments, ['timeout_seconds' => 30]);
                }
            });
            $toolbox = $container->get(ToolboxInterface::class);
            $outcome = $accessor->with($context, static fn () => $toolbox->execute(new ToolCall('broker-launch', 'code_mode', ['script' => $script, 'timeout_seconds' => 90]))->getResult());
            $this->assertInstanceOf(DeferredToolCompletionOutcome::class, $outcome);
            $this->assertTrue($client->wait('code_mode_requests', 3000));
            $newTransport = static fn () => (new TransportFactory())->createTransport(
                $paths->transportDsns()['HATFIELD_CODE_MODE_REQUESTS_TRANSPORT_DSN'],
                [],
                $container->get('messenger.transport.symfony_serializer'),
            );
            $execution = $container->get('agent.execution.bus');
            $bus = new RoutableMessageBus(new ServiceLocator(['agent.execution.bus' => static fn () => $execution]), $execution);
            $consume = function (int $count, array $receivers = []) use ($newTransport, $bus, $container, $runId, $outcome): array {
                $events = new EventDispatcher();
                $handled = [];
                $worker = new Worker($receivers + ['code_mode_requests' => $newTransport()], $bus, $events, messageExecutionStrategy: new FiberMessageExecutionStrategy($bus, 1));
                $events->addListener(WorkerMessageHandledEvent::class, static function (WorkerMessageHandledEvent $event) use (&$handled, $worker, $count): void {
                    $handled[] = $event->getEnvelope()->getMessage();
                    if (\count($handled) === $count) {
                        $worker->stop();
                    }
                });
                $events->addListener(WorkerMessageFailedEvent::class, static function ($event): void {
                    throw $event->getThrowable();
                });
                $deadline = hrtime(true) + 3_000_000_000;
                $events->addListener(WorkerRunningEvent::class, static function (WorkerRunningEvent $event) use ($deadline): void {
                    if (hrtime(true) >= $deadline) {
                        $event->getWorker()->stop();
                    } elseif ($event->isWorkerIdle()) {
                        \Amp\delay(0.01);
                    }
                });
                $worker->run(['fetch_size' => 1, 'sleep' => 0]);
                if (\count($handled) !== $count) {
                    $payloads = $container->get(SessionToolPayloadStore::class);
                    $reference = $payloads->findFirstResult(CodeModeTerminalIdentity::forInvocation($runId, $outcome->deferredId));
                    $this->fail(null === $reference ? 'Missing expected broker requests and terminal result.' : ($payloads->read($reference)->result['error'] ?? 'Missing expected broker requests.'));
                }

                return $handled;
            };
            [0 => $_, 1 => $search, 2 => $describe, 3 => $server, 13 => $mcpRequest, 14 => $invalidRequest, 17 => $outerRequest] = $consume(18);
            $this->assertSame('search_tools', $search->operation);
            $this->assertSame('describe_tool', $describe->operation);
            $this->assertSame('describe_server', $server->operation);
            $this->assertSame('fixture_echo', $mcpRequest->name);
            $this->assertSame(['text' => 'cold worker fixture'], $mcpRequest->arguments);
            $this->assertSame('read', $invalidRequest->name);
            $this->assertSame(['invalid list'], $invalidRequest->arguments);
            $this->assertSame('code_mode', $outerRequest->name);
            // Do not handle either read until both Fibers entered tool(). The
            // queued marker runs only once the second Fiber has yielded.
            $deadline = hrtime(true) + 3_000_000_000;
            while (!is_file($contended) && hrtime(true) < $deadline) {
                \Amp\delay(0.01);
            }
            $this->assertFileExists($contended);
            [$readRequest] = $consume(2);
            $this->assertInstanceOf(CodeModeCallRequestDTO::class, $invalidRequest);
            $this->assertInstanceOf(CodeModeCallRequestDTO::class, $outerRequest);
            $this->assertInstanceOf(CodeModeCallRequestDTO::class, $readRequest);
            $this->assertSame($outcome->deferredId, $outerRequest->invocationId);
            $this->assertSame($outcome->deferredId, $readRequest->invocationId);
            $this->assertSame($outcome->deferredId, $readRequest->rootId);
            $record = $owner->invocation($runId, $readRequest->invocationId);
            $this->assertNotNull($record);
            $this->assertSame(['explicitTimeout' => 30, 'callerTimeout' => 5, 'retainOutput' => true, 'attachmentOwner' => 'attachment-owner'], $record['policy']);
            $this->assertSame($record['startedAtNs'] + 5_000_000_000, $owner->deadline($runId, $outcome->deferredId, false));
            $this->assertSame($record['startedAtNs'] + 30_000_000_000, $owner->deadline($runId, $outcome->deferredId, true));
            $deadline = hrtime(true) + 3_000_000_000;
            while (!is_file($shutdownReady) && hrtime(true) < $deadline) {
                \Amp\delay(0.01);
            }
            $this->assertFileExists($shutdownReady);
            $this->assertFalse($owner->hasExited($runId, $outcome->deferredId));
            $this->assertNull($client->receive('code_mode_requests'));
            file_put_contents($shutdownRelease, 'release');
            $this->assertTrue($client->wait('code_mode_requests', 3000), implode('', array_map(file_get_contents(...), glob($this->isolatedCwd().'/.hatfield/tmp/bg/*.log'))));
            $report = null;
            $transport = $newTransport();
            try {
                foreach ($transport->get() as $delivery) {
                    $report = $delivery->getMessage();
                    $transport->ack($delivery);
                    break;
                }
            } finally {
                $transport->close();
            }
            $this->assertInstanceOf(CodeModeTerminalReportDTO::class, $report);
            $payloads = $container->get(ToolPayloadStoreInterface::class);
            $deferred = $container->get(DeferredToolCompletionRepositoryInterface::class);
            $replyFactory = $container->get(CodeModeReplyTransportFactory::class);
            $replyStore = $container->get(SessionToolPayloadStore::class)->forWorkspaceReplies($runId, $record['workspace']);
            $this->assertSame([], glob($record['workspace'].'/replies/*'), 'The script has acknowledged and deleted all consumed bodies.');
            $root = $deferred->findMetadataByDeferredId($outcome->deferredId)->reference;
            $publish = static fn () => $owner->withReplyWorkspace($runId, $outcome->deferredId,
                static fn (string $workspace) => $replyFactory->publish($workspace, $root, ['ok' => true, 'result' => 42]));
            $unread = $publish();
            $replyFactory->send($outcome->deferredId, 'unread', $unread);
            $orphan = $publish(); // A persisted body whose send did not reach the broker.
            $this->assertSame(42, $replyStore->read($unread)->result['result']);
            $this->assertSame(42, $replyStore->read($orphan)->result['result']);
            $busFailure = $this->createMock(MessageBusInterface::class);
            $busFailure->expects($this->once())->method('dispatch')->willReturnCallback(static function ($message) use ($payloads, $deferred, $outcome): never {
                $payloads->publishFirstResult($message, $deferred->findMetadataByDeferredId($outcome->deferredId)->reference);
                throw new \RuntimeException('Simulated send failure after retention');
            });
            $handler = new CodeModeTerminalReportHandler(
                $owner, $deferred, $busFailure, $container->get(OutputCap::class), $payloads,
                $container->get(CodeModeDiagnosticsToolResultProcessor::class),
                $container->get(OutputCapToolResultProcessor::class),
                $replyFactory,
                $container->get(RunOperationalStatusReaderInterface::class),
            );
            try {
                $handler($report);
                $this->fail('Expected the simulated terminal dispatch failure');
            } catch (\RuntimeException $error) {
                $this->assertSame('Simulated send failure after retention', $error->getMessage());
            }
            $this->assertDirectoryDoesNotExist($record['workspace'].'/replies');
            $this->assertNull($publish(), 'An in-flight worker cannot recreate the retired reply scope.');
            $deadline = hrtime(true) + 3_000_000_000;
            while (!$owner->hasExited($runId, $outcome->deferredId) && hrtime(true) < $deadline) {
                \Amp\delay(0.01);
            }
            $this->assertTrue($owner->hasExited($runId, $outcome->deferredId));
            $clock = new MockClock();
            $observer = new CodeModeTerminalObserver(
                $owner, $deferred, new NullLogger(),
                new CodeModeReplyTransportFactory(new TransportFactory(), $payloads, $container->get('messenger.transport.symfony_serializer'), $paths->endpointPath),
                $container->get(RunOperationalStatusReaderInterface::class),
                $clock,
            );
            $observer->observe($runId, $runId);
            $clock->sleep(59);
            $observer->observe($runId, $runId);
            $this->assertNull($client->receive('code_mode_requests'));
            $clock->sleep(1);
            $observer->observe($runId, $runId);
            $observer->observe($runId, $runId);
            [$recovered] = $consume(1);
            $this->assertEquals($report, $recovered);
            $this->assertNull($client->receive('code_mode_requests'));
            $terminal = $payloads->read($payloads->findFirstResult(CodeModeTerminalIdentity::forInvocation($runId, $outcome->deferredId)))->result;
            $this->assertNotNull($terminal);
            $this->assertTrue($terminal['ok'], $terminal['error'] ?? 'Expected a successful nested read.');
            $this->assertSame('Invalid code-mode call request.', $terminal['result'][0] ?? null);
            $this->assertStringContainsString('broker nested read', $terminal['result'][1]);
            $this->assertStringContainsString('Tool "code_mode" is not supported', $terminal['result'][2]);
            $this->assertSame(hash('sha256', $nestedBytes), $terminal['result'][3]);
            $container->get(OutputCap::class)->cleanupRun($runId, 'test');
            $attachments = array_column($payloads->attachmentReferences($runId, 'attachment-owner'), 'path');
            $this->assertTrue(array_any($attachments, static fn (string $path): bool => str_contains((string) file_get_contents($path), str_repeat('x', 1100000)) && str_contains((string) file_get_contents($path), 'late-shutdown-diagnostics')));
            $this->assertSame(str_repeat('x', 1100000), $terminal['result'][4]);
            // An MCP result without structuredContent still supplies its envelope.
            $this->assertSame(['content' => [['type' => 'text', 'text' => 'echo: cold worker fixture']], 'isError' => false], $terminal['result'][5]);
            $this->assertSame(1_100_000, $terminal['result'][6]);
            $this->assertStringContainsString('does not match the declared output schema', $terminal['result'][7]);
            $this->assertSame([$outcome->deferredId], $owner->controllerInvocationIds($runId));

            $invoker = new ExtensionToolInvoker(
                static fn () => $container->get(ToolExecutorInterface::class),
                $accessor, $container->get(RunOperationalStatusReaderInterface::class),
                $container->get(EventStoreInterface::class),
                $container->get(ToolExecutionResultStore::class),
                $payloads, $container->get(DenormalizerInterface::class),
                $runId, $container->get(ToolSetResolverInterface::class),
            );
            $container->get(AgentArtifactRegistry::class)->create($runId, 'bridge-artifact', 'bridge-child', 'fixture', AgentArtifactKindEnum::Subagent);
            $standaloneScript = 'if (!str_contains(tool("read", ["path" => '.var_export($fixture, true).']), "broker nested read")) { throw new RuntimeException("Unexpected read result"); } tool("session_store", ["action" => "save", "key" => "prior", "value" => 42]); $artifact = tool("agent_retrieve", ["artifact_id" => "bridge-artifact", "mode" => "debug"]); if ($artifact["artifact_id"] !== "bridge-artifact" || $artifact["metadata_path"] !== "artifacts/agents/bridge-artifact/metadata.json") { throw new RuntimeException("Unexpected retrieve result"); } $task = tool("read_task", ["task" => "7"]); $matches = tool("memory_search", ["query" => "retained"]); $memory = tool("recall", ["id" => $matches["matches"][0]["id"]]); if ($task["task"]["body"] !== "Specification" || $memory["content"] !== "Retained memory") { throw new RuntimeException("Unexpected typed task or memory result"); }';
            $standaloneScript .= <<<'PHP'
                $errors = [];
                $expect = static function ($name, $args, $expected) use (&$errors): void {
                    try {
                        if (tool($name, $args) !== $expected) { $errors[] = $name . ' returned unexpected data'; }
                    } catch (RuntimeException $e) { $errors[] = $name . ': ' . $e->getMessage(); }
                };
                $expect('recall', ['id' => str_repeat('b', 12)], ['ok' => false, 'error' => 'ambiguous_id', 'candidates' => [['id' => str_repeat('b', 64), 'excerpt' => 'Retained excerpt']], 'retryable' => true, 'isError' => true]);
                $expect('native_response', ['kind' => 'text'], "one\ntwo");
                $expect('native_response', ['kind' => 'mixed'], 'caption');
                $expect('native_response', ['kind' => 'empty'], '');
                $expect('native_response', ['kind' => 'map'], []);
                $expect('typed_null', [], null);
                foreach (['error' => 'actual content diagnostic', 'exception' => 'actual execution diagnostic'] as $kind => $diagnostic) {
                    try {
                        tool('native_response', ['kind' => $kind]);
                        $errors[] = 'Expected ' . $kind;
                    } catch (RuntimeException $e) {
                        if (!str_contains($e->getMessage(), $diagnostic)) { $errors[] = $e->getMessage(); }
                    }
                }
                foreach ([['printf hello', 'hello', 0], [':', '', 0], ['printf failing >&2; exit 7', 'failing', 7]] as [$command, $output, $exit]) {
                    $bash = tool('bash', ['command' => $command]);
                    if (!is_int($bash['pid']) || $bash !== [
                        'state' => 'completed', 'output' => $output, 'exit_code' => $exit,
                        'pid' => $bash['pid'], 'output_truncated' => false, 'output_path' => null,
                    ]) { $errors[] = 'Unexpected Bash outcome'; }
                }
                $large = tool('bash', ['command' => "printf '%08400000d' 0; printf end-of-output"]);
                if ($large['output_truncated'] !== true || $large['exit_code'] !== 0 ||
                    !str_ends_with($large['output'], 'end-of-output') || filesize($large['output_path']) !== 8400013 ||
                    file_get_contents($large['output_path'], false, null, -13) !== 'end-of-output') {
                    $errors[] = 'Missing retained Bash output';
                }
                try {
                    tool('bash', ['command' => ':', 'backgrounded' => true]);
                    $errors[] = 'Nested background launch was not refused';
                } catch (RuntimeException $e) {
                    if (!str_contains($e->getMessage(), 'requires a top-level Bash')) { $errors[] = $e->getMessage(); }
                }
                if ($errors !== []) { throw new RuntimeException(implode('; ', $errors)); }
                if (json_encode(describeTool('fixture_empty')['outputSchema'], JSON_THROW_ON_ERROR) !== '{}' ||
                    json_encode(describeTool('fixture_numeric')['outputSchema'], JSON_THROW_ON_ERROR) !== '{"0":true}') {
                    throw new LogicException('Schema root object was converted into a list');
                }
                return describeTool("fixture_echo");
                PHP;
            $api = $this->createMock(ExtensionApiInterface::class);
            $api->method('getCwd')->willReturn($this->isolatedCwd());
            $api->method('tools')->willReturn($invoker);
            $scheduler = new SchedulingExtension();
            $scheduler->register($api);
            $scheduler->onAfterSessionStart(new AfterSessionStartHookContextDTO($runId));
            $scheduler(['action' => 'create', 'tool' => 'code_mode', 'arguments' => ['script' => $standaloneScript, 'timeout_seconds' => 5], 'every' => '30 seconds'],
                new ToolInvocationContextDTO($runId));
            [$job] = iterator_to_array($scheduler->jobs($runId), false);
            $api->expects($this->once())->method('notifyOwner')->with($this->callback(static fn ($notice) => $notice->runId === $runId
                && 'schedule:scheduled-occurrence' === $notice->identity
                && str_starts_with($notice->text, 'Scheduled code_mode result ['.$job->payload['id']."]:\n")
                && str_contains($notice->text, '"outputSchema":{"type":"object","properties":{"value":{"type":"string"}},"examples":[{},[],{"0":{"nested":true}}]}')
                && !$notice->interrupted));
            $replies = $container->get(CodeModeStandaloneRepliesService::class);
            $receiver = $replies->open('tool-test');
            try {
                $standalone = \Amp\async(static fn () => $scheduler->handle($api, $job->payload, 'scheduled-occurrence', null));
                $consume(25, [CodeModeStandaloneRepliesService::RECEIVER => $receiver]);
                $standalone->await();
            } finally {
                $replies->close();
            }

            $bashApi = $this->createMock(ExtensionApiInterface::class);
            $bashApi->method('tools')->willReturn($invoker);
            $scheduler(['action' => 'create', 'tool' => 'bash', 'arguments' => ['command' => 'printf scheduled; exit 7'], 'every' => '30 seconds'],
                new ToolInvocationContextDTO($runId));
            $jobs = iterator_to_array($scheduler->jobs($runId), false);
            $bashJob = $jobs[1];
            $bashApi->expects($this->once())->method('notifyOwner')->with($this->callback(static fn ($notice) => $notice->runId === $runId
                && str_contains($notice->text, "Command failed with exit code 7.\n\nOutput:\nscheduled")));
            $scheduler->handle($bashApi, $bashJob->payload, 'scheduled-bash-occurrence', null);

            $direct = $invoker->invoke(new ToolInvocationRequestDTO($runId, 'direct-task', 'read_task', ['task' => '7']));
            $this->assertFalse($direct->isError, $direct->text);
            $this->assertSame([], $direct->content);
            $this->assertSame('', $direct->text);
            $this->assertSame('Specification', $direct->structuredContent['task']['body']);

            $failingScript = 'if (42 !== tool("session_store", ["action" => "load", "key" => "prior"])) { throw new LogicException("Missing prior working value"); }'
                .' try { tool("session_store", ["action" => "load", "key" => "missing"]); throw new LogicException("Missing key did not fail"); } catch (RuntimeException $e) { if (!str_contains($e->getMessage(), "not found")) { throw $e; } }'
                .' tool("session_store", ["action" => "save", "key" => "prior", "value" => 43]); throw new RuntimeException("after committed save");';
            $previousSlot = getenv('HATFIELD_CODE_MODE_REPLY_SLOT');
            putenv('HATFIELD_CODE_MODE_REPLY_SLOT=extension_agent');
            try {
                $standalone = \Amp\async(static fn () => $invoker->invoke(new ToolInvocationRequestDTO(
                    $runId, 'sequential-extension', 'code_mode', ['script' => $failingScript, 'timeout_seconds' => 5],
                )));
                $consume(5);
                $failure = $standalone->await(new TimeoutCancellation(3));
                $this->assertTrue($failure->isError);
                $this->assertStringContainsString('after committed save', $failure->text);
                $saved = $invoker->invoke(new ToolInvocationRequestDTO($runId, 'normal-load', 'session_store', ['action' => 'load', 'key' => 'prior']));
                $this->assertFalse($saved->isError, $saved->text);
                $this->assertSame('43', trim($saved->text));
            } finally {
                putenv(false === $previousSlot ? 'HATFIELD_CODE_MODE_REPLY_SLOT' : 'HATFIELD_CODE_MODE_REPLY_SLOT='.$previousSlot);
            }

            // No waiting extension invocation is attached to this owned launch.
            $orphanWorkspace = $this->tmpDir.'/orphan-workspace';
            $orphanReady = $this->tmpDir.'/orphan-ready';
            $orphanRelease = $this->tmpDir.'/orphan-release';
            $this->assertTrue(posix_mkfifo($orphanRelease, 0600));
            $owner->launch($runId, 'orphan-standalone', $orphanWorkspace,
                'touch '.escapeshellarg($orphanReady).'; read -r line < '.escapeshellarg($orphanRelease),
                hrtime(true) - 2_000_000_000, ['explicitTimeout' => 1, 'callerTimeout' => null, 'retainOutput' => false, 'attachmentOwner' => 'orphan-standalone'],
                standaloneTurn: 0);
            $deadline = hrtime(true) + 3_000_000_000;
            while (!is_file($orphanReady) && hrtime(true) < $deadline) {
                \Amp\delay(0.01);
            }
            $this->assertFileExists($orphanReady);
            $observer->observe($runId, $runId);
            $observer->observe($runId, $runId);
            $this->assertTrue($owner->hasExited($runId, 'orphan-standalone'));
            [$timeoutWakeup] = $consume(1);
            $this->assertSame('orphan-standalone', $timeoutWakeup->invocationId);
            $this->assertStringContainsString('timed out', $timeoutWakeup->failure);

            $cancelledWorkspace = $this->tmpDir.'/cancelled-workspace';
            $owner->launch($runId, 'cancelled-standalone', $cancelledWorkspace,
                'read -r line < '.escapeshellarg($orphanRelease), hrtime(true),
                ['explicitTimeout' => null, 'callerTimeout' => null, 'retainOutput' => false, 'attachmentOwner' => 'cancelled-standalone'],
                standaloneTurn: 0);
            $status = $this->createStub(RunOperationalStatusReaderInterface::class);
            $runStatus = RunStatus::Cancelling;
            $status->method('findOperationalStatus')->willReturnCallback(static function () use (&$runStatus): RunOperationalStatusDTO {
                return new RunOperationalStatusDTO($runStatus, 0);
            });
            $cancellationObserver = new CodeModeTerminalObserver(
                $owner, $deferred, new NullLogger(),
                new CodeModeReplyTransportFactory(new TransportFactory(), $payloads, $container->get('messenger.transport.symfony_serializer'), $paths->endpointPath),
                $status, $clock,
            );
            $cancellationObserver->observe($runId, $runId);
            $runStatus = RunStatus::Running;
            $cancellationObserver->observe($runId, $runId);
            $this->assertTrue($owner->hasExited($runId, 'cancelled-standalone'));
            $this->assertSame('cancelled', $owner->invocation($runId, 'cancelled-standalone')['interruption']);
            [$cancelWakeup] = $consume(1);
            $this->assertSame('cancelled-standalone', $cancelWakeup->invocationId);
            $this->assertStringContainsString('interrupted: cancelled', $cancelWakeup->failure);

            $toolReceiver = (new TransportFactory())->createTransport($paths->transportDsns()['HATFIELD_TOOL_TRANSPORT_DSN'], [], new PhpSerializer());
            $toolReceiver->send(new Envelope((object) ['invocation' => 'shutdown-wait']));
            $wait = $container->get(LlmFiberConsumeWaitSubscriber::class);
            $replyService = new CodeModeStandaloneRepliesService(
                new CodeModeReplyTransportFactory(new TransportFactory(), $payloads, $container->get('messenger.transport.symfony_serializer'), $paths->endpointPath),
                $payloads, $bus, $wait,
            );
            $entered = new DeferredFuture();
            $shutdownBus = new class($replyService, $entered, $runId) implements MessageBusInterface {
                public function __construct(private CodeModeStandaloneRepliesService $replies, private DeferredFuture $entered, private string $runId)
                {
                }

                public function dispatch(object $message, array $stamps = []): Envelope
                {
                    $this->replies->register($this->runId, 'shutdown-wait');
                    $this->entered->complete();
                    try {
                        $this->replies->await($this->runId, 'shutdown-wait');
                    } finally {
                        $this->replies->unregister($this->runId, 'shutdown-wait');
                    }

                    return Envelope::wrap($message, $stamps);
                }
            };
            $events = new EventDispatcher();
            $failure = new DeferredFuture();
            $events->addListener(WorkerMessageFailedEvent::class, static fn ($event) => $failure->complete($event->getThrowable()));
            $command = new LlmFiberConsumeCommand(
                new RoutableMessageBus(new ServiceLocator([]), $shutdownBus),
                new ServiceLocator(['tool' => static fn () => $toolReceiver, 'agent' => $newTransport, 'code_mode_requests' => $newTransport]),
                $events, codeModeReplies: $replyService,
            );
            putenv('HATFIELD_CODE_MODE_REPLY_SLOT=tool-shutdown-test');
            $guard = EventLoop::delay(3, static fn () => throw new \RuntimeException('Shutdown drain did not release the pending reply.'));
            try {
                $input = new ArrayInput(['--transport' => 'tool', '--memory-limit' => (string) (memory_get_usage(true) + 64 * 1024 * 1024)]);
                $input->bind($command->getDefinition());
                $stopping = \Amp\async(static function () use ($entered, $command): void {
                    $entered->getFuture()->await();
                    $command->handleSignal(\SIGTERM);
                });
                $this->assertSame(0, $command->run($input, new BufferedOutput()));
                $stopping->await();
                $error = $failure->getFuture()->await(new TimeoutCancellation(1));
                $this->assertInstanceOf(ToolCallException::class, $error);
                $this->assertSame('Code-mode reply receiver stopped.', $error->getMessage());
            } finally {
                EventLoop::cancel($guard);
                putenv(false === $previousSlot ? 'HATFIELD_CODE_MODE_REPLY_SLOT' : 'HATFIELD_CODE_MODE_REPLY_SLOT='.$previousSlot);
            }

            putenv('HATFIELD_CODE_MODE_REPLY_SLOT=extension_agent');
            $input = new ArrayInput([]);
            $output = new BufferedOutput();
            $signal = new ConsoleSignalEvent($command, $input, $output, \SIGTERM);
            $signalDispatcher = $container->get('event_dispatcher');
            $guard = EventLoop::delay(3, static fn () => throw new \RuntimeException('Scoped worker did not stop on the console signal.'));
            try {
                $replies->register($runId, 'scoped-shutdown');
                EventLoop::queue(static fn () => $signalDispatcher->dispatch($signal, ConsoleEvents::SIGNAL));
                try {
                    $replies->await($runId, 'scoped-shutdown');
                    $this->fail('Expected the scoped wait to fail on shutdown.');
                } catch (ToolCallException $error) {
                    $this->assertSame('Code-mode reply receiver stopped.', $error->getMessage());
                }
            } finally {
                $replies->unregister($runId, 'scoped-shutdown');
                EventLoop::cancel($guard);
                putenv(false === $previousSlot ? 'HATFIELD_CODE_MODE_REPLY_SLOT' : 'HATFIELD_CODE_MODE_REPLY_SLOT='.$previousSlot);
            }
        } finally {
            if (null === $previous) {
                unset($_SERVER[$endpoint]);
            } else {
                $_SERVER[$endpoint] = $previous;
            }
            $container->get(McpConnectionManagerInterface::class)->disconnectAll($runId);
            $client?->close();
            $owner->cleanup($runId);
            $supervisor->shutdownUntil(microtime(true) + 5.0);
            $tasks->workspace->close();
        }
    }

    public function testBootstrapPreservesPreviouslyDefinedDiscoveryHelpers(): void
    {
        $bootstrap = \dirname(__DIR__, 4).'/src/CodingAgent/Tool/CodeMode/Resources/bootstrap.php.inc';
        $script = 'function searchTools() { return "search"; } function describeTool() { return "tool"; } function describeServer() { return "server"; } '
            .'require '.var_export($bootstrap, true).'; echo json_encode([searchTools(), describeTool(), describeServer()]);';
        $process = new Process([\PHP_BINARY, '-r', $script], $this->tmpDir);
        $process->run();
        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertSame('["search","tool","server"]', $process->getOutput());
    }

    public function testDefinitionShowsBoundedMcpDiscoveryWithDirectPhpHelpers(): void
    {
        $tool = self::getContainer()->get(CodeModeTool::class);
        $guidance = implode(' ', $tool->definition()->promptGuidelines);
        $this->assertStringContainsString("PHP functions, never tool('searchTools'", $guidance);
        $this->assertStringContainsString('searchTools("metrics", "server_alias", 3)["matches"]', $guidance);
        $this->assertStringContainsString('exact selected tool and full schema', $guidance);
    }

    public function testRefusesMissingSessionInvocation(): void
    {
        $tool = self::getContainer()->get(CodeModeTool::class);
        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('requires a valid session invocation');
        $tool(new CodeModeArgumentsDTO('return 42;'));
    }

    protected static function configureIsolatedProjectBeforeKernelBoot(string $projectDir): void
    {
        $directory = realpath($projectDir.'/.hatfield');
        if ($directory !== $projectDir.'/.hatfield' || file_exists($directory.'/mcp.json') || is_link($directory.'/mcp.json')) {
            throw new \LogicException('Expected a disposable, empty MCP fixture destination.');
        }
        (new Filesystem())->dumpFile($directory.'/mcp.json', json_encode(['mcpServers' => [
            'denied' => ['command' => \PHP_BINARY, 'availability' => 'specific'],
            'fixture' => ['command' => \PHP_BINARY, 'args' => [__DIR__.'/../../Mcp/Fixtures/stdio-echo-server.php']],
        ]], \JSON_THROW_ON_ERROR));
    }

    private function offlineMemory(string $root): OmQueryService
    {
        $exec = $this->createStub(ExecInterface::class);
        $exec->method('exec')->willReturn(new ExecResultDTO($root.'/.git'."\n".$root.'/.git', '', 0));
        $id = str_repeat('a', 12);
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use ($id): MockResponse {
            if ('DELETE' === $method) {
                return new MockResponse('', ['http_code' => 204]);
            }
            $body = $options['body'];
            $request = json_decode(\is_resource($body) ? stream_get_contents($body) : $body, true, flags: \JSON_THROW_ON_ERROR);
            if (!isset($request['id'])) {
                return new MockResponse('', ['http_code' => 202]);
            }
            $reply = ['jsonrpc' => '2.0', 'id' => $request['id']];
            if ('server/discover' === $request['method']) {
                $reply['error'] = ['code' => -32601, 'message' => 'Method not found'];
            } elseif ('initialize' === $request['method']) {
                $reply['result'] = ['protocolVersion' => $request['params']['protocolVersion'], 'serverInfo' => ['name' => 'test-librarian', 'version' => '1.0'], 'capabilities' => ['tools' => new \stdClass()]];
            } else {
                $value = match ($request['params']['name']) {
                    'ensure_project' => ['ok' => true],
                    'memory_search' => ['ok' => true, 'matches' => [['id' => $id]]],
                    'recall' => $request['params']['arguments']['id'] === $id
                        ? ['ok' => true, 'content' => 'Retained memory']
                        : ['ok' => false, 'error' => 'ambiguous_id', 'candidates' => [['id' => str_repeat('b', 64), 'excerpt' => 'Retained excerpt']], 'retryable' => true],
                };
                $reply['result'] = ['content' => [], 'structuredContent' => $value, 'isError' => false];
            }

            return new MockResponse(json_encode($reply, \JSON_THROW_ON_ERROR), ['response_headers' => ['Content-Type: application/json', 'Mcp-Session-Id: test-session']]);
        });

        return new OmQueryService($exec, $root, static fn (string $runId): bool => false, OmSettings::fromArray(['librarian' => ['url' => 'http://librarian.test/_mcp']]), librarianHttpClient: $http);
    }

    private function prepareTopLevelRegistration(string $toolCallId): string
    {
        $runId = self::getContainer()->get(HatfieldSessionStore::class)->createSession('code mode bridge '.$toolCallId);
        self::getContainer()->get(RunOperationalProjectionRepository::class)->replace(
            new RunState($runId, RunStatus::Running),
        );
        $call = new ExecuteToolCall($runId, 1, 'code-mode-bridge-test-step', 1, 'key-'.$toolCallId, $toolCallId, 'code_mode', ['timeout_seconds' => 90], 0);
        $batches = self::getContainer()->get(ToolBatchStoreInterface::class);
        TestToolBatchRegistration::register(
            new ToolBatchCollector($batches),
            $batches,
            $runId,
            1,
            'code-mode-bridge-test-step',
            [$call],
        );
        $call = $batches->loadCall($runId, 1, 'code-mode-bridge-test-step', $toolCallId);
        $this->assertInstanceOf(ExecuteToolCall::class, $call);

        return $runId;
    }
}
