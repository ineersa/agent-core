<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Acp\Support;

use Amp\Future;
use Ineersa\AcpSdk\Client\ClientConnection;
use Ineersa\AcpSdk\Schema\ClientCapabilities;
use Ineersa\AcpSdk\Schema\ContentBlock\Text;
use Ineersa\AcpSdk\Schema\CreateElicitationRequest;
use Ineersa\AcpSdk\Schema\PromptRequest;
use Ineersa\AcpSdk\Schema\PromptResponse;
use Ineersa\AcpSdk\Schema\RequestPermissionRequest;
use Ineersa\AcpSdk\Schema\SessionUpdate;
use Ineersa\AcpSdk\Schema\SessionUpdate\ToolCall;
use Ineersa\AcpSdk\Schema\SessionUpdate\ToolCallUpdate;
use Ineersa\AcpSdk\Schema\ToolCallStatus;
use Ineersa\CodingAgent\Tests\Support\ExtensionAgentCassetteConnection;
use Ineersa\CodingAgent\Tests\Support\ProjectDir;
use PHPUnit\Framework\AssertionFailedError;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\HttpClient;

use function Amp\Future\awaitFirst;

/**
 * The acceptance scenarios against a live Hatfield: the process tests of {@see AcpProcessTestCase} with a real
 * model where they have a cassette.
 *
 * `castor test:acp-live` is the only way to run them: every concrete class carries the group `acp-live`, which the
 * regular test selection excludes. It exports the connection of the operator (llama_cpp/flash),
 * which lands in the settings of the isolated project of each scenario, and the test container of the controllers
 * records every request they make to the model ({@see ProviderCassetteHttpClientFactory}). A scenario asserts on
 * protocol facts and on those recorded requests, never on what the model says.
 *
 * The recording client hands the controller the answer of the model whole, once it is complete: the first report of
 * a turn that only answers arrives when the model is done. A scenario that needs the turn to be at work gives it a
 * command to run, and waits for the report that the command runs.
 */
abstract class AcpLiveTestCase extends AcpProcessTestCase
{
    private const string MODEL = 'llama_cpp/flash';
    private const float SCENARIO_TIMEOUT = 120.0;

    /**
     * Names the tool and its exact arguments, and a command that keeps the turn at work for a while. Nothing in
     * SafeGuard matches `sleep`: no approval is asked for it.
     */
    private const string WAIT_PROMPT = 'Call the bash tool with the command `sleep 12` and wait for it to finish. Do not run it in the background. When it has finished, reply with the single word: done.';

    /** How much of a text the report of a failure quotes. */
    private const int EXCERPT_LENGTH = 300;

    /**
     * How the turns of the agents ended, in the order the scenarios read them. {@see stopReason()} is static, as the
     * scenarios use it, so this is too; {@see startAgent()} empties it for each agent.
     *
     * @var list<string>
     */
    protected static array $turnEnds = [];

    /** Whether the model was asked in this process, and what it said: null once it answered. */
    private static bool $modelAsked = false;
    private static ?string $modelBlocker = null;

    /** The client of the agent last started: it holds what the agent reported, for the report of a failure. */
    private ?AcpTestClient $clientOfTheAgent = null;

    /**
     * Before any scenario, once per run: the model answers. A run that cannot reach its model proves nothing, so no
     * scenario runs: each is reported with the exact blocker, and none is skipped.
     */
    public static function setUpBeforeClass(): void
    {
        // Without the connection of the operator there is nothing to ask: setUp() of each scenario says how to run them.
        $capture = getenv('HATFIELD_PRIVATE_CASSETTE_DIR');
        if (!self::$modelAsked && \is_string($capture) && '' !== $capture) {
            self::$modelAsked = true;
            self::$modelBlocker = self::modelBlocker(ExtensionAgentCassetteConnection::scenarioProviderForEnvironment());
        }

        if (self::$modelAsked && null !== self::$modelBlocker) {
            throw new \RuntimeException(self::$modelBlocker);
        }
    }

