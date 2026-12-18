<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Tool\Cli;

use Amp\NullCancellation;
use Doctrine\DBAL\Connection;
use Ineersa\AgentCore\Application\Handler\ToolBatchCollector;
use Ineersa\AgentCore\Application\Tool\StackToolExecutionContextAccessor;
use Ineersa\AgentCore\Application\Tool\ToolContext;
use Ineersa\AgentCore\Contract\DTO\RunOperationalStatusDTO;
use Ineersa\AgentCore\Contract\Hook\CancellationTokenInterface;
use Ineersa\AgentCore\Contract\RunOperationalStatusReaderInterface;
use Ineersa\AgentCore\Contract\Tool\ActiveToolSet;
use Ineersa\AgentCore\Contract\Tool\ToolBatchStoreInterface;
use Ineersa\AgentCore\Contract\Tool\ToolCallException;
use Ineersa\AgentCore\Contract\Tool\ToolSetResolverInterface;
use Ineersa\AgentCore\Domain\Message\ExecuteToolCall;
use Ineersa\AgentCore\Domain\Message\MessageContentText;
use Ineersa\AgentCore\Domain\Run\RunState;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\AgentCore\Domain\Tool\ToolExecutionRefusal;
use Ineersa\AgentCore\Domain\Tool\ToolResult;
use Ineersa\AgentCore\Tests\Support\TestToolBatchRegistration;
use Ineersa\CodingAgent\Agent\Execution\RunStartedMetadataReader;
use Ineersa\CodingAgent\Entity\BackgroundProcessStatusEnum;
use Ineersa\CodingAgent\Mcp\Client\McpConnectionManagerInterface;
use Ineersa\CodingAgent\Mcp\Context\McpContextBuilder;
use Ineersa\CodingAgent\Mcp\Tool\McpDiscoveryService;
use Ineersa\CodingAgent\Mcp\Tool\McpResultMapper;
use Ineersa\CodingAgent\Mcp\Tool\McpToolHandler;
use Ineersa\CodingAgent\Mcp\Tool\McpToolInvoker;
use Ineersa\CodingAgent\Repository\RunOperationalProjectionRepository;
use Ineersa\CodingAgent\Runtime\Messenger\SessionSqliteQueueBrokerSupervisor;
use Ineersa\CodingAgent\Runtime\Messenger\SessionSqliteQueuePaths;
use Ineersa\CodingAgent\Runtime\Process\AppExecutableLocator;
use Ineersa\CodingAgent\Runtime\Process\RuntimeProcessConfig;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Tests\Extension\Support\RecordingExtensionToolHandler;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use Ineersa\CodingAgent\Tool\Arguments\BashArgumentsDTO;
use Ineersa\CodingAgent\Tool\BackgroundProcess\ProcessStore;
use Ineersa\CodingAgent\Tool\BackgroundProcessManager;
use Ineersa\CodingAgent\Tool\BashTool;
use Ineersa\CodingAgent\Tool\Cli\CliToolCallHandler;
use Ineersa\CodingAgent\Tool\Cli\DTO\CliToolCallDTO;
use Ineersa\CodingAgent\Tool\Cli\DTO\CliToolCallReplyDTO;
use Ineersa\CodingAgent\Tool\Cli\HatfieldCliClient;
use Ineersa\CodingAgent\Tool\NestedToolExecutor;
use Ineersa\CodingAgent\Tool\RegistryBackedToolbox;
use Ineersa\CodingAgent\Tool\ToolFilterRuntimeConfig;
use Ineersa\CodingAgent\Tool\ToolRegistryInterface;
use Ineersa\CodingAgent\Tool\ToolSurfaceModeEnum;
use Ineersa\HatfieldExt\TaskWorkflow\TaskWorkflowExtension;
use Ineersa\HatfieldExt\TaskWorkflow\Tests\Support\TestExtensionApi;
use Ineersa\HatfieldExt\TaskWorkflow\Tests\Support\WorkspaceFixture;
use Ineersa\SqliteQueue\Messenger\Transport;
use Ineersa\SqliteQueue\Messenger\TransportFactory;
use Psr\Log\NullLogger;
use Symfony\AI\Agent\Toolbox\Event\ToolCallRequested;
use Symfony\AI\Agent\Toolbox\ToolResult as SymfonyToolResult;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

use function Amp\async;
use function Amp\delay;

/**
 * The `hatfield` CLI end to end: a real bash call runs the per-session shim,
 * the CLI boots, sends its request over a live session broker on the `tool`
 * queue, and this test consumes that queue with the handler, as the tool
 * consumer does.
 *
 * @covers \Ineersa\CodingAgent\Tool\Cli\CliToolCallHandler
 * @covers \Ineersa\CodingAgent\Tool\Cli\HatfieldCliClient
 *
 * @requires OS Linux
 */
final class CliToolCallHandlerTest extends IsolatedKernelTestCase
{
    private const string PROBE = 'cli_probe';

    private string $tmpDir;

    private string $runId;

    /** One broker for the class: a booted container keeps the endpoint it first read. */
    private static ?SessionSqliteQueueBrokerSupervisor $broker = null;

    private static SessionSqliteQueuePaths $paths;

    private static string $brokerDir;

    private static ?string $previousEndpoint = null;

    private string $probeMarker;

    /** Created by a test to let a waiting probe finish without being cancelled. */
    private string $probeRelease;

    /** Unique per test: native bash paths derive from run and call, and run IDs repeat across tests. */
    private string $callId;

