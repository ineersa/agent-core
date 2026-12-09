<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Acp\Support;

use Amp\CancelledException;
use Amp\TimeoutCancellation;
use Amp\TimeoutException;
use Ineersa\AcpSdk\Client\ClientConnection;
use Ineersa\AcpSdk\JsonRpc\JsonRpcException;
use Ineersa\AcpSdk\Schema\ClientCapabilities;
use Ineersa\AcpSdk\Schema\ElicitationCapabilities;
use Ineersa\AcpSdk\Schema\ElicitationFormCapabilities;
use Ineersa\AcpSdk\Schema\ErrorCode;
use Ineersa\AcpSdk\Schema\InitializeRequest;
use Ineersa\AcpSdk\Schema\NewSessionRequest;
use Ineersa\AcpSdk\Schema\PromptResponse;
use Ineersa\AcpSdk\Schema\SessionUpdate;
use Ineersa\AcpSdk\Schema\SessionUpdate\AgentMessageChunk;
use Ineersa\AcpSdk\Schema\SessionUpdate\ToolCallUpdate;
use Ineersa\AcpSdk\Schema\StopReason;
use Ineersa\AcpSdk\Schema\ToolCallContent\Content;
use Ineersa\AcpSdk\Transport\ProcessTransport;
use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\CodingAgent\Entity\HatfieldSession;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Tests\Runtime\Controller\E2E\ControllerReplayE2eTestCase;
use Ineersa\CodingAgent\Tests\Runtime\Controller\E2E\Replay\ControllerReplaySourceMessengerConsole;
use Ineersa\CodingAgent\Tests\Runtime\Controller\E2E\Support\ControllerReplayFixtureKernel;
use Ineersa\CodingAgent\Tests\Support\Mcp\McpHttpFixture;
use Ineersa\CodingAgent\Tests\Support\OwnedProcessTree;
use Ineersa\CodingAgent\Tests\Support\ProjectDir;
use PHPUnit\Framework\Assert;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

use function Amp\async;
use function Amp\Future\await;

/**
 * Drives `hatfield acp` as an ACP client does: over its real pipes, with the SDK's client side.
 *
 * The agent process gets the isolation of the controller replay harness (project tree, settings,
 * database, home and cache under an owned temporary directory) and is asked to exit by closing its
 * input; the exit is awaited under a safety cap, never used to synchronize.
 */
abstract class AcpProcessTestCase extends ControllerReplayE2eTestCase
{
    private const int PROTOCOL_V1 = 1;

    /**
     * Safety cap for the exit of an agent asked to exit: it stops the runtime of every session first.
     * Past it, the transport kills the process and the exit code assertion fails.
     */
    private const float EXIT_GRACE = 30.0;

    /**
     * Safety cap for one scenario. The calls of a scenario synchronize on the answers of the agent; a scenario
     * that reaches it hung, and its failure reports what the agent wrote to its stderr.
     */
    private const float SCENARIO_TIMEOUT = 60.0;

    private const string COMPLETIONS_SERVER = '/tests/CodingAgent/Fixtures/cassettes/cassette-completions-server.php';
    private const string CASSETTE_DIR = '/tests/CodingAgent/Fixtures/cassettes';

    /** @var array<string, mixed> Settings of the isolated project, deep-merged over those of the harness; set before the agent starts */
    protected array $extraSettings = [];

    /** @var list<string> stderr lines of every agent started */
    protected array $agentStderr = [];

    private ?ProcessTransport $transport = null;
    private ?AcpTestClient $client = null;
    private ?string $providerBaseUrl = null;

    /** @var list<array{pid:int, start:string, cmdline:string, exe:string}> The tree of the agent last started, read while it ran; empty once it ended */
    private array $ownedAgentTree = [];

    protected function tearDown(): void
    {
        try {
            // The safety net of a scenario that ended before it could ask its agent to exit.
            $this->endWhatTheAgentLeft();
        } finally {
            parent::tearDown();
        }
    }