    protected function setUp(): void
    {
        $runId = getenv('HATFIELD_QA_RUN_ID');
        $this->assertIsString($runId, 'The live scenarios run under a QA run id: run them with `castor test:acp-live`.');

        // The connection of the operator, as the task exported it. Without it the suite proves nothing, so it fails.
        $capture = getenv('HATFIELD_PRIVATE_CASSETTE_DIR');
        $this->assertIsString($capture, 'The live scenarios need the connection of the operator: run them with `castor test:acp-live`.');
        $this->assertNotSame('', $capture, 'The live scenarios need the connection of the operator: run them with `castor test:acp-live`.');
        $connection = ExtensionAgentCassetteConnection::scenarioProviderForEnvironment();
        $this->assertNotSame(
            ExtensionAgentCassetteConnection::REPLAY_BASE_URL,
            $connection['base_url'],
            'The task exported no connection of the operator (connection.yaml): run the scenarios with `castor test:acp-live`.',
        );
        $this->assertConnectionIsPrivateToTheRun($capture, $runId);

        // Set before the project of the scenario is created: its settings take the provider from here.
        $this->extraSettings['ai']['providers']['llama_cpp'] = $connection;

        parent::setUp();

        // The project of the scenario, with the connection in its settings, is inside the run directory of this run.
        $this->assertStringStartsWith(ProjectDir::get().'/var/tmp/'.$runId.'/', (string) realpath($this->tempDir));
    }

    protected function tearDown(): void
    {
        // A scenario whose setUp stopped before it had a project is the failure of the test: nothing else is
        // looked for in it.
        if (!isset($this->tempDir) || '' === $this->tempDir) {
            parent::tearDown();

            return;
        }

        $failure = null;
        try {
            parent::tearDown();
        } catch (\Throwable $e) {
            // Reported together with the survivors of the scenario: both belong in the failure of the test.
            $failure = $e;
        }

        // On a pass and on a failure alike: the agent, its controllers, their consumers and the servers they
        // started are gone. The agent ends the runtime of its sessions before it exits, so none outlives the exit.
        $left = $this->processesOfTheRun();
        if ([] !== $left) {
            $this->fail(
                "Processes raised in the environment of the scenario survived it:\n".implode("\n", $left)
                .(null === $failure ? '' : "\nThe teardown failed too:\n".$failure->getMessage()),
            );
        }
        if (null !== $failure) {
            throw $failure;
        }
    }

    /**
     * A live model is slower than a cassette, and the turns of the scenarios run commands of 12 s and of 20 s: the
     * cap of a cassette-backed scenario would be a deadline here. This one is a safety cap. Nothing waits for it;
     * a scenario ends on its own events, and the longest took a quarter of it.
     */
    protected function scenarioTimeout(): float
    {
        return self::SCENARIO_TIMEOUT;
    }

    /**
     * The processes that carry the id of this run in their environment, other than this process and its parents:
     * everything the task and the agents it started raised, down to a command a turn ran and a server of an MCP
     * configuration, for as long as it runs. This is the leak check of a QA run, read after each scenario and not
     * only after the run.
     *
     * @return list<string>
     */
    protected function processesOfTheRun(): array
    {
        require_once \dirname(__DIR__, 4).'/.castor/helpers.php';

        return array_map(
            static fn (array $process): string => $process['pid'].' (ppid '.$process['ppid'].'): '.$process['cmd'].' [cwd '.$process['cwd'].']',
            \CastorTasks\collect_qa_check_run_leaked_processes((string) getenv('HATFIELD_QA_RUN_ID')),
        );
    }

    /**
     * The scenario runs against an agent started on the model the suite is about, as `hatfield acp
     * --model=llama_cpp/flash` starts one. An assertion that fails while the agent is started says what the agent
     * reported, whichever assertion it is: {@see whatTheAgentReported()} is added to its message here.
     */
    protected function startAgent(callable $scenario, ?ClientCapabilities $capabilities = null, array $arguments = []): mixed
    {
        self::$turnEnds = [];
        $this->clientOfTheAgent = null;

        try {
            return parent::startAgent(
                function (ClientConnection $connection, AcpTestClient $client) use ($scenario): mixed {
                    $this->clientOfTheAgent = $client;

                    return $scenario($connection, $client);
                },
                $capabilities,
                ['--model='.self::MODEL, ...$arguments],
            );
        } catch (AssertionFailedError $failure) {
            throw $this->withWhatTheAgentReported($failure);
        }
    }