    public static function tearDownAfterClass(): void
    {
        if (null !== self::$broker) {
            if (null === self::$previousEndpoint) {
                unset($_SERVER['HATFIELD_SQLITE_QUEUE_ENDPOINT']);
            } else {
                $_SERVER['HATFIELD_SQLITE_QUEUE_ENDPOINT'] = self::$previousEndpoint;
            }
            self::$broker->shutdownUntil(microtime(true) + 5.0);
            self::$broker = null;
            // The shim directory the bash calls created beside the broker endpoint.
            $bin = self::$paths->endpointDirectory().'/bin';
            if (str_starts_with($bin, '/tmp/hq-') && is_dir($bin) && !is_link($bin)) {
                (new Filesystem())->remove($bin);
            }
            TestDirectoryIsolation::removeDirectory(self::$brokerDir);
        }
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmpDir = TestDirectoryIsolation::createOsTempDir('cli-tool-call');
        $this->callId = 'tc-cli-'.bin2hex(random_bytes(6));
        $container = self::getContainer();
        $this->runId = $container->get(HatfieldSessionStore::class)->createSession('CliToolCallHandlerTest');
        $container->get(RunOperationalProjectionRepository::class)->replace(new RunState($this->runId, RunStatus::Running));
        if (null === self::$broker) {
            self::$brokerDir = TestDirectoryIsolation::createOsTempDir('cli-tool-call-broker');
            $entry = \dirname(__DIR__, 4).'/bin/console';
            $locator = $this->createStub(AppExecutableLocator::class);
            $locator->method('path')->willReturn($entry);
            $locator->method('command')->willReturn([\PHP_BINARY, $entry]);
            self::$broker = new SessionSqliteQueueBrokerSupervisor(new NullLogger(), new RuntimeProcessConfig($locator, self::$brokerDir));
            self::$paths = SessionSqliteQueuePaths::forSession(self::$brokerDir, 'cli-tool-call');
            self::$broker->start(self::$paths);
            // Read when the command, the handler and bash are built, as in a session's tool consumer.
            self::$previousEndpoint = $_SERVER['HATFIELD_SQLITE_QUEUE_ENDPOINT'] ?? null;
            $_SERVER['HATFIELD_SQLITE_QUEUE_ENDPOINT'] = self::$paths->endpointPath;
        }

        // A tool that reports the context a CLI call gives it, or waits for its cancellation.
        // The registry outlives a test, so the marker is the class's.
        $this->probeMarker = self::$brokerDir.'/probe-entered';
        $this->probeRelease = self::$brokerDir.'/probe-release';
        @unlink($this->probeMarker);
        @unlink($this->probeRelease);
        $accessor = $container->get(StackToolExecutionContextAccessor::class);
        $marker = $this->probeMarker;
        $release = $this->probeRelease;
        $container->get(ToolRegistryInterface::class)->registerTool(
            name: self::PROBE,
            description: 'Probe the CLI call context. Second sentence.',
            handler: new class($accessor, $marker, $release) {
                public function __construct(private StackToolExecutionContextAccessor $accessor, private string $marker, private string $release)
                {
                }

                /** @param array<string, mixed> $arguments */
                public function __invoke(array $arguments): string|ToolResult
                {
                    $context = $this->accessor->requireCurrent();
                    if (\in_array($arguments['mode'] ?? null, ['structured', 'failed'], true)) {
                        // A typed result with data; a failed one carries its data too.
                        $failed = 'failed' === $arguments['mode'];

                        return new ToolResult($context->toolCallId(), $context->toolName(), [['type' => 'text', 'text' => $failed ? 'probe failed' : 'probe data']], isError: $failed, structuredContent: ['items' => [['id' => 1, 'title' => 'first']], 'exit' => $failed ? 1 : 0]);
                    }
                    if ('wait' === ($arguments['mode'] ?? null)) {
                        touch($this->marker);
                        // Safety cap only: the test cancels the run, or releases the probe, once the marker exists.
                        $deadline = hrtime(true) + 10_000_000_000;
                        while (!$context->cancellationToken()->isCancellationRequested() && !file_exists($this->release) && hrtime(true) < $deadline) {
                            delay(0.01);
                        }
                        // Checked once more after the release, which follows everything the test changed.
                        if (!$context->cancellationToken()->isCancellationRequested() && file_exists($this->release)) {
                            return 'probe kept running';
                        }
                        throw new ToolCallException($context->cancellationToken()->isCancellationRequested() ? 'probe cancelled' : 'probe was never cancelled', retryable: false);
                    }

                    return json_encode([
                        'human' => $context->allowsHumanInput(),
                        'count' => $arguments['count'] ?? null,
                        'tags' => $arguments['tags'] ?? null,
                        // Present only when given, so other calls print as they did.
                        ...array_intersect_key($arguments, ['fields' => true]),
                    ], \JSON_THROW_ON_ERROR);
                }
            },
            promptLine: 'probe',
            // The shape an MCP catalog hydrates: only the root is an array, nested objects stay objects.
            parametersJsonSchema: (array) json_decode('{"type": "object", "properties": {
                "mode": {"type": "string", "enum": ["context", "wait", "structured", "failed"]},
                "count": {"type": "integer", "description": "How many."},
                "tags": {"type": "array", "items": {"type": "string"}},
                "fields": {"type": "object", "properties": {"priority": {"type": "string", "enum": ["low", "high"]}}}
            }, "required": ["mode"]}', flags: \JSON_THROW_ON_ERROR),
            // A tool code mode also reaches: with code mode on, as in this project, the others leave the allowlist.
        );
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove(self::getContainer()->get(HatfieldSessionStore::class)->resolveScratchDirectory($this->runId));
        TestDirectoryIsolation::removeDirectory($this->tmpDir);
        parent::tearDown();
    }

    public function testToolsAreReachedByTheirGroupAndPrintedAsADirectCallReturnsThem(): void
    {
        $output = $this->runBash(implode('; ', [
            self::cli('tools bg_status --action list'),
            self::cli('tools '.self::PROBE.' --mode context --count 3 --tags \'["a"]\''),
            self::cli('tools'),
            self::cli('tools '.self::PROBE.' --help'),
            // Unknown: a tool the model calls itself, and the file tools a cli run does not have.
            self::cli('tools bash --command true'),
            self::cli('tools read --path x'),
            self::cli('tools ask_human --question x'),
            self::cli('tools subagent'),
            self::cli('tools read --help'),
            // Refused: the wrong group.
            self::cli('mcp bg_status --action list'),
            // Usage: a tool's own validation, a flag the schema lacks, a list passed as a flag, an unknown tool.
            self::cli('tools bg_status --action bogus'),
            self::cli('tools '.self::PROBE.' --mode context --nope 1'),
            self::cli('tools '.self::PROBE.' --mode context --tags a'),
            self::cli('tools no_such_tool'),
            self::cli('tools '.self::PROBE.' positional'),
            // The call failed: the tool's own error, unchanged.
            self::cli('tools bg_status --action log --pid 999999'),
            // `hatfield` on PATH, from another directory: the CLI runs in the session's project, and any
            // other command runs the session's own build unchanged.
            'mkdir -p '.escapeshellarg($this->tmpDir.'/elsewhere').' && cd '.escapeshellarg($this->tmpDir.'/elsewhere'),
            'echo "<<<"; hatfield tools bg_status --action list; echo ">>> $?"',
            'echo "<<<"; hatfield --version; echo ">>> $?"',
            // The commands' short help, then the application's own help and command list, unchanged.
            'echo "<<<"; hatfield tools --help; echo ">>> $?"',
            'echo "<<<"; hatfield mcp -h; echo ">>> $?"',
            // These run the app as it is, in bash's directory, so not in "elsewhere".
            'echo "<<<"; (cd .. && hatfield --help); echo ">>> $?"',
            'echo "<<<"; (cd .. && hatfield list); echo ">>> $?"',
        ]));

        $sections = self::sections($output);
        $this->assertSame(0, $sections[0]['exit'], $output);
        $this->assertStringContainsString('No background processes tracked', $sections[0]['text']);
        // The tool's own text, and the context of every CLI call: no human input, the direct call's output.
        $this->assertSame([0, '{"human":false,"count":3,"tags":["a"]}'], [$sections[1]['exit'], trim($sections[1]['text'])]);
        $this->assertSame(0, $sections[2]['exit']);
        $this->assertStringContainsString('hatfield tools '.self::PROBE.' --mode <context|wait|structured|failed> [--count <integer>] [--tags <string[]>] [--fields <{priority?: low|high}>]', $sections[2]['text']);
        $this->assertStringContainsString('Probe the CLI call context.', $sections[2]['text']);
        $this->assertStringNotContainsString('Second sentence', $sections[2]['text']);
        $this->assertDoesNotMatchRegularExpression('/^\s+(bash|read|edit|ask_human),/m', $sections[2]['text']);
        $this->assertSame(0, $sections[3]['exit']);
        $this->assertStringContainsString('How many.', $sections[3]['text']);
        foreach (['bash', 'read', 'ask_human', 'subagent', 'read'] as $index => $name) {
            $this->assertSame(2, $sections[4 + $index]['exit'], $sections[4 + $index]['text']);
            $this->assertStringContainsString('Unknown tool \\"'.$name.'\\".', $sections[4 + $index]['text']);
            $this->assertStringContainsString('List them with: hatfield tools.', $sections[4 + $index]['text']);
        }
        $this->assertSame(3, $sections[9]['exit'], $sections[9]['text']);
        $this->assertStringContainsString('Run it with: hatfield tools bg_status.', $sections[9]['text']);
        foreach ([10, 11, 12, 13, 14] as $usage) {
            $this->assertSame(2, $sections[$usage]['exit'], $sections[$usage]['text']);
        }
        $this->assertStringContainsString('Invalid arguments for hatfield tools bg_status: action: Invalid action', $sections[10]['text']);
        $this->assertStringContainsString('Call it as hatfield tools bg_status --action <list|log|stop> [--pid <integer min=1>] [--verbose].', $sections[10]['text']);
        $this->assertStringContainsString('Unknown flag --nope.', $sections[11]['text']);
        $this->assertStringContainsString('Flag --tags takes a JSON array', $sections[12]['text']);
        $this->assertStringContainsString('Unknown tool \\"no_such_tool\\".', $sections[13]['text']);
        $this->assertStringContainsString('Unexpected argument \\"positional\\"', $sections[14]['text']);
        $this->assertSame(1, $sections[15]['exit'], $sections[15]['text']);
        $this->assertStringContainsString('error:', $sections[15]['text']);
        $this->assertSame(0, $sections[16]['exit'], $sections[16]['text']);
        $this->assertStringContainsString('No background processes tracked', $sections[16]['text']);
        $this->assertFileDoesNotExist($this->tmpDir.'/elsewhere/.hatfield', 'The CLI booted in the directory bash was in.');
        $this->assertSame(0, $sections[17]['exit'], $sections[17]['text']);
        $this->assertStringStartsWith('Hatfield ', trim($sections[17]['text']));
        foreach ([18, 19] as $help) {
            // Plain lines: the help text as written, no TOON string, no ANSI codes.
            $this->assertSame([0, HatfieldCliClient::HELP], [$sections[$help]['exit'], trim($sections[$help]['text'])]);
            $this->assertStringNotContainsString("\e[", $sections[$help]['text']);
        }
        $this->assertSame(0, $sections[20]['exit'], $sections[20]['text']);
        $this->assertStringContainsString('Usage:', $sections[20]['text']);
        $this->assertSame(0, $sections[21]['exit'], $sections[21]['text']);
        $this->assertMatchesRegularExpression('/^  mcp\s+Find and call/m', $sections[21]['text']);
        $this->assertMatchesRegularExpression('/^  tools\s+List and call/m', $sections[21]['text']);
    }

    /**
     * A call prints data as JSON for jq and text unchanged; a failure writes nothing to stdout,
     * only to stderr, with its exit code, even when the failed result carries data.
     */
    public function testACallPrintsDataAsJsonAndFailuresOnStderr(): void
    {
        $sections = self::sections($this->runBash(implode('; ', [
            self::cli('tools '.self::PROBE.' --mode structured'),
            // Native arrays become JSON, including an empty processes array.
            self::cli('tools bg_status --action list'),
            // Failures, with stderr dropped: nothing reaches stdout.
            'echo "<<<"; "$HATFIELD_CLI" tools '.self::PROBE.' --mode failed 2>/dev/null; echo ">>> $?"',
            'echo "<<<"; "$HATFIELD_CLI" tools bg_status --action log --pid 999999 2>/dev/null; echo ">>> $?"',
            'echo "<<<"; "$HATFIELD_CLI" tools bg_status --action bogus 2>/dev/null; echo ">>> $?"',
            'echo "<<<"; "$HATFIELD_CLI" mcp bg_status --action list 2>/dev/null; echo ">>> $?"',
            // The same failure with stdout dropped: it is all on stderr.
            'echo "<<<"; "$HATFIELD_CLI" tools '.self::PROBE.' --mode failed 2>&1 >/dev/null; echo ">>> $?"',
        ])));

        $this->assertSame([0, '{"items":[{"id":1,"title":"first"}],"exit":0}'], [$sections[0]['exit'], trim($sections[0]['text'])]);
        $this->assertSame(0, $sections[1]['exit']);
        $this->assertSame([], json_decode($sections[1]['text'], true, flags: \JSON_THROW_ON_ERROR)['processes']);
        foreach ([2 => 1, 3 => 1, 4 => 2, 5 => 3] as $index => $exit) {
            $this->assertSame([$exit, ''], [$sections[$index]['exit'], $sections[$index]['text']]);
        }
        $this->assertSame(1, $sections[6]['exit']);
        $this->assertStringContainsString('error: probe failed', $sections[6]['text']);
    }

    public function testNativeCatalogAndProcessListsPrintJsonAndTextRemainsText(): void
    {
        $store = self::getContainer()->get(ProcessStore::class);
        $id = $store->insertRecord([
            'session_id' => $this->runId, 'pid' => 200000, 'pgid' => 300000,
            'command' => "echo first\noriginal body", 'log_path' => $this->tmpDir.'/fixture.log',
            'status_path' => $this->tmpDir.'/fixture.status', 'started_at' => new \DateTimeImmutable('2026-12-12T12:00:00Z'),
        ]);
        self::getContainer()->get(Connection::class)->update('background_process', ['backgrounded_at' => '2026-12-12 12:00:00'], ['id' => $id]);
        $store->applyFinishedByRecord($id, $this->runId, 7, BackgroundProcessStatusEnum::Finished, false, new \DateTimeImmutable('2026-12-12T12:00:01Z'));
        $sections = self::sections($this->runBash(implode('; ', [
            self::cli('tools bg_status --action list'),
            self::cli('tools bg_status --action list --verbose'),
            self::cli('tools bg_status --help'),
            self::cli('tools hatfield_docs --operation list'),
            self::cli("tools hatfield_docs --operation read --id tools | sed -n '1p'"),
        ])));
        foreach ($sections as $section) {
            $this->assertSame(0, $section['exit'], $section['text']);
        }
        $compact = json_decode($sections[0]['text'], true, flags: \JSON_THROW_ON_ERROR)['processes'];
        $this->assertCount(1, $compact);
        $this->assertSame('echo first…', $compact[0]['command']);
        $this->assertSame('finished', $compact[0]['status']);
        $this->assertSame(7, $compact[0]['exit_code']);
        $this->assertArrayNotHasKey('log_path', $compact[0]);
        $verbose = json_decode($sections[1]['text'], true, flags: \JSON_THROW_ON_ERROR)['processes'];
        $this->assertSame("echo first\noriginal body", $verbose[0]['command']);
        $this->assertSame(300000, $verbose[0]['pgid']);
        $this->assertSame($this->tmpDir.'/fixture.log', $verbose[0]['log_path']);
        $this->assertStringContainsString('[--verbose]', $sections[2]['text']);
        $documents = json_decode($sections[3]['text'], true, flags: \JSON_THROW_ON_ERROR)['documents'];
        $this->assertContains('tools', array_column($documents, 'id'));
        $this->assertStringStartsWith('# Tools', $sections[4]['text']);
    }

    public function testBundledTaskSchemasExposeSnakeCaseFlagsWithoutCamelCaseAliases(): void
    {
        $workspace = new WorkspaceFixture();
        $registry = self::getContainer()->get(ToolRegistryInterface::class);
        try {
            // The installer must not resolve through symlinks to real settings/skills.
            $this->assertSame($workspace->directory, realpath($workspace->directory));
            $this->assertSame($workspace->root, realpath($workspace->root));
            $this->assertStringStartsWith($workspace->directory.'/', $workspace->root);
            $this->assertFalse(file_exists($workspace->root.'/.hatfield'));
            $this->assertFalse(is_link($workspace->root.'/.hatfield'));
            $api = new TestExtensionApi($workspace->root, ['task_workflow' => ['repository' => 'acme/project']], $workspace);
            (new TaskWorkflowExtension())->register($api);
            $handlers = [];
            foreach ($api->tools as $tool) {
                if (!\in_array($tool->name, ['task_list', 'move_task', 'update_task'], true)) {
                    continue;
                }
                // Exercise the real bundled schemas through the CLI without GitHub actions.
                $handlers[$tool->name] = new RecordingExtensionToolHandler();
                $registry->addDynamicTool('contract_'.$tool->name, $tool->description, $handlers[$tool->name], $tool->parametersJsonSchema);
            }
            $toolSets = $this->createStub(ToolSetResolverInterface::class);
            $toolSets->method('resolve')->willReturn(new ActiveToolSet(toolNames: ['bash'], allowListNames: ['bash', 'contract_task_list', 'contract_move_task', 'contract_update_task']));
            $sections = self::sections($this->runBash(implode('; ', [
                self::cli('tools contract_task_list --help'),
                self::cli('tools contract_move_task --help'),
                self::cli('tools contract_task_list --per_page 5'),
                self::cli('tools contract_move_task --task 7 --to DONE --accepted_head abc --pr_title Title --pr_body Body'),
                self::cli('tools contract_task_list --perPage 5'),
                self::cli('tools contract_move_task --task 7 --to DONE --acceptedHead abc'),
                self::cli('tools contract_move_task --task 7 --to DONE --prTitle Title'),
                self::cli('tools contract_move_task --task 7 --to DONE --prBody Body'),
                // The listing: each tool's usage line and the first sentence of its description.
                self::cli('tools'),
            ]), toolSets: $toolSets));
            $this->assertStringContainsString('--per_page', $sections[0]['text']);
            // Help and listing carry the bounds the real schemas declare, and the listing the receipt fact as its first sentence.
            $this->assertStringContainsString('usage: "hatfield tools contract_task_list [--project <string>] [--status <TODO|IN-PROGRESS|CODE-REVIEW|DONE|CANCELLED>] [--page <integer min=1 max=1000>] [--per_page <integer min=1 max=100>]"', $sections[0]['text']);
            foreach (['accepted_head', 'pr_title', 'pr_body'] as $argument) {
                $this->assertStringContainsString('--'.$argument, $sections[1]['text']);
            }
            $this->assertStringContainsString("contract_task_list,\"hatfield tools contract_task_list [--project <string>] [--status <TODO|IN-PROGRESS|CODE-REVIEW|DONE|CANCELLED>] [--page <integer min=1 max=1000>] [--per_page <integer min=1 max=100>]\",List bounded GitHub Workflow pages including closed active issues and unfinished local workspaces.\n", $sections[8]['text']);
            $this->assertStringContainsString("contract_update_task,\"hatfield tools contract_update_task --task <string> [--title <string>] [--body <string>] [--artifact <string>] [--comment <string>]\",\"Edit the current issue title/body, or set artifact to target those edits at that document instead; the receipt omits the issue body.\"\n", $sections[8]['text']);
            $this->assertStringNotContainsString('At least one edit', $sections[8]['text']);
            $this->assertSame(0, $sections[2]['exit'], $sections[2]['text']);
            $this->assertSame(0, $sections[3]['exit'], $sections[3]['text']);
            $this->assertSame([['per_page' => 5]], $handlers['task_list']->invocations);
            $this->assertSame([['task' => '7', 'to' => 'DONE', 'accepted_head' => 'abc', 'pr_title' => 'Title', 'pr_body' => 'Body']], $handlers['move_task']->invocations);
            foreach ([4 => 'perPage', 5 => 'acceptedHead', 6 => 'prTitle', 7 => 'prBody'] as $index => $argument) {
                $this->assertSame(2, $sections[$index]['exit']);
                $this->assertStringContainsString('Unknown flag --'.$argument, $sections[$index]['text']);
            }
        } finally {
            foreach (['contract_task_list', 'contract_move_task', 'contract_update_task'] as $name) {
                $registry->removeDynamicTool($name);
            }
            $workspace->close();
        }
    }

    /** Integer and number flags show the inclusive bounds their schema declares; nothing else changes. */
    public function testUsageShowsTheInclusiveBoundsOfIntegerAndNumberFlags(): void
    {
        $schema = json_decode('{"type": "object", "properties": {
            "both": {"type": "integer", "minimum": 1, "maximum": 4000},
            "at_least": {"type": "integer", "minimum": 60},
            "at_most": {"type": "integer", "maximum": 100},
            "zero_min": {"type": "integer", "minimum": 0, "maximum": 4000},
            "zero_max": {"type": "number", "maximum": 0},
            "fraction": {"type": "number", "minimum": 0.5, "maximum": 1.5},
            "nullable": {"type": ["integer", "null"], "minimum": 1},
            "unbounded": {"type": "integer"},
            "choice": {"type": "integer", "enum": [1, 2, 3], "minimum": 1, "maximum": 3},
            "text": {"type": "string", "minimum": 1, "maximum": 5},
            "flag": {"type": "boolean", "minimum": 0},
            "untyped": {"minimum": 0, "maximum": 1},
            "worded": {"type": "integer", "minimum": "1", "maximum": "4000"}
        }}', true, flags: \JSON_THROW_ON_ERROR);

        $this->assertSame(
            'hatfield tools bounds [--both <integer min=1 max=4000>] [--at_least <integer min=60>] [--at_most <integer max=100>] [--zero_min <integer min=0 max=4000>]'
            .' [--zero_max <number max=0>] [--fraction <number min=0.5 max=1.5>] [--nullable <integer min=1>] [--unbounded <integer>] [--choice <1|2|3>]'
            .' [--text <string>] [--flag] [--untyped <json>] [--worded <integer>]',
            CliToolCallHandler::usage('tools', 'bounds', $schema),
        );
        // A required flag keeps its bounds without the brackets.
        $this->assertSame('hatfield tools bounds --both <integer min=1 max=4000>', CliToolCallHandler::usage('tools', 'bounds', ['type' => 'object', 'properties' => ['both' => $schema['properties']['both']], 'required' => ['both']]));
    }

    /** An MCP call prints the server's structured content as JSON, else its text parts; a server-reported error is a failed call. */
    public function testAnMcpCallPrintsTheServersStructuredContentOrItsText(): void
    {
        $container = self::getContainer();
        $servers = $this->createStub(McpConnectionManagerInterface::class);
        $servers->method('callTool')->willReturnCallback(static fn (string $runId, string $server, string $tool, array $arguments): array => match ($arguments['queryText'] ?? null) {
            'structured' => ['content' => [['type' => 'text', 'text' => '{"total":2}']], 'isError' => false, 'structuredContent' => ['total' => 2, 'ids' => ['a', 'b']]],
            'error' => ['content' => [['type' => 'text', 'text' => 'Server says: quota exceeded']], 'isError' => true, 'structuredContent' => ['code' => 429]],
            'resource' => ['content' => [['type' => 'resource', 'resource' => ['uri' => 'file:///notes.txt', 'mimeType' => 'text/plain', 'text' => 'resource body']], ['type' => 'resource_link', 'uri' => 'https://example.com/doc']], 'isError' => false],
            'image' => ['content' => [['type' => 'image', 'data' => base64_encode(self::png()), 'mimeType' => 'image/png']], 'isError' => false],
            default => ['content' => [['type' => 'text', 'text' => 'first part'], ['type' => 'text', 'text' => 'second part']], 'isError' => false],
        });
        $invoker = new McpToolInvoker($servers, $container->get(StackToolExecutionContextAccessor::class), $container->get(McpResultMapper::class), new NullLogger());
        $container->get(ToolRegistryInterface::class)->addDynamicTool(name: 'fixture_lookup', description: 'Look up.', parametersJsonSchema: ['type' => 'object', 'properties' => ['queryText' => ['type' => 'string']]], handler: new McpToolHandler('fixture', 'lookup', $invoker));
        $toolSets = $this->createStub(ToolSetResolverInterface::class);
        $toolSets->method('resolve')->willReturn(new ActiveToolSet(toolNames: ['bash'], allowListNames: ['bash', 'fixture_lookup']));
        try {
            $sections = self::sections($this->runBash(implode('; ', [
                self::cli('mcp fixture_lookup --queryText:stdin < <(printf structured)'),
                self::cli('mcp fixture_lookup --queryText text'),
                // Without structured content, the mapped text: a resource's text and links, an image's saved ref.
                self::cli('mcp fixture_lookup --queryText resource'),
                self::cli('mcp fixture_lookup --queryText image'),
                // The server's error: nothing on stdout, then all of it on stderr.
                'echo "<<<"; "$HATFIELD_CLI" mcp fixture_lookup --queryText error 2>/dev/null; echo ">>> $?"',
                'echo "<<<"; "$HATFIELD_CLI" mcp fixture_lookup --queryText error 2>&1 >/dev/null; echo ">>> $?"',
            ]), toolSets: $toolSets));
        } finally {
            $container->get(ToolRegistryInterface::class)->removeDynamicTool('fixture_lookup');
        }

        $this->assertSame([0, '{"total":2,"ids":["a","b"]}'], [$sections[0]['exit'], trim($sections[0]['text'])]);
        $this->assertSame([0, "first part\nsecond part"], [$sections[1]['exit'], trim($sections[1]['text'])]);
        $this->assertSame(0, $sections[2]['exit']);
        $this->assertStringContainsString('resource body', $sections[2]['text']);
        $this->assertStringContainsString('[MCP resource: https://example.com/doc]', $sections[2]['text']);
        $this->assertSame(0, $sections[3]['exit']);
        $this->assertStringContainsString('[MCP image saved: ', $sections[3]['text']);
        $this->assertSame([1, ''], [$sections[4]['exit'], $sections[4]['text']]);
        $this->assertSame(1, $sections[5]['exit']);
        $this->assertStringContainsString('Server says: quota exceeded', $sections[5]['text']);
        $this->assertStringNotContainsString('429', $sections[5]['text']);
    }

    /**
     * An untyped flag takes any JSON value, or a plain string when it is not JSON; structured content prints as
     * JSON, so a stored string stays a quoted JSON string for jq.
     */
    public function testUntypedFlagsTakeJsonAndStructuredStringsStayJson(): void
    {
        $sections = self::sections($this->runBash(implode('; ', [
            self::cli('tools session_store --action save --key object --value \'{"n":1}\''),
            self::cli('tools session_store --action save --key number --value 123'),
            self::cli('tools session_store --action save --key word --value abc'),
            self::cli('tools session_store --action save --key quoted --value \'"123"\''),
            self::cli('tools session_store --action save --key boolean_word --value \'"true"\''),
            self::cli('tools session_store --action load --key object'),
            self::cli('tools session_store --action load --key number'),
            self::cli('tools session_store --action load --key word'),
            self::cli('tools session_store --action load --key quoted'),
            self::cli('tools session_store --action load --key boolean_word'),
            self::cli('tools session_store --help'),
        ])));

        foreach (range(0, 4) as $index) {
            $this->assertSame(0, $sections[$index]['exit'], $sections[$index]['text']);
        }
        $this->assertSame(['{"n":1}', '123', '"abc"', '"123"', '"true"'], array_map(static fn (array $section): string => trim($section['text']), \array_slice($sections, 5, 5)));
        $this->assertStringContainsString('[--value <json>]', $sections[10]['text']);
        $this->assertStringContainsString('Any JSON value, or a plain string.', $sections[10]['text']);
    }

    public function testStdinIsOneArgumentWithNormalSchemaTypingAndLiteralValuesUnchanged(): void
    {
        $sections = self::sections($this->runBash(implode('; ', [
            self::cli('tools '.self::PROBE.' --mode context --tags:stdin <<< \'["first", "second"]\''),
            self::cli("tools session_store --action save --key note --value:stdin <<< '--first\n\$HOME'"),
            self::cli('tools session_store --action load --key note'),
            self::cli('tools session_store --action save --key literal --value @-'),
            self::cli('tools session_store --action load --key literal'),
        ])));
        $this->assertSame([0, 0, 0, 0, 0], array_column($sections, 'exit'));
        $this->assertSame(['first', 'second'], json_decode($sections[0]['text'], true, flags: \JSON_THROW_ON_ERROR)['tags']);
        $this->assertSame("--first\n\$HOME\n", json_decode($sections[2]['text'], true, flags: \JSON_THROW_ON_ERROR));
        $this->assertSame('"@-"', trim($sections[4]['text']));
    }

    public function testStdinUsageErrorsDoNotInvokeTheTool(): void
    {
        $call = 'tools '.self::PROBE.' --mode context --tags:stdin';
        $sections = self::sections($this->runBash(implode('; ', [
            self::cli($call.' --fields:stdin </dev/null'),
            self::cli($call.' --tags \'[]\' </dev/null'),
            self::cli($call.' </dev/null'),
            self::cli($call.' < <(printf "\\377")'),
            self::cli($call.' < <(head -c 262145 /dev/zero)'),
            self::cli($call.' --help </dev/null'),
        ])));
        $this->assertSame([2, 2, 2, 2, 2, 0], array_column($sections, 'exit'));
        foreach (['one flag', 'more than once', 'empty', 'UTF-8', '262144 bytes'] as $index => $reason) {
            $this->assertStringContainsString($reason, $sections[$index]['text']);
        }
        $this->assertStringContainsString('How many.', $sections[5]['text']);
    }

    public function testStdinSyntaxAndOwnershipAreCheckedBeforeReadingAndTheLimitIsInclusive(): void
    {
        $call = 'tools '.self::PROBE.' --mode context';
        $sections = self::sections($this->runBash(implode('; ', [
            self::cli($call.' --tags:stdin --tags:stdin </dev/null'),
            self::cli($call.' --:stdin </dev/null'),
            self::cli($call.' --tags:stdin=oops </dev/null'),
            'echo "<<<"; env -u HATFIELD_CLI_RUN "$HATFIELD_CLI" '.$call.' --tags:stdin </dev/null; echo ">>> $?"',
            // Whitespace-padded JSON keeps the actual result small.
            self::cli($call.' --tags:stdin < <(printf "%262144s" "[]")'),
        ])));
        $this->assertSame([2, 2, 2, 3, 0], array_column($sections, 'exit'));
        $this->assertStringContainsString('Flag --tags is given more than once', $sections[0]['text']);
        $this->assertStringContainsString('Missing argument name', $sections[1]['text']);
        $this->assertStringContainsString('without a value', $sections[2]['text']);
        $this->assertStringContainsString('No bash call owns this command', $sections[3]['text']);
        $this->assertSame([], json_decode($sections[4]['text'], true, flags: \JSON_THROW_ON_ERROR)['tags']);
    }

    /** A list or object is JSON on its own flag; only invalid JSON is the CLI's usage error. */
    public function testListAndObjectFlagsTakeJson(): void
    {
        $sections = self::sections($this->runBash(implode('; ', [
            self::cli('tools '.self::PROBE.' --mode context --tags \'["ui"]\' --fields \'{"priority":"high"}\''),
            self::cli('tools '.self::PROBE.' --mode context --tags \'["ui"\''),
            self::cli('tools '.self::PROBE.' --mode context --json \'{"tags":["ui"]}\''),
            self::cli('tools '.self::PROBE.' --mode context --tags \'["a"]\' --tags \'["b"]\''),
        ])));

        $this->assertSame([0, '{"human":false,"count":null,"tags":["ui"],"fields":{"priority":"high"}}'], [$sections[0]['exit'], trim($sections[0]['text'])]);
        foreach ([1, 2, 3] as $usage) {
            $this->assertSame(2, $sections[$usage]['exit'], $sections[$usage]['text']);
        }
        // The decoder's own message beside the CLI's.
        $this->assertStringContainsString('Flag --tags takes a JSON array, e.g. --tags \'[\"a\"]\' (Syntax error).', $sections[1]['text']);
        $this->assertStringContainsString('Unknown flag --json.', $sections[2]['text']);
        $this->assertStringContainsString('Flag --tags is given more than once.', $sections[3]['text']);
    }

    /** The usage line shows a list or object flag's JSON shape, cut short when deep or long. */
    public function testUsageShowsTheShapeOfListAndObjectFlags(): void
    {
        $schema = json_decode('{"type": "object", "required": ["labels"], "properties": {
            "labels": {"type": "array", "items": {"type": "string"}},
            "fields": {"type": "object", "required": ["priority"], "properties": {
                "priority": {"enum": ["low", "high"]},
                "owner": {"type": "object", "properties": {"team": {"type": "object", "properties": {"id": {"type": "integer"}}}}},
                "steps": {"type": "array", "items": {"enum": ["a", "b"]}}
            }},
            "anything": {"type": "object"},
            "either": {"type": "array", "items": {"anyOf": [{"type": "string"}, {"type": "integer"}]}},
            "long": {"type": "object", "properties": {
                "first_long_property_name": {"type": "string"}, "second_long_property_name": {"type": "string"},
                "third_long_property_name": {"type": "string"}, "fourth_long_property_name": {"type": "string"}
            }}
        }}', true, flags: \JSON_THROW_ON_ERROR);

        $this->assertSame(
            'hatfield mcp make --labels <string[]> [--fields <{priority: low|high, owner?: {team?: {id?: …}}, steps?: (a|b)[]}>] [--anything <{…}>] [--either <json[]>]'
            .' [--long <{first_long_property_name?: string, second_long_property_name?: string, …}>]',
            CliToolCallHandler::usage('mcp', 'make', $schema),
        );
    }

    /** A hook that stops the call is a refusal, with the hook's own message, never the tool's output. */
    public function testAHookRefusalIsRefused(): void
    {
        $dispatcher = self::getContainer()->get('event_dispatcher');
        $refuse = static function (ToolCallRequested $event): void {
            if (self::PROBE === $event->getToolCall()->getName()) {
                $event->setResult(new SymfonyToolResult($event->getToolCall(), new ToolExecutionRefusal('Denied by the hook: no human can approve this call.')));
            }
        };
        $dispatcher->addListener(ToolCallRequested::class, $refuse);
        try {
            $sections = self::sections($this->runBash(self::cli('tools '.self::PROBE.' --mode context').' && echo next-ran'));
        } finally {
            $dispatcher->removeListener(ToolCallRequested::class, $refuse);
        }

        $this->assertSame(3, $sections[0]['exit'], $sections[0]['text']);
        $this->assertStringContainsString('Denied by the hook: no human can approve this call.', $sections[0]['text']);
        $this->assertStringNotContainsString('next-ran', $sections[0]['text']);
    }

    /** Backgrounded while a CLI call runs, bash keeps the call alive through the turn's cancellation. */
    public function testACallBackgroundedWhileRunningSurvivesTheTurnsCancellation(): void
    {
        $result = $this->tmpDir.'/backgrounded.out';
        $cancelled = false;
        $status = $this->createStub(RunOperationalStatusReaderInterface::class);
        $status->method('findOperationalStatus')->willReturnCallback(static function () use (&$cancelled): RunOperationalStatusDTO {
            return new RunOperationalStatusDTO($cancelled ? RunStatus::Cancelling : RunStatus::Running, 0);
        });
        // As Ctrl+B does, once the CLI call runs: the call's token was built while bash was in the foreground.
        $manager = self::getContainer()->get(BackgroundProcessManager::class);
        $marker = $this->probeMarker;
        $runId = $this->runId;
        $callId = $this->callId;
        $backgrounder = async(function () use ($manager, $marker, $runId, $callId): void {
            // Safety cap only: the probe's marker and the bash row are the readiness signals.
            $deadline = hrtime(true) + 10_000_000_000;
            $selected = [];
            while (([] === $selected || !file_exists($marker)) && hrtime(true) < $deadline) {
                $selected = array_values(array_filter($manager->foregroundTools($runId), static fn ($tool): bool => $callId === $tool->toolCallId));
                delay(0.02);
            }
            $this->assertNotSame([], $selected);
            $this->assertTrue($manager->requestBackground($runId, $selected[0]->id, $callId));
        });
        $release = $this->probeRelease;

        $this->runBash('{ '.self::cli('tools '.self::PROBE.' --mode wait').'; } > '.escapeshellarg($result.'.tmp').' 2>&1; mv '.escapeshellarg($result.'.tmp').' '.escapeshellarg($result),
            status: $status, until: static function () use (&$cancelled, $release, $result): bool {
                // Bash returned backgrounded: cancel the turn, then let the probe check its token once more.
                if (!$cancelled) {
                    $cancelled = true;
                    touch($release);
                }

                return file_exists($result);
            });
        $backgrounder->await();

        $this->assertStringContainsString('probe kept running', (string) file_get_contents($result));
        $this->assertStringContainsString('>>> 0', (string) file_get_contents($result));
    }

    public function testTheOwningCallsToolSetDecides(): void
    {
        $resolved = [];
        $toolSets = $this->createStub(ToolSetResolverInterface::class);
        $toolSets->method('resolve')->willReturnCallback(static function (string $ref, ?int $turn, ?string $run) use (&$resolved): ActiveToolSet {
            $resolved[] = [$ref, $turn, $run];

            return new ActiveToolSet(toolNames: ['bash'], allowListNames: ['bash', self::PROBE]);
        });

        $output = $this->runBash(self::cli('tools '.self::PROBE.' --mode context').'; '.self::cli('tools bg_status --action list'), toolSets: $toolSets);

        $sections = self::sections($output);
        $this->assertSame(0, $sections[0]['exit'], $output);
        // A tool outside the call's set is unknown to it.
        $this->assertSame(2, $sections[1]['exit'], $output);
        $this->assertStringContainsString("error: \"Unknown tool \\\"bg_status\\\".\"\nhint: \"List them with: hatfield tools.\"", $sections[1]['text']);
        // The owning call's own run and turn, with its batch's tool set reference.
        $this->assertSame([['toolset:run:'.$this->runId.':turn:1', 1, $this->runId]], array_unique($resolved, \SORT_REGULAR));
    }

    public function testRunCancellationCancelsARunningCliCall(): void
    {
        $marker = $this->probeMarker;
        $status = $this->createStub(RunOperationalStatusReaderInterface::class);
        $status->method('findOperationalStatus')->willReturnCallback(static fn () => new RunOperationalStatusDTO(
            file_exists($marker) ? RunStatus::Cancelling : RunStatus::Running, 0,
        ));

        $sections = self::sections($this->runBash(self::cli('tools '.self::PROBE.' --mode wait'), status: $status));

        $this->assertSame(1, $sections[0]['exit']);
        $this->assertStringContainsString('probe cancelled', $sections[0]['text']);
    }

    public function testARequestIsRefusedWithoutARunningOwningBashCall(): void
    {
        $handler = $this->handler();
        $replies = $this->transport(CliToolCallHandler::REPLY_QUEUE_PREFIX.str_repeat('a', 32));
        $request = fn (string $owner, string $name = 'bg_status'): CliToolCallDTO => new CliToolCallDTO(str_repeat('a', 32), $this->runId, $owner, 'tools', 'call', $name, flags: ['action' => 'list']);
        try {
            // A hand-written request: no owner, a bash call that never ran, then one that ran and exited.
            $this->runBash('true');
            foreach (['not json', json_encode([1, 'step-cli', 'never-ran']), json_encode([1, 'step-cli', $this->callId])] as $owner) {
                $handler($request((string) $owner));
                $reply = $this->receive($replies);
                $this->assertSame(3, $reply->exitCode, $reply->output);
            }
            $this->assertStringContainsString('no longer running', $reply->output);
            // The direct tools are refused before the owner is even looked at.
            $handler($request('not json', 'bash'));
            $this->assertSame(3, $this->receive($replies)->exitCode);
        } finally {
            $replies->close();
        }
    }

    public function testAScheduledOrScriptBashCallOwnsNoCliCall(): void
    {
        // No step: the bash call of a scheduled job, run without a model turn.
        $output = $this->runBash('echo "owner=${HATFIELD_CLI_OWNER:-none} shim=${HATFIELD_CLI:-none}"', stepId: null);

        $this->assertStringContainsString('owner=none shim=none', $output);
    }

    public function testTheDirectSurfaceHasNoCli(): void
    {
        $filters = self::getContainer()->get(ToolFilterRuntimeConfig::class);
        $filters->surface = ToolSurfaceModeEnum::Direct;
        $replies = $this->transport(CliToolCallHandler::REPLY_QUEUE_PREFIX.str_repeat('b', 32));
        try {
            $output = $this->runBash('echo "owner=${HATFIELD_CLI_OWNER:-none} shim=${HATFIELD_CLI:-none}"');
            $this->assertStringContainsString('owner=none shim=none', $output);

            // A hand-written request naming the call is refused too.
            ($this->handler())(new CliToolCallDTO(str_repeat('b', 32), $this->runId, (string) json_encode([1, 'step-cli', $this->callId]), 'tools', 'list'));
            $reply = $this->receive($replies);
            $this->assertSame(3, $reply->exitCode);
            $this->assertStringContainsString('not available in this session', $reply->output);
        } finally {
            $filters->surface = ToolSurfaceModeEnum::Cli;
            $replies->close();
        }
    }

    public function testABackgroundedBashCallUsesItsLaunchingTurnAfterItsBatchIsGone(): void
    {
        $result = $this->tmpDir.'/background.out';
        $resolved = [];
        $toolSets = $this->createStub(ToolSetResolverInterface::class);
        $toolSets->method('resolve')->willReturnCallback(static function (string $ref, ?int $turn, ?string $run) use (&$resolved): ActiveToolSet {
            $resolved[] = [$ref, $turn, $run];

            return new ActiveToolSet(toolNames: ['bash'], allowListNames: ['bash', 'bg_status']);
        });
        // The batch of a backgrounded call is settled and deleted while its job runs.
        $batches = $this->createStub(ToolBatchStoreInterface::class);

        $this->runBash(self::cli('tools bg_status --action list').' > '.escapeshellarg($result.'.tmp').' 2>&1; echo "exit=$?" >> '.escapeshellarg($result.'.tmp').'; mv '.escapeshellarg($result.'.tmp').' '.escapeshellarg($result),
            toolSets: $toolSets, batches: $batches, backgrounded: true, until: static fn (): bool => file_exists($result));

        $text = (string) file_get_contents($result);
        $this->assertStringContainsString('exit=0', $text);
        $this->assertSame([['registered', 1, $this->runId]], array_unique($resolved, \SORT_REGULAR));
    }

    /**
     * Runs one bash call of a model turn while consuming the `tool` queue with
     * the handler, and returns the call's output.
     *
     * @param (\Closure(): bool)|null $until for a backgrounded call: consume until this holds
     */
    private function runBash(
        string $command,
        ?ToolSetResolverInterface $toolSets = null,
        ?RunOperationalStatusReaderInterface $status = null,
        ?ToolBatchStoreInterface $batches = null,
        ?string $stepId = 'step-cli',
        bool $backgrounded = false,
        ?\Closure $until = null,
    ): string {
        $container = self::getContainer();
        if (null !== $stepId) {
            $real = $container->get(ToolBatchStoreInterface::class);
            TestToolBatchRegistration::register(new ToolBatchCollector($real), $real, $this->runId, 1, $stepId, [new ExecuteToolCall(
                runId: $this->runId, turnNo: 1, stepId: $stepId, attempt: 1, idempotencyKey: 'bash-'.$this->callId, toolCallId: $this->callId,
                toolName: 'bash', args: ['command' => $command, 'backgrounded' => $backgrounded], orderIndex: 0,
                toolsRef: 'toolset:run:'.$this->runId.':turn:1',
            )]);
        }
        $handler = $this->handler($toolSets, $status, $batches);
        $requests = $this->transport('tool');
        $done = false;
        $consumer = async(function () use ($requests, $handler, &$done): void {
            while (!$done) {
                foreach ($requests->get() as $envelope) {
                    $requests->ack($envelope);
                    $message = $envelope->getMessage();
                    $this->assertInstanceOf(CliToolCallDTO::class, $message);
                    $handler($message);
                }
                $requests->wait(100, new NullCancellation());
            }
        });
        $context = new ToolContext($this->runId, 1, $this->callId, 'bash', $this->createStub(CancellationTokenInterface::class), 60, stepId: $stepId);
        try {
            $result = $container->get(StackToolExecutionContextAccessor::class)->with($context,
                static fn (): ToolResult => $container->get(BashTool::class)(new BashArgumentsDTO(command: $command, backgrounded: $backgrounded)));
            if (null !== $until) {
                // Safety cap only: the job's own output file is the readiness signal.
                $deadline = hrtime(true) + 20_000_000_000;
                while (!$until() && hrtime(true) < $deadline) {
                    delay(0.02);
                }
            }
        } finally {
            $done = true;
            $consumer->await();
            $requests->close();
        }

        return MessageContentText::join($result->content, textPartsOnly: true);
    }

    private function handler(?ToolSetResolverInterface $toolSets = null, ?RunOperationalStatusReaderInterface $status = null, ?ToolBatchStoreInterface $batches = null): CliToolCallHandler
    {
        $container = self::getContainer();

        return new CliToolCallHandler(
            $container->get(ValidatorInterface::class),
            $batches ?? $container->get(ToolBatchStoreInterface::class),
            $container->get(BackgroundProcessManager::class),
            $status ?? $container->get(RunOperationalStatusReaderInterface::class),
            $container->get(StackToolExecutionContextAccessor::class),
            $container->get(NestedToolExecutor::class),
            $toolSets ?? $container->get(ToolSetResolverInterface::class),
            $container->get(ToolRegistryInterface::class),
            $container->get(RegistryBackedToolbox::class),
            $container->get(McpDiscoveryService::class),
            $container->get(McpContextBuilder::class),
            $container->get(RunStartedMetadataReader::class),
            $container->get(NormalizerInterface::class),
            $container->get(ToolFilterRuntimeConfig::class),
            new TransportFactory(),
            new PhpSerializer(),
            new NullLogger(),
            self::$paths->endpointPath,
        );
    }

    private function transport(string $queue): Transport
    {
        return (new TransportFactory())->createTransport('sqlite-queue://'.$queue, ['endpoint' => self::$paths->endpointPath], new PhpSerializer());
    }

    private function receive(Transport $replies): CliToolCallReplyDTO
    {
        // The handler sent the reply before returning; a bounded wait covers broker delivery.
        for ($attempt = 0; $attempt < 50; ++$attempt) {
            foreach ($replies->get() as $envelope) {
                $replies->ack($envelope);
                $reply = $envelope->getMessage();
                $this->assertInstanceOf(CliToolCallReplyDTO::class, $reply);

                return $reply;
            }
            $replies->wait(100, new NullCancellation());
        }
        $this->fail('No reply arrived.');
    }

    private static function cli(string $arguments): string
    {
        return 'echo "<<<"; "$HATFIELD_CLI" '.$arguments.'; echo ">>> $?"';
    }

    /** @return list<array{exit: int, text: string}> */
    private static function sections(string $output): array
    {
        preg_match_all('/<<<\n(.*?)>>> (\d+)/s', $output, $matches, \PREG_SET_ORDER);

        return array_map(static fn (array $match): array => ['exit' => (int) $match[2], 'text' => $match[1]], $matches);
    }

    /** A valid 1x1 PNG. */
    private static function png(): string
    {
        $image = imagecreatetruecolor(1, 1);
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }
}