    protected function tempDirPrefix(): string
    {
        // The prefix admits the fixture to the scripted provider of the test container.
        return 'test-acp-';
    }

    protected function extraSettingsYaml(): string
    {
        $settings = $this->extraSettings;
        if (null !== $this->providerBaseUrl) {
            $settings['ai']['providers']['llama_cpp_test']['base_url'] = $this->providerBaseUrl;
        }

        return [] === $settings ? '' : Yaml::dump($settings, 8, 4);
    }

    /**
     * Points the isolated project's provider at a cassette server and runs the scenario against it.
     *
     * @param callable(): mixed $scenario Calls {@see startAgent()} as often as it needs agent processes
     *
     * @return mixed What the scenario returned
     */
    protected function withCompletions(string $cassette, callable $scenario): mixed
    {
        $requestLog = $this->tempDir.'/llm-requests.jsonl';
        $result = null;
        McpHttpFixture::run(
            function (string $host, int $port) use ($scenario, &$result): void {
                // The port exists only now: the settings are written again with the provider's address.
                $this->providerBaseUrl = \sprintf('http://%s:%d/v1', $host, $port);
                $this->createIsolatedProjectDir();
                $result = $scenario();
            },
            ProjectDir::get().self::COMPLETIONS_SERVER,
            [
                'HATFIELD_TEST_LLM_CASSETTE' => ProjectDir::get().self::CASSETTE_DIR.'/'.$cassette,
                'HATFIELD_TEST_LLM_REQUEST_LOG' => $requestLog,
            ],
        );

        return $result;
    }

    /**
     * Starts an agent, initializes the protocol for it and runs the scenario with the typed client calls.
     * The agent is asked to exit afterwards and its exit code asserted.
     *
     * @param callable(ClientConnection, AcpTestClient): mixed $scenario
     * @param list<string>                                     $arguments Options of the agent besides --cwd
     */
    protected function startAgent(callable $scenario, ?ClientCapabilities $capabilities = null, array $arguments = []): mixed
    {
        $logger = new TestLogger();

        $this->transport = $this->startTransport($arguments, $logger);

        $connection = new ClientConnection(
            function (): AcpTestClient {
                return $this->client = new AcpTestClient();
            },
            $this->transport,
        );
        async($connection->run(...))->ignore();

        $outcome = async(function () use ($connection, $scenario, $capabilities): mixed {
            $initialized = $connection->initialize(
                new InitializeRequest(
                    self::PROTOCOL_V1,
                    $capabilities ?? new ClientCapabilities(
                        elicitation: new ElicitationCapabilities(form: new ElicitationFormCapabilities()),
                    ),
                ),
            )->await();
            Assert::assertSame(self::PROTOCOL_V1, $initialized->protocolVersion, 'The agent did not speak protocol version 1.');

            return $scenario($connection, $this->client);
        });

        // The agent is asked to exit whatever became of the scenario, and its exit is awaited first of all.
        $failure = null;
        try {
            $result = $outcome->await(new TimeoutCancellation($this->scenarioTimeout()));
        } catch (\Throwable $e) {
            $failure = $e;
        }
        $exitCode = $this->stopAgent($logger);

        if (null !== $failure) {
            // The cancellation of a fibre surfaces as a CancelledException around the timeout.
            for ($cause = $failure; null !== $cause; $cause = $cause->getPrevious()) {
                if ($cause instanceof TimeoutException) {
                    // A hung scenario is the one failure the agent cannot report: its log says where it stood.
                    throw new TimeoutException($cause->getMessage()."\nhatfield acp stderr:\n".implode("\n", $this->agentStderr), $failure);
                }
            }

            throw $failure;
        }
        Assert::assertSame(0, $exitCode, "hatfield acp exited with code {$exitCode}:\n".implode("\n", $this->agentStderr));

        return $result;
    }

