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
use Ineersa\CodingAgent\Agent\Artifact\AgentArtifactRegistry;
use Ineersa\CodingAgent\Extension\Builtin\Scheduling\SchedulingExtension;
use Ineersa\CodingAgent\Extension\ExtensionHookRegistry;
use Ineersa\CodingAgent\Extension\ExtensionRegistrationContext;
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
            $memory = $this->offlineMemory($tasks->workspace->root);
            // Extension tools register under their owner, as ExtensionManager does.
            ExtensionRegistrationContext::withOwner(self::class, static function () use ($bridge, $tasks, $memory): void {
                $bridge->registerTool(new ToolRegistrationDTO(
                    name: 'read_task', description: 'Read offline GitHub task fixture.',
                    parametersJsonSchema: ['type' => 'object', 'properties' => ['task' => ['type' => 'string'], 'artifact' => ['type' => 'string']], 'required' => ['task']],
                    handler: new ReadTaskHandler($tasks->store, $tasks->states, $tasks->settings, new TaskProjectResolver($tasks, $tasks->workspace->root)),
                ));
                $bridge->registerTool(OmToolRegistrationFactory::search($memory));
                $bridge->registerTool(OmToolRegistrationFactory::recall($memory));
            });
            $catalog = $container->get(McpToolCatalogStoreInterface::class);
            $catalog->write($runId, new McpToolCatalogDTO(runId: $runId, servers: [
                'fixture' => new McpServerCatalogEntryDTO('fixture', 'stdio', McpServerCatalogStatusEnum::CONNECTED, tools: [
                    new McpToolDefinitionDTO('fixture_echo', 'fixture', 'echo', 'Echo fixture text', [
                        'type' => 'object', 'properties' => ['text' => ['type' => 'string']], 'required' => ['text'],
                    ], outputSchema: ['type' => 'object', 'properties' => ['value' => ['type' => 'string']], 'examples' => [new \stdClass(), [], (object) ['0' => (object) ['nested' => true]]]]),
                    new McpToolDefinitionDTO('fixture_empty', 'fixture', 'empty', 'Empty schema', [], outputSchema: []),
                    new McpToolDefinitionDTO('fixture_numeric', 'fixture', 'numeric', 'Numeric schema keys', [], outputSchema: ['0' => true]),
                    // A property name PHP cannot take: its generated function takes the arguments object.
                    new McpToolDefinitionDTO('fixture_any', 'fixture', 'echo', 'Untyped fixture schema', [
                        'type' => 'object', 'properties' => ['text' => ['type' => 'string'], 'odd-name' => ['type' => 'string']], 'required' => ['text'],
                    ]),
                ]),
                'denied' => new McpServerCatalogEntryDTO('denied', 'stdio', McpServerCatalogStatusEnum::CONNECTED, tools: [
                    new McpToolDefinitionDTO('denied_echo', 'denied', 'echo', 'Private fixture', []),
                ]),
            ]));
            $registry = $container->get(ToolRegistry::class);
            $this->assertNotContains('fixture_echo', $registry->activeToolNames());
            // A function whose tool fails as tools do: with a hint, retryable.
            $registry->registerTool(name: 'hinted', description: 'Hinted failure fixture.', handler: new class {
                public function __invoke(string $path): string
                {
                    throw new ToolCallException(\sprintf('Fixture "%s" is busy.', $path), retryable: true, hint: 'Wait for the fixture, then call it again.');
                }
            }, promptLine: 'hinted', scriptOnly: true, runtimeDefinition: 'function hinted(string $path)');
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
            // One-byte process milestones, not timing windows. Keep both ends open
            // in the parent so a failing child cannot strand it in FIFO open().
            $ready = $this->tmpDir.'/ready';
            $shutdownRelease = $this->tmpDir.'/shutdown-release';
            $this->assertTrue(posix_mkfifo($ready, 0600));
            $this->assertTrue(posix_mkfifo($shutdownRelease, 0600));
            $signals = fopen($ready, 'r+b');
            $release = fopen($shutdownRelease, 'r+b');
            $await = function (string $phase) use ($signals): void {
                $read = [$signals];
                $write = $except = null;
                $this->assertSame(1, stream_select($read, $write, $except, 3), 'Waiting for '.$phase);
                $this->assertSame($phase, fread($signals, 1));
            };
            $scratch = $container->get(HatfieldSessionStore::class)->resolveScratchDirectory($runId);
            $script = 'if (getenv("HATFIELD_SCRATCH_DIR") !== '.var_export($scratch, true).' || !is_dir(getenv("HATFIELD_SCRATCH_DIR"))) { throw new LogicException("Missing session scratch directory"); }'
                .' $match = searchTools(" echo ")["matches"][0]; $definition = describeTool($match["name"]); $server = describeServer("fixture", 1);'
                .' if ($definition["inputSchema"]["required"] !== ["text"] || json_encode((object) $definition["outputSchema"], JSON_THROW_ON_ERROR) !== '.var_export('{"type":"object","properties":{"value":{"type":"string"}},"examples":[{},[],{"0":{"nested":true}}]}', true).' || $server["toolCount"] !== 4) { throw new LogicException("Incorrect MCP metadata"); }'
                .' $refuse = static function (string $op, array $args): string { try { hatfield_code_mode_broker_call($op, "fixture", $args); } catch (RuntimeException $error) { return $error->getMessage(); } throw new LogicException("Unexpected successful discovery request"); };'
                .' foreach ([["query"=>"echo","limit"=>0],["query"=>"echo","limit"=>101],["query"=>"  "],["query"=>["echo"]]] as $invalid) { if ($refuse("search_tools", $invalid) === "") { throw new LogicException("Missing validation diagnostic"); } }'
                .' if ($refuse("unknown_operation", []) !== "Invalid code-mode call request.") { throw new LogicException("Unknown discovery operation was not rejected"); }'
                .' foreach ([["describe_tool","name","denied_echo","MCP tool not available."],["describe_server","server","denied","MCP server not available."]] as [$op,$key,$denied,$expected]) { if ($refuse($op,[$key=>$denied]) !== $expected || $refuse($op,[$key=>"missing"]) !== $expected) { throw new LogicException("Discovery disclosed permission state"); } }'
                .' try { $mcp = mcp_tool($definition["name"], ["text" => "cold worker fixture"]); } catch (RuntimeException $error) { $mcp = $error->getMessage(); } try { mcp_tool("read", ["invalid list"]); } catch (RuntimeException $error) { $refusal = $error->getMessage(); }'
                .' $structured = mcp_tool("fixture_echo", ["text" => "structured-object"]);'
                .' try { mcp_tool("fixture_echo", ["text" => "structured-list"]); } catch (RuntimeException $error) { $schemaError = $error->getMessage(); }'
                .' try { mcp_tool("agent_cancel", ["artifact_id" => "unused"]); throw new LogicException("Nested agent_cancel was accepted"); } catch (RuntimeException $error) { if (!str_contains($error->getMessage(), "not supported inside code_mode")) { throw $error; } }'
                .' try { mcp_tool("code_mode", ["script" => "return 42;"]); } catch (RuntimeException $error) { $recursion = $error->getMessage(); }'
                // A direct server's tools are generated functions, routed as mcp_tool() routes them.
                .' $generated = fixture_echo("generated call"); $fallback = fixture_any(["text" => "fallback call"]);'
                .' try { fixture_any([]); } catch (ToolError $error) { $fallbackError = [$error->getMessage(), $error->hint, $error->retryable]; }'
                .' try { mcp_tool("fixture_any", []); } catch (ToolError $error) { $mcpToolError = [$error->getMessage(), $error->hint, $error->retryable]; }'
                .' $first = \Amp\async(static fn () => read('.var_export($fixture, true).'));'
                .' $second = \Amp\async(static function () {'
                .' \Revolt\EventLoop::queue(static fn () => file_put_contents('.var_export($ready, true).', "C"));'
                .' return read('.var_export($otherFixture, true).'); });'
                .' register_shutdown_function(static function () { register_shutdown_function(static function () {'
                .' file_put_contents('.var_export($ready, true).', "S"); fread(fopen('.var_export($shutdownRelease, true).', "r"), 1); echo "late-shutdown-diagnostics"; }); });'
                .' return [$refusal ?? null, $first->await(), $recursion ?? null, hash("sha256", $second->await()), str_repeat("x", 1100000), $mcp, strlen($structured["structuredContent"]["data"]), $schemaError ?? null, $generated, $fallback, $fallbackError ?? null, $mcpToolError ?? null];';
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
            $consume = function (int $count, array $receivers = []) use ($newTransport, $bus, $client, $container, $runId, $outcome): array {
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
                $queues = ['code_mode_requests', ...array_map(static fn ($receiver) => $receiver->queueName(), array_values($receivers))];
                $events->addListener(WorkerRunningEvent::class, function (WorkerRunningEvent $event) use ($queues, $client, &$handled, $count, $container, $runId, $outcome): void {
                    if ($event->isWorkerIdle() && \count($handled) < $count && !$client->waitAny($queues, 3000)) {
                        $payloads = $container->get(SessionToolPayloadStore::class);
                        $ref = $payloads->findFirstResult(CodeModeTerminalIdentity::forInvocation($runId, $outcome->deferredId));
                        $this->fail(\sprintf('Waiting for broker message %d of %d on %s: %s', \count($handled) + 1, $count, implode(', ', $queues), null === $ref ? 'no terminal result' : ($payloads->read($ref)->result['error'] ?? 'no terminal error')));
                    }
                });
                $worker->run(['fetch_size' => 1, 'sleep' => 0]);

                return $handled;
            };
            [0 => $_, 1 => $search, 2 => $describe, 3 => $server, 13 => $mcpRequest, 14 => $invalidRequest, 17 => $generatedRequest, 18 => $fallbackRequest] = $consume(21);
            // Generated functions send their named arguments, the fallback the arguments object it was given.
            $this->assertSame(['function', 'fixture_echo', ['text' => 'generated call']], [$generatedRequest->operation, $generatedRequest->name, $generatedRequest->arguments]);
            $this->assertSame(['function', 'fixture_any', ['arguments' => ['text' => 'fallback call']]], [$fallbackRequest->operation, $fallbackRequest->name, $fallbackRequest->arguments]);
            $this->assertSame('search_tools', $search->operation);
            $this->assertSame('describe_tool', $describe->operation);
            $this->assertSame('describe_server', $server->operation);
            $this->assertSame('fixture_echo', $mcpRequest->name);
            $this->assertSame(['text' => 'cold worker fixture'], $mcpRequest->arguments);
            $this->assertSame('read', $invalidRequest->name);
            $this->assertSame(['invalid list'], $invalidRequest->arguments);
            // Do not handle either read until both Fibers entered read(). The
            // queued marker runs only once the second Fiber has yielded.
            $await('C');
            [$readRequest] = $consume(2);
            $this->assertInstanceOf(CodeModeCallRequestDTO::class, $invalidRequest);
            $this->assertInstanceOf(CodeModeCallRequestDTO::class, $readRequest);
            $this->assertSame($outcome->deferredId, $readRequest->invocationId);
            $this->assertSame($outcome->deferredId, $readRequest->rootId);
            $record = $owner->invocation($runId, $readRequest->invocationId);
            $this->assertNotNull($record);
            $this->assertSame(['explicitTimeout' => 30, 'callerTimeout' => 5, 'retainOutput' => true, 'attachmentOwner' => 'attachment-owner'], $record['policy']);
            $this->assertSame($record['startedAtNs'] + 5_000_000_000, $owner->deadline($runId, $outcome->deferredId, false));
            $this->assertSame($record['startedAtNs'] + 30_000_000_000, $owner->deadline($runId, $outcome->deferredId, true));
            $await('S');
            $this->assertFalse($owner->hasExited($runId, $outcome->deferredId));
            $this->assertNull($client->receive('code_mode_requests'));
            fwrite($release, 'R');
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
            // The wrapper publishes its native exit status before sending the terminal wakeup.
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
            // The generated function returns what mcp_tool() returns; its arguments reached the server as an object.
            $this->assertSame(['content' => [['type' => 'text', 'text' => 'echo: generated call']], 'isError' => false], $terminal['result'][8]);
            $this->assertSame(['content' => [['type' => 'text', 'text' => 'echo: fallback call']], 'isError' => false], $terminal['result'][9]);
            // A failing function throws the ToolError mcp_tool() throws for the same call: message, hint, retryable.
            $this->assertStringContainsString('Missing required properties: `text`', $terminal['result'][10][0]);
            $this->assertSame($terminal['result'][11], $terminal['result'][10]);
            $this->assertSame([$outcome->deferredId], $owner->controllerInvocationIds($runId));

            $invoker = new ExtensionToolInvoker(
                static fn () => $container->get(ToolExecutorInterface::class),
                $accessor, $container->get(RunOperationalStatusReaderInterface::class),
                $container->get(EventStoreInterface::class),
                $container->get(ToolExecutionResultStore::class),
                $payloads, $container->get(DenormalizerInterface::class),
                $runId, $container->get(ToolSetResolverInterface::class),
            );
            $container->get(AgentArtifactRegistry::class)->create($runId, 'bridge-artifact', 'bridge-child', 'fixture');
            $standaloneScript = 'if (!str_contains(read('.var_export($fixture, true).'), "broker nested read")) { throw new RuntimeException("Unexpected read result"); } session_store("save", "prior", 42); $refused = []; foreach ([["agent_retrieve", ["artifact_id" => "bridge-artifact", "mode" => "debug"]], ["read", ["path" => "x"]], ["edit", ["path" => "x", "edits" => []]], ["read_task", ["task" => "7"]]] as [$name, $args]) { try { mcp_tool($name, $args); $refused[] = "accepted " . $name; } catch (RuntimeException $error) { $refused[] = [$error->getMessage(), $error instanceof ToolError ? $error->hint : null]; } } if ($refused !== [["Tool \"agent_retrieve\" is not supported inside code_mode. Call it directly, outside the script.", null], ["Tool \"read\" is not an MCP tool.", "Call read(...) instead of mcp_tool()."], ["Tool \"edit\" is not available in code_mode: mcp_tool() reaches MCP tools only.", null], ["Tool \"read_task\" is not available in code_mode: mcp_tool() reaches MCP tools only.", null]]) { throw new RuntimeException("Unexpected mcp_tool() reach: " . json_encode($refused)); } $matches = memory_search("retained"); $memory = recall($matches["matches"][0]["id"]); if ($memory["content"] !== "Retained memory") { throw new RuntimeException("Unexpected memory result"); }';
            $functionFixture = $this->tmpDir.'/functions.txt';
            $standaloneScript .= ' $fixture = '.var_export($functionFixture, true).';';
            $standaloneScript .= <<<'PHP'
                $written = write(path: $fixture, content: "alpha\nbeta");
                $replaced = replace($fixture, 'beta', 'gamma');
                $read = read($fixture, limit: 1);
                $shell = bash(command: 'printf function-bash; exit 3');
                $typeErrors = [];
                foreach ([static fn () => read(), static fn () => read(path: 5), static fn () => replace(path: $fixture, old: 'x')] as $call) {
                    try { $call(); } catch (ArgumentCountError|TypeError $error) { $typeErrors[] = $error::class; }
                }
                try { replace($fixture, 'missing', 'x'); $missing = null; } catch (RuntimeException $error) { $missing = $error->getMessage(); }
                try { hatfield_code_mode_broker_call('function', 'edit', []); } catch (RuntimeException $error) { $typeErrors[] = $error->getMessage(); }
                $failures = [];
                foreach ([static fn () => replace($fixture, '', 'x'), static fn () => hinted('a')] as $call) {
                    try { $call(); } catch (ToolError $error) { $failures[] = [$error->getMessage(), $error->hint, $error->retryable]; }
                }
                $expected = [
                    ['Invalid arguments for replace(): old: The "old" argument must not be empty.', 'Call it as replace(string $path, string $old, string $new).', false],
                    ['Fixture "a" is busy.', 'Wait for the fixture, then call it again.', true],
                ];
                if ($failures !== $expected) {
                    throw new RuntimeException('Unexpected structured failures: '.json_encode($failures));
                }
                $unchanged = replace($fixture, 'gamma', 'gamma');
                if ($unchanged !== ['replacements' => 1, 'lines' => [2]]) {
                    throw new RuntimeException('Unexpected identical replacement: '.json_encode($unchanged));
                }
                if (!str_starts_with($written, 'Successfully wrote 11 bytes') || $replaced !== ['replacements' => 1, 'lines' => [2]]
                    || !str_starts_with($read, "alpha\n") || str_contains($read, 'gamma')
                    || [$shell['state'], $shell['exit_code'], $shell['output']] !== ['completed', 3, 'function-bash']
                    || $typeErrors !== ['ArgumentCountError', 'TypeError', 'ArgumentCountError', 'Tool "edit" has no code mode function.'] || !str_contains((string) $missing, 'was not found')) {
                    throw new RuntimeException('Unexpected function results: '.json_encode([$written, $replaced, $read, $shell, $typeErrors, $missing]));
                }
                $stored = session_store(action: 'save', key: 'fn', value: ['x' => 1]);
                $loaded = session_store('load', 'fn');
                $search = memory_search(query: 'retained', limit: 5);
                $docs = toon_decode(hatfield_docs('list'));
                if ($stored !== ['key' => 'fn', 'value_bytes' => 7, 'used_bytes' => $stored['used_bytes']] || $loaded !== ['x' => 1]
                    || true !== $search['ok'] || [] === $search['matches'] || !is_array($docs['documents'] ?? null)
                    || function_exists('read_task') || !function_exists('recall')) {
                    // The read_task fixture is registered without a runtime definition, so it has no function.
                    throw new RuntimeException('Unexpected extension or built-in function results: '.json_encode([$stored, $loaded, $search]));
                }
                $ambiguous = recall(str_repeat('b', 12));
                if ($ambiguous !== ['ok' => false, 'error' => 'ambiguous_id', 'candidates' => [['id' => str_repeat('b', 64), 'excerpt' => 'Retained excerpt']], 'retryable' => true, 'isError' => true]) {
                    throw new RuntimeException('recall returned unexpected data: '.json_encode($ambiguous));
                }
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
                $consume(27, [CodeModeStandaloneRepliesService::RECEIVER => $receiver]);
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

            $failingScript = 'if (42 !== session_store("load", "prior")) { throw new LogicException("Missing prior working value"); }'
                .' try { session_store("load", "missing"); throw new LogicException("Missing key did not fail"); } catch (RuntimeException $e) { if (!str_contains($e->getMessage(), "not found")) { throw $e; } }'
                .' session_store("save", "prior", 43); throw new RuntimeException("after committed save");';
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
                // Uncaught, a failed call renders as it would as a direct call, plus the script line.
                foreach ([
                    'replace('.var_export($functionFixture, true).", '', 'x');" => "Invalid arguments for replace(): old: The \"old\" argument must not be empty. in script.php(1)\nHint: Call it as replace(string \$path, string \$old, string \$new).",
                    "\$value = 1;\nhinted('b');" => "Fixture \"b\" is busy. in script.php(2)\nHint: Wait for the fixture, then call it again.\nRetryable: yes",
                ] as $uncaughtScript => $text) {
                    $uncaught = \Amp\async(static fn () => $invoker->invoke(new ToolInvocationRequestDTO(
                        $runId, 'uncaught-'.md5($uncaughtScript), 'code_mode', ['script' => $uncaughtScript, 'timeout_seconds' => 5],
                    )));
                    $consume(3);
                    $result = $uncaught->await(new TimeoutCancellation(3));
                    $this->assertTrue($result->isError);
                    $this->assertSame($text, $result->text);
                }
                // A parse error keeps the parser's message and adds a hint for other languages' syntax.
                $parseError = \Amp\async(static fn () => $invoker->invoke(new ToolInvocationRequestDTO(
                    $runId, 'parse-error', 'code_mode', ['script' => 'return "a" "b";', 'timeout_seconds' => 5],
                )));
                $consume(2);
                $result = $parseError->await(new TimeoutCancellation(3));
                $this->assertTrue($result->isError);
                $this->assertSame("syntax error, unexpected double-quoted string \"b\", expecting \";\" in script.php(1)\nHint: code_mode runs PHP: join strings with `.`; heredoc is `<<<'TAG'`.", $result->text);
                // A script written as a file runs as its body: the open and close tags are dropped,
                // and lines are still counted from the model's own source.
                foreach ([
                    "\xEF\xBB\xBF\n<?php\nreturn 'tagged';" => [false, 'tagged'],
                    "return 'closed';\n?>\n" => [false, 'closed'],
                    "<?php\n\$value = 1;\nthrow new \\RuntimeException('after the tag');" => [true, 'script.php(3)'],
                ] as $taggedScript => [$isError, $text]) {
                    $tagged = \Amp\async(static fn () => $invoker->invoke(new ToolInvocationRequestDTO(
                        $runId, 'tagged-'.md5($taggedScript), 'code_mode', ['script' => $taggedScript, 'timeout_seconds' => 5],
                    )));
                    $consume(2);
                    $result = $tagged->await(new TimeoutCancellation(3));
                    $this->assertSame($isError, $result->isError, $result->text);
                    $this->assertStringContainsString($text, $result->text);
                }
                // bash() over its timeout throws the timeout result, also where no ps can run
                // (slim container images ship without it; the stop's ownership check must not need it).
                $stubDir = $this->tmpDir.'/no-ps';
                $this->assertTrue(mkdir($stubDir, 0o777, true));
                file_put_contents($stubDir.'/ps', "#!/bin/sh\nexit 127\n");
                chmod($stubDir.'/ps', 0o755);
                $path = getenv('PATH');
                putenv('PATH='.$stubDir.':'.$path);
                try {
                    $timeoutScript = "bash(command: 'echo partial; exec sleep 30', timeout: 1);";
                    $timedOut = \Amp\async(static fn () => $invoker->invoke(new ToolInvocationRequestDTO(
                        $runId, 'bash-timeout', 'code_mode', ['script' => $timeoutScript, 'timeout_seconds' => 10],
                    )));
                    $consume(3);
                    $result = $timedOut->await(new TimeoutCancellation(10));
                } finally {
                    putenv(false === $path ? 'PATH' : 'PATH='.$path);
                }
                $this->assertTrue($result->isError);
                $this->assertStringStartsWith("Command timed out after 1 seconds.\n\nPartial output:\npartial", $result->text);
                $saved = $invoker->invoke(new ToolInvocationRequestDTO($runId, 'normal-load', 'session_store', ['action' => 'load', 'key' => 'prior']));
                $this->assertFalse($saved->isError, $saved->text);
                $this->assertSame('43', trim($saved->text));
            } finally {
                putenv(false === $previousSlot ? 'HATFIELD_CODE_MODE_REPLY_SLOT' : 'HATFIELD_CODE_MODE_REPLY_SLOT='.$previousSlot);
            }

            // No waiting extension invocation is attached to this owned launch.
            $orphanWorkspace = $this->tmpDir.'/orphan-workspace';
            $orphanRelease = $this->tmpDir.'/orphan-release';
            $this->assertTrue(posix_mkfifo($orphanRelease, 0600));
            $owner->launch($runId, 'orphan-standalone', $orphanWorkspace,
                'printf O > '.escapeshellarg($ready).'; read -r line < '.escapeshellarg($orphanRelease),
                hrtime(true) - 2_000_000_000, ['explicitTimeout' => 1, 'callerTimeout' => null, 'retainOutput' => false, 'attachmentOwner' => 'orphan-standalone'],
                standaloneTurn: 0);
            $await('O');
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
            (new Filesystem())->remove($container->get(HatfieldSessionStore::class)->resolveScratchDirectory($runId));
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

    public function testBootstrapDefinesEachFunctionOnItsOwnAndSkipsTakenOrBrokenOnes(): void
    {
        // The host runs a workspace copy of the bootstrap; stubs are written beside it.
        $bootstrap = $this->tmpDir.'/bootstrap.php';
        copy(\dirname(__DIR__, 4).'/src/CodingAgent/Tool/CodeMode/Resources/bootstrap.php.inc', $bootstrap);
        $declarations = [
            'toon_encode' => 'function toon_encode(mixed $value)',
            'broken' => 'function broken(',
            'probe' => "/** Docblock kept. */\n".'function probe(string $path, ?int $limit = null)',
            // A name PHP cannot declare even as the stand-in for a broken declaration: the script still runs.
            'list' => 'function list(string $path)',
            // A tool name no PHP function can have, with a declaration that names none: no file is written for it.
            'bad-name' => 'function bad-name(',
            // A declaration whose own name is taken, under another tool name: redefining would be an uncatchable fatal.
            'lengths' => 'function strlen(string $value)',
        ];
        $script = 'require '.var_export($bootstrap, true).'; hatfield_code_mode_define_functions('.var_export($declarations, true).');'
            .' $reflection = new ReflectionFunction("probe");'
            .' try { broken(1); $brokenCall = "accepted"; } catch (ToolError $error) { $brokenCall = $error->getMessage(); }'
            .' echo json_encode([$brokenCall, $reflection->getNumberOfRequiredParameters(), $reflection->getParameters()[1]->getName(), $reflection->hasReturnType()]);';
        $process = new Process([\PHP_BINARY, '-r', $script], $this->tmpDir);
        $process->run();

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        [$brokenCall, $required, $parameter, $returnType] = json_decode($process->getOutput(), true);
        // A broken declaration surfaces its reason when the script calls the function.
        $this->assertStringStartsWith('Function broken() could not be defined: its declaration is invalid (', $brokenCall);
        $this->assertSame([1, 'limit', false], [$required, $parameter, $returnType]);
        $this->assertStringContainsString('Function toon_encode() is not defined because the name is already taken.', $process->getErrorOutput());
        $this->assertStringContainsString('Function broken() could not be defined: its declaration is invalid', $process->getErrorOutput());
        $this->assertStringContainsString('Function list() is not defined: ', $process->getErrorOutput());
        $this->assertStringContainsString('Function bad-name() is not defined because its name is not a valid PHP function name.', $process->getErrorOutput());
        $this->assertStringContainsString('Function strlen() is not defined because the name is already taken.', $process->getErrorOutput());
        $this->assertStringContainsString("return hatfield_code_mode_function('probe', get_defined_vars());", (string) file_get_contents($this->tmpDir.'/functions/2.php'));
    }

    public function testFunctionsRefuseExtraArgumentsAndMcpToolSendsOnlyToolRequests(): void
    {
        $bootstrap = $this->tmpDir.'/bootstrap.php';
        copy(\dirname(__DIR__, 4).'/src/CodingAgent/Tool/CodeMode/Resources/bootstrap.php.inc', $bootstrap);
        $declarations = [
            'strlen' => 'function strlen(string $value)',
            'broken' => 'function broken(',
            'probe' => 'function probe(string $path, ?bool $flag = null)',
            // An MCP tool's function is named by its declaration, and forwards to the tool name.
            'web-search_query' => "/** Search (function web_search_wrong()). */\n".'function web_search_query(string $query)',
        ];
        // A transport that records each request and stops the call there.
        $script = 'require '.var_export(\dirname(__DIR__, 4).'/vendor/autoload.php', true).'; require '.var_export($bootstrap, true).';'
            .' $invocationId = "invocation"; $sent = []; $requests = new class { public function send($envelope) { global $sent; $request = $envelope->getMessage(); $sent[] = [$request->operation, $request->name, $request->arguments]; throw new LogicException("sent"); } };'
            .' hatfield_code_mode_define_functions('.var_export($declarations, true).');'
            .' $errors = []; foreach ([static fn () => probe("a", false, "extra"), static fn () => probe("a", false), static fn () => mcp_tool("strlen", ["value" => "x"]), static fn () => mcp_tool("other", []), static fn () => web_search_query("php")] as $call) {'
            .' try { $call(); } catch (Throwable $error) { $errors[] = $error::class.": ".$error->getMessage(); } }'
            .' echo json_encode([$errors, $sent]);';
        $process = new Process([\PHP_BINARY, '-r', $script], $this->tmpDir, ['HATFIELD_CODE_MODE_RUN' => 'run']);
        $process->run();

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertSame([
            [
                'ArgumentCountError: probe() accepts at most 2 arguments, 3 given.',
                'LogicException: sent', 'LogicException: sent', 'LogicException: sent', 'LogicException: sent',
            ],
            // The refused call sent nothing; mcp_tool() sends a tool request even for a
            // skipped function's name, which the host refuses unless it is an MCP tool.
            [
                ['function', 'probe', ['path' => 'a', 'flag' => false]],
                ['tool', 'strlen', ['value' => 'x']],
                ['tool', 'other', []],
                ['function', 'web-search_query', ['query' => 'php']],
            ],
        ], json_decode($process->getOutput(), true));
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