    /** The failure, with what the agent reported said after its message. */
    protected function withWhatTheAgentReported(AssertionFailedError $failure, ?AcpTestClient $client = null): AssertionFailedError
    {
        return new AssertionFailedError($failure->getMessage()."\n".$this->whatTheAgentReported($client), 0, $failure);
    }

    /**
     * How the turn ended. Every scenario reads the end of its turn through here, so that the report of a failure
     * says how it ended without a scenario telling.
     */
    protected static function stopReason(PromptResponse $response): string
    {
        $reason = parent::stopReason($response);
        self::$turnEnds[] = $reason;

        return $reason;
    }

    /**
     * What the agent reported, for the message of an assertion that failed: how the turns ended, and session by
     * session what it told the client, what it asked of it and what the assistant said. An assertion that fails
     * while the agent is started gets it by itself; one that fails after the agent is gone, on the recording of what
     * it asked the model, asks for it.
     */
    protected function whatTheAgentReported(?AcpTestClient $client = null): string
    {
        $lines = ['How the turns ended: '.([] === self::$turnEnds ? 'no turn was read to its end' : implode(', ', self::$turnEnds)).'.'];

        $client ??= $this->clientOfTheAgent;
        if (null !== $client) {
            foreach (array_values(array_unique($client->reportedSessionIds())) as $sessionId) {
                $lines[] = "Session {$sessionId}, ".self::reported($client->updatesFor($sessionId));
            }

            $approvals = array_map(static fn (RequestPermissionRequest $request): string => (string) $request->toolCall->title, $client->permissionRequests);
            $questions = array_map(static fn (CreateElicitationRequest $request): string => $request::class, $client->elicitationRequests);
            $lines[] = 'Approvals asked: '.([] === $approvals ? 'none' : implode(', ', $approvals)).'; questions asked: '.([] === $questions ? 'none' : implode(', ', $questions));
        }

        return implode("\n", $lines);
    }

    /**
     * A report the scenario waits for while its turn runs. A model that skipped what produces the report ends the
     * turn instead: that is said, not left to the safety cap as a hang.
     *
     * @param callable(SessionUpdate): bool $predicate
     */
    protected function awaitReport(AcpTestClient $client, string $sessionId, callable $predicate, string $what, Future $turn): SessionUpdate
    {
        $ended = $turn->map(static function (PromptResponse $response) use ($what): never {
            throw new AssertionFailedError('The turn ended before '.$what.' arrived, with "'.self::stopReason($response).'": the model did not do what the prompt named.');
        });

        $report = awaitFirst([$client->whenUpdate($sessionId, $predicate), $ended]);
        $this->assertInstanceOf(SessionUpdate::class, $report);

        return $report;
    }

    /**
     * A turn at work: the prompt names a command for the bash tool, and the turn runs it for some seconds.
     * Returns the turn and the report that says the command runs.
     *
     * @return array{Future, ToolCallUpdate}
     */
    protected function promptACommandThatRuns(ClientConnection $connection, AcpTestClient $client, string $sessionId): array
    {
        $turn = $connection->prompt(new PromptRequest($sessionId, [new Text(self::WAIT_PROMPT)]));
        $running = $this->awaitReport(
            $client,
            $sessionId,
            static fn (SessionUpdate $update): bool => $update instanceof ToolCallUpdate && ToolCallStatus::InProgress === $update->status,
            'the report that the command of the turn runs',
            $turn,
        );
        $this->assertInstanceOf(ToolCallUpdate::class, $running);

        return [$turn, $running];
    }

    /**
     * Every request the controllers of this test made to the model, as the recording wrote them down.
     *
     * @return list<array<string, mixed>> The JSON body of each request, in request order
     */
    protected function providerRequests(): array
    {
        $path = $this->tempDir.'/llm-cassette.json';
        if (!is_file($path)) {
            return [];
        }

        $cassette = json_decode((string) file_get_contents($path), true, 512, \JSON_THROW_ON_ERROR);

        return array_values(array_map(
            static fn (array $interaction): array => json_decode((string) ($interaction['request']['body'] ?? 'null'), true, 512, \JSON_THROW_ON_ERROR),
            $cassette['interactions'] ?? [],
        ));
    }