    /**
     * Safety cap for one scenario of {@see startAgent()}. What the scenario waits for is always an answer of the agent.
     */
    protected function scenarioTimeout(): float
    {
        return self::SCENARIO_TIMEOUT;
    }

    /**
     * The client goes away while its scenario still runs. The input of the agent ends as it does for a client that
     * exits, and the agent is left to end by itself: {@see startAgent()} then asserts the exit code it reached.
     */
    protected function disconnect(): void
    {
        $this->transport?->close();
    }

    /**
     * Starts an agent with the given options for a client that stays connected and says nothing. An agent that
     * refuses its options exits by itself: returns once it exited, with its exit code and what it wrote to its
     * output, which is the protocol stream and nothing else. One that serves the client instead waits for what it
     * says, and the safety cap of a scenario ends the wait.
     *
     * @param list<string> $arguments Options of the agent besides --cwd
     *
     * @return array{exitCode: int, output: string}
     */
    protected function startAgentWithoutAClient(array $arguments): array
    {
        $logger = new TestLogger();
        $transport = $this->startTransport($arguments, $logger);

        $failure = null;
        try {
            // The exit is what this waits for. The agent is asked to exit only once its output was read: closing
            // the transport ends what it delivers of that output, which is empty afterwards whatever was written.
            $exitCode = await([$transport->exitCode()], new TimeoutCancellation(self::SCENARIO_TIMEOUT))[0];
            // Once the process exited, what it left in its output is still delivered, then the reads end.
            $output = '';
            while (null !== ($line = $transport->receive())) {
                $output .= $line."\n";
            }
        } catch (CancelledException $e) {
            // A start that did not end is the one failure the agent cannot report: its log says where it stood.
            $failure = $e;
        } finally {
            // Asked to exit whatever became of the start; closing twice changes nothing.
            $transport->close();
            $this->endWhatTheAgentLeft();
            $this->agentStderr = [...$this->agentStderr, ...array_map(
                static fn (array $record): string => (string) ($record['context']['line'] ?? $record['message']),
                $logger->records,
            )];
        }
        if (null !== $failure) {
            throw new TimeoutException("hatfield acp did not exit although an option value is invalid.\nhatfield acp stderr:\n".implode("\n", $this->agentStderr), $failure);
        }

        return ['exitCode' => $exitCode, 'output' => $output];
    }

    /**
     * Lets a tool call blocked on the named pipe of the project finish: opening the pipe for reading and writing
     * never blocks, whatever waits on the other end.
     */
    protected function releaseBlockedToolCall(): void
    {
        $handle = @fopen($this->tempDir.'/release.fifo', 'r+b');
        $this->assertNotFalse($handle, 'The pipe of the blocked tool call is missing.');
        fclose($handle);
    }

    /**
     * The session controllers running in the project of this test, by pid. They are children of the agent, not of
     * the test, so the process table is where their number and their end are observed.
     *
     * @return list<string>
     */
    protected function controllerProcesses(): array
    {
        $listing = new Process(['ps', '-ww', '-eo', 'pid=,args=']);
        $listing->setTimeout(5);
        $listing->mustRun();

        $pids = [];
        foreach (explode("\n", trim($listing->getOutput())) as $line) {
            if (str_contains($line, 'agent --controller') && str_contains($line, '--cwd='.$this->tempDir)) {
                // A process that ended and waits to be reaped is listed too: it is not running.
                $pid = (int) strtok(trim($line), ' ');
                if ($this->isControllerPidAlive($pid)) {
                    $pids[] = (string) $pid;
                }
            }
        }

        return $pids;
    }

    /** @return list<array{role: string, content: string, tools: list<string>, model: string|null, reasoning_effort: string|null, system: list<string>}> Every completion request the cassette server received: the system messages it carried and the last user message */
    protected function completionRequests(): array
    {
        $path = $this->tempDir.'/llm-requests.jsonl';
        if (!is_file($path)) {
            return [];
        }

        return array_values(array_map(
            static fn (string $line): array => json_decode($line, true, 512, \JSON_THROW_ON_ERROR),
            array_filter(explode("\n", (string) file_get_contents($path))),
        ));
    }

