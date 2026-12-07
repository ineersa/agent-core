<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Acp\Support;

use Amp\TimeoutCancellation;
use Amp\TimeoutException;
use Ineersa\AcpSdk\Client\ClientConnection;
use Ineersa\AcpSdk\Schema\ClientCapabilities;
use Ineersa\AcpSdk\Schema\ElicitationCapabilities;
use Ineersa\AcpSdk\Schema\ElicitationFormCapabilities;
use Ineersa\AcpSdk\Schema\InitializeRequest;
use Ineersa\AcpSdk\Transport\ProcessTransport;
use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\CodingAgent\Tests\Runtime\Controller\E2E\ControllerReplayE2eTestCase;
use Ineersa\CodingAgent\Tests\Runtime\Controller\E2E\Replay\ControllerReplaySourceMessengerConsole;
use Ineersa\CodingAgent\Tests\Support\Mcp\McpHttpFixture;
use Ineersa\CodingAgent\Tests\Support\ProjectDir;
use PHPUnit\Framework\Assert;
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
     */
    protected function startAgent(callable $scenario, ?ClientCapabilities $capabilities = null): mixed
    {
        $projectDir = ProjectDir::get();
        $script = $projectDir.'/bin/console';
        Assert::assertFileExists($script, 'Console not found at '.$script);

        // Controllers started by the agent relaunch their consumers through this path, as in the controller harness.
        $messengerConsole = ControllerReplaySourceMessengerConsole::install($this->tempDir, $script);
        $logger = new TestLogger();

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

        $this->transport = ProcessTransport::start(
            [\PHP_BINARY, $script, 'acp', '--cwd='.$this->tempDir],
            $this->tempDir,
            $environment,
            $logger,
            self::EXIT_GRACE,
        );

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
            $result = $outcome->await(new TimeoutCancellation(self::SCENARIO_TIMEOUT));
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
                $pids[] = (string) strtok(trim($line), ' ');
            }
        }

        return $pids;
    }

    /** @return list<array{role: string, content: string, tools: list<string>}> Every completion request the cassette server received */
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

    /**
     * Closing the input is how a client asks an ACP agent to exit. The exit code is available once every line the
     * agent wrote to its stderr was forwarded, which is what the diagnostics of a failure are made of.
     */
    private function stopAgent(TestLogger $logger): int
    {
        $transport = $this->transport;
        $this->transport = null;
        $this->client = null;

        $transport->close();
        try {
            // The transport itself ends the wait once the grace period is over.
            $exitCode = await([$transport->exitCode()])[0];
        } finally {
            $this->agentStderr = [...$this->agentStderr, ...array_map(
                static fn (array $record): string => (string) ($record['context']['line'] ?? $record['message']),
                $logger->records,
            )];
        }

        return $exitCode;
    }
}