    /**
     * The texts of the user messages of a provider request, in order: the prompts the client sent, and the answers
     * it gave to questions. A tool result is a message of its own role.
     *
     * @param array<string, mixed> $request
     *
     * @return list<string>
     */
    protected static function userMessages(array $request): array
    {
        $texts = [];
        foreach ($request['messages'] ?? [] as $message) {
            if (!\is_array($message) || 'user' !== ($message['role'] ?? null)) {
                continue;
            }
            $texts[] = self::textOf($message['content'] ?? null);
        }

        return $texts;
    }

    /** @return list<ToolCall> The calls a session announced, in the order it announced them */
    protected static function announcedCalls(array $updates): array
    {
        return array_values(array_filter($updates, static fn (SessionUpdate $update): bool => $update instanceof ToolCall));
    }

    /**
     * @return list<string> The commands the bash calls of a session were made with, in the order reported: the
     *                      arguments of a call are in the report that follows its announcement
     */
    protected static function commandsCalled(array $updates): array
    {
        $commands = [];
        foreach ($updates as $update) {
            if ($update instanceof ToolCallUpdate && \is_array($update->rawInput) && \is_string($update->rawInput['command'] ?? null)) {
                $commands[] = $update->rawInput['command'];
            }
        }

        return $commands;
    }

    /**
     * The first call in the messages of a provider request that is the tool with these arguments, among others;
     * null when the model made no such call. Every argument named here is in the call with that value, strictly;
     * the order in which the model wrote them is not part of the call.
     *
     * @param array<string, string|bool|int> $arguments
     *
     * @return array{string, array<string, mixed>}|null
     */
    protected static function callMade(array $request, string $tool, array $arguments): ?array
    {
        foreach (self::callsMade($request) as $call) {
            if ($tool !== $call[0]) {
                continue;
            }

            foreach ($arguments as $name => $value) {
                if (!\array_key_exists($name, $call[1]) || $value !== $call[1][$name]) {
                    continue 2;
                }
            }

            return $call;
        }

        return null;
    }

    /** The last update of a tool call: how its execution ended. */
    protected static function lastUpdateOf(array $updates, string $toolCallId): ToolCallUpdate
    {
        $ofTheCall = array_values(array_filter(
            $updates,
            static fn (SessionUpdate $update): bool => $update instanceof ToolCallUpdate && $update->toolCallId === $toolCallId,
        ));
        self::assertNotEmpty($ofTheCall, "No update of the call {$toolCallId} was reported.");

        return $ofTheCall[\count($ofTheCall) - 1];
    }

    /**
     * The tool calls in the messages of a provider request: what the model was asked so far, and so what it did.
     *
     * @param array<string, mixed> $request
     *
     * @return list<array{string, array<string, mixed>}> Tool name and decoded arguments, in order
     */
    protected static function callsMade(array $request): array
    {
        $calls = [];
        foreach ($request['messages'] ?? [] as $message) {
            if (!\is_array($message)) {
                continue;
            }
            foreach ($message['tool_calls'] ?? [] as $call) {
                if (\is_array($call) && \is_string($call['function']['name'] ?? null)) {
                    $calls[] = [$call['function']['name'], json_decode((string) ($call['function']['arguments'] ?? 'null'), true) ?? []];
                }
            }
        }

        return $calls;
    }

    /**
     * @param array<string, mixed> $request
     *
     * @return list<string> The user messages of a provider request that start with the prefix, in order
     */
    protected static function userMessagesStartingWith(array $request, string $prefix): array
    {
        return array_values(array_filter(
            self::userMessages($request),
            static fn (string $text): bool => str_starts_with($text, $prefix),
        ));
    }

    /** @return list<string> The names of the tools a provider request offers */
    protected static function offeredTools(array $request): array
    {
        return array_values(array_map(
            static fn (array $tool): string => (string) ($tool['function']['name'] ?? ''),
            $request['tools'] ?? [],
        ));
    }