    protected function newSession(ClientConnection $connection): string
    {
        return $connection->newSession(new NewSessionRequest(cwd: $this->tempDir, mcpServers: []))->await()->sessionId;
    }

    /** @param callable(): mixed $call */
    protected static function assertRpcError(callable $call, ErrorCode $code, string $messageContains): void
    {
        try {
            $call();
            self::fail('The call was answered where the error "'.$messageContains.'" was expected.');
        } catch (JsonRpcException $e) {
            $actual = $e->error->code;
            self::assertSame($code->value, $actual instanceof ErrorCode ? $actual->value : $actual, $e->error->message);
            self::assertStringContainsString($messageContains, $e->error->message);
        }
    }

    protected static function stopReason(PromptResponse $response): string
    {
        return $response->stopReason instanceof StopReason ? $response->stopReason->value : $response->stopReason;
    }

    /** @return list<string> */
    protected static function agentMessages(array $updates): array
    {
        return array_values(array_map(
            static fn (AgentMessageChunk $chunk): string => $chunk->content->text,
            array_filter($updates, static fn (SessionUpdate $update): bool => $update instanceof AgentMessageChunk),
        ));
    }

    /** @return list<ToolCallUpdate> */
    protected static function toolUpdates(array $updates): array
    {
        return array_values(array_filter($updates, static fn (SessionUpdate $update): bool => $update instanceof ToolCallUpdate));
    }

    /** The last update of the last tool call of the turn: how its execution ended. */
    protected static function lastToolUpdate(array $updates): ToolCallUpdate
    {
        $toolUpdates = self::toolUpdates($updates);
        self::assertNotEmpty($toolUpdates, 'The turn reported no tool call.');

        return $toolUpdates[\count($toolUpdates) - 1];
    }

    protected static function toolContent(ToolCallUpdate $update): string
    {
        $text = '';
        foreach ($update->content ?? [] as $content) {
            $text .= $content instanceof Content ? $content->content->text : '';
        }

        return $text;
    }

    /**
     * The stored rows of the sessions, read by a kernel of this test against the database of the agent.
     *
     * @param list<string> $sessionIds
     *
     * @return array<string, HatfieldSession|null> By session id
     */
    protected function storedSessions(array $sessionIds): array
    {
        return $this->withAgentDatabase(static function (ContainerInterface $container) use ($sessionIds): array {
            $store = $container->get(HatfieldSessionStore::class);
            $rows = [];
            foreach ($sessionIds as $sessionId) {
                $rows[$sessionId] = $store->findSession($sessionId);
            }

            return $rows;
        });
    }

    /** @return list<string> The ids of the sessions a listing keeps */
    protected function storedListing(): array
    {
        return $this->withAgentDatabase(static fn (ContainerInterface $container): array => array_column(
            $container->get(HatfieldSessionStore::class)->listSessions(),
            'sessionId',
        ));
    }

    /** @return list<string> The session directories of the project, by path */
    protected function sessionDirectories(): array
    {
        $directories = glob($this->tempDir.'/.hatfield/sessions/*', \GLOB_ONLYDIR) ?: [];
        sort($directories);

        return $directories;
    }

    /**
     * @template T
     *
     * @param callable(ContainerInterface): T $callback
     *
     * @return T
     */
    protected function withAgentDatabase(callable $callback): mixed
    {
        return ControllerReplayFixtureKernel::withContainer($this->tempDir, $this->tempDir.'/app_test-acp-'.$this->sessionId.'.sqlite', $callback);
    }

    /**
     * Closing the input is how a client asks an ACP agent to exit. The exit code is available once every line the
     * agent wrote to its stderr was forwarded, which is what the diagnostics of a failure are made of.
     */
    private function stopAgent(TestLogger $logger): int
    {
        // Read while the agent still heads its tree: a process that outlives it is reparented, and is no
        // descendant of this test any more.
        $this->ownedAgentTree = $this->ownedTree();
        $transport = $this->transport;
        $this->transport = null;
        $this->client = null;

        $transport->close();
        try {
            // The transport itself ends the wait once the grace period is over.
            $exitCode = await([$transport->exitCode()])[0];
        } finally {
            $this->endWhatTheAgentLeft();
            $this->agentStderr = [...$this->agentStderr, ...array_map(
                static fn (array $record): string => (string) ($record['context']['line'] ?? $record['message']),
                $logger->records,
            )];
        }

        return $exitCode;
    }

    private function startTransport(array $arguments, TestLogger $logger): ProcessTransport
    {
        $projectDir = ProjectDir::get();
        $script = $projectDir.'/bin/console';
        Assert::assertFileExists($script, 'Console not found at '.$script);

        // Controllers started by the agent relaunch their consumers through this path, as in the controller harness.
        $messengerConsole = ControllerReplaySourceMessengerConsole::install($this->tempDir, $script);
        $environment = [
            'APP_ENV' => 'test',
            'APP_DEBUG' => '1',
            // Hermetic home: the agent's user settings are not the developer's.
            'HOME' => $this->tempDir,
            'HATFIELD_CONTROLLER_TEST_DATABASE_PATH' => $this->tempDir.'/app_test-acp-'.$this->sessionId.'.sqlite',
            'HATFIELD_BINARY_PATH' => $messengerConsole,
            // Lets the test container of the controllers reach the scripted provider instead of the offline cassette.
            'HATFIELD_TEST_LLM_CASSETTE' => $this->tempDir.'/llm-cassette.json',
            // The agent process owns no session queue: each session client publishes its own to its controller.
            ...$this->controllerSubprocessEnv(),
        ];

        // The agent must be signalable by this test when it tears its tree down, and a process tagged with the id
        // of the Hatfield session this test runs in never is. The transport merges the environment of this process
        // into the agent's, so the tag is taken out of it for the start only.
        $tag = getenv('HATFIELD_SESSION_ID');
        putenv('HATFIELD_SESSION_ID');
        try {
            $transport = ProcessTransport::start(
                [\PHP_BINARY, $script, 'acp', '--cwd='.$this->tempDir, ...$arguments],
                $this->tempDir,
                $environment,
                $logger,
                self::EXIT_GRACE,
            );
        } finally {
            if (false !== $tag) {
                putenv('HATFIELD_SESSION_ID='.$tag);
            }
        }
        $this->ownedAgentTree = $this->ownedTree();

        return $transport;
    }

    /**
     * The agent and what it started, as this test owns them: the processes under this test whose command line
     * names the directory of the test. Meaningful while the agent runs, which is when its tree hangs together.
     *
     * @return list<array{pid:int, start:string, cmdline:string, exe:string}>
     */
    private function ownedTree(): array
    {
        return array_values(array_filter(
            OwnedProcessTree::descendants(getmypid()),
            fn (array $row): bool => str_contains($row['cmdline'], $this->tempDir),
        ));
    }

    /**
     * Ends the processes of the agent's tree that outlived it. The agent is asked to stop the runtime of its
     * sessions before it exits; a survivor is signalled when the ownership checks allow it. A controller carries
     * the id of its session, and such a process is never signalled by a test: it ends on its own, on the closed
     * pipe of its agent.
     */
    private function endWhatTheAgentLeft(): void
    {
        $owned = $this->ownedAgentTree;
        $this->ownedAgentTree = [];

        $survivors = array_values(array_filter($owned, OwnedProcessTree::stillAlive(...)));
        $this->terminateTrackedControllerPids(array_map(
            static fn (array $row): int => $row['pid'],
            array_filter($survivors, OwnedProcessTree::canSignal(...)),
        ));
    }
}