    protected static function textOf(mixed $content): string
    {
        if (\is_string($content)) {
            return $content;
        }
        if (!\is_array($content)) {
            return '';
        }

        $text = '';
        foreach ($content as $part) {
            $text .= \is_array($part) && \is_string($part['text'] ?? null) ? $part['text'] : '';
        }

        return $text;
    }

    /**
     * What a session reported, for a failure message: its reports in order, each call with how it ended and what it
     * returned, and what the assistant said.
     *
     * @param list<SessionUpdate> $updates
     */
    private static function reported(array $updates): string
    {
        $text = 'the session reported '.([] === $updates ? 'nothing' : implode(', ', array_map(
            static fn (object $update): string => basename(str_replace('\\', '/', $update::class)),
            $updates,
        ))).'.';

        foreach ($updates as $update) {
            if ($update instanceof ToolCall) {
                $text .= "\n    call {$update->toolCallId} announced: \"".self::excerpt($update->title).'"';
            } elseif ($update instanceof ToolCallUpdate && null !== $update->status) {
                $status = $update->status instanceof ToolCallStatus ? $update->status->value : (string) $update->status;
                $text .= "\n    call {$update->toolCallId} {$status}: \"".self::excerpt(self::toolContent($update)).'"';
            }
        }

        return $text."\n    the assistant said: \"".self::excerpt(implode('', self::agentMessages($updates))).'"';
    }

    /** The first characters of a text, on one line: enough to know what it says. */
    private static function excerpt(string $text): string
    {
        $line = trim((string) preg_replace('/\s+/', ' ', $text));

        return mb_strlen($line) > self::EXCERPT_LENGTH ? mb_substr($line, 0, self::EXCERPT_LENGTH).'...' : $line;
    }

    /**
     * Asks the model for one token. Returns null once it answered; anything else is the exact blocker, with the URL
     * and the error, never the key.
     *
     * @param array<string, mixed> $provider
     */
    private static function modelBlocker(array $provider): ?string
    {
        $url = rtrim((string) $provider['base_url'], '/').(string) $provider['completions_path'];
        $headers = ['Content-Type: application/json', 'Accept: application/json'];
        $apiKey = $provider['api_key'] ?? null;
        if (\is_string($apiKey) && '' !== $apiKey) {
            $headers[] = 'Authorization: Bearer '.$apiKey;
        }

        // Without following a redirect: the key goes to the endpoint the operator named and nowhere else.
        $client = HttpClient::create(['headers' => $headers, 'max_redirects' => 0]);

        try {
            // Once: this client does not retry. Under a safety cap, as an endpoint that answers does so at once.
            $response = $client->request('POST', $url, [
                'json' => [
                    'model' => explode('/', self::MODEL)[1],
                    'messages' => [['role' => 'user', 'content' => 'Say hi.']],
                    'max_tokens' => 1,
                ],
                'max_duration' => 60,
            ]);
            $status = $response->getStatusCode();
            $body = $response->getContent(false);
        } catch (TransportException $e) {
            return 'The model did not answer at '.$url.': '.$e->getMessage();
        }

        return 200 === $status ? null : 'The model did not answer at '.$url.': HTTP '.$status.' '.$body;
    }

    /**
     * The connection is a file of this run under var/, reached through no link: what the settings of a scenario
     * carry never comes from, and never goes to, the settings of the operator.
     */
    private function assertConnectionIsPrivateToTheRun(string $capture, string $runId): void
    {
        $this->assertStringStartsWith(ProjectDir::get().'/var/tmp/'.$runId.'/', $capture, 'The connection of the operator must be inside the directory of this run.');
        $this->assertDirectoryExists($capture);
        $this->assertSame($capture, realpath($capture), 'The directory of the connection is not where it says.');
        $this->assertFileExists($capture.'/connection.yaml');
        $this->assertFalse(is_link($capture.'/connection.yaml'));
        $this->assertSame($capture.'/connection.yaml', realpath($capture.'/connection.yaml'));
    }
}
