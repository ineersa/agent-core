<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Acp\Support;

use Amp\Future;
use Ineersa\AcpSdk\Client\ClientConnection;
use Ineersa\AcpSdk\Schema\ClientCapabilities;
use Ineersa\AcpSdk\Schema\ContentBlock\Text;
use Ineersa\AcpSdk\Schema\PromptRequest;
use Ineersa\AcpSdk\Schema\PromptResponse;
use Ineersa\AcpSdk\Schema\SessionUpdate;
use Ineersa\AcpSdk\Schema\SessionUpdate\ToolCall;
use Ineersa\AcpSdk\Schema\SessionUpdate\ToolCallUpdate;
use Ineersa\AcpSdk\Schema\ToolCallStatus;
use Ineersa\CodingAgent\Tests\Support\ExtensionAgentCassetteConnection;
use Ineersa\CodingAgent\Tests\Support\ProjectDir;
use PHPUnit\Framework\AssertionFailedError;
use Symfony\Component\Process\Process;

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

    /**
     * Names the tool and its exact arguments, and a command that keeps the turn at work for a while. Nothing in
     * SafeGuard matches `sleep`: no approval is asked for it.
     */
    private const string WAIT_PROMPT = 'Call the bash tool with the command `sleep 12` and wait for it to finish. Do not run it in the background. When it has finished, reply with the single word: done.';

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
        // A live model is slower than a cassette: the idle timeout of the harness is a safety cap here.
        $this->extraSettings['ai']['http'] = ['timeout' => 120, 'max_retries' => 0];
        $this->extraSettings['ai']['providers']['llama_cpp'] = $connection;

        parent::setUp();

        // The project of the scenario, with the connection in its settings, is inside the run directory of this run.
        $this->assertStringStartsWith(ProjectDir::get().'/var/tmp/'.$runId.'/', (string) realpath($this->tempDir));
    }

    protected function tearDown(): void
    {
        // The parent forgets the project of the scenario; what survived it is read by its path.
        $project = $this->tempDir;
        $failure = null;
        try {
            parent::tearDown();
        } catch (\Throwable $e) {
            // Reported together with the survivors of the scenario: both belong in the failure of the test.
            $failure = $e;
        }

        // On a pass and on a failure alike: the agent, its controllers, their consumers and the servers they
        // started are gone. The agent ends the runtime of its sessions before it exits, so none outlives the exit.
        $left = $this->processesNaming($project);
        if ([] !== $left) {
            $this->fail(
                "Processes of the agent's tree survived the scenario:\n".implode("\n", $left)
                .(null === $failure ? '' : "\nThe teardown failed too:\n".$failure->getMessage()),
            );
        }
        // Nor does a command a turn ran, a cancelled one included: its command line may name nothing of the
        // project, but it inherited the environment of the agent, which does.
        $orphans = $this->processesRaisedIn($project);
        if ([] !== $orphans) {
            $this->fail(
                "Processes raised in the environment of the scenario survived it:\n".implode("\n", $orphans)
                .(null === $failure ? '' : "\nThe teardown failed too:\n".$failure->getMessage()),
            );
        }
        if (null !== $failure) {
            throw $failure;
        }
    }

    protected function startAgent(callable $scenario, ?ClientCapabilities $capabilities = null, array $arguments = []): mixed
    {
        // Every agent starts on the model the suite is about, as `hatfield acp --model=llama_cpp/flash` starts one.
        return parent::startAgent($scenario, $capabilities, ['--model='.self::MODEL, ...$arguments]);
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

    /**
     * What a session reported, for a failure message: the short class name of every update, in order.
     *
     * @param list<SessionUpdate> $updates
     */
    protected static function reported(array $updates): string
    {
        return 'The session reported: '.implode(', ', array_map(
            static fn (object $update): string => basename(str_replace('\\', '/', $update::class)),
            $updates,
        ));
    }

    /** @return list<ToolCall> The calls a session announced, in the order it announced them */
    protected static function announcedCalls(array $updates): array
    {
        return array_values(array_filter($updates, static fn (SessionUpdate $update): bool => $update instanceof ToolCall));
    }

    /**
     * The first call in the messages of a provider request that is the tool with these arguments, among others;
     * null when the model made no such call.
     *
     * @param array<string, string|bool|int> $arguments
     *
     * @return array{string, array<string, mixed>}|null
     */
    protected static function callMade(array $request, string $tool, array $arguments): ?array
    {
        foreach (self::callsMade($request) as $call) {
            if ($tool === $call[0] && $arguments === array_intersect_key($call[1], $arguments)) {
                return $call;
            }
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
     * The processes whose command line names the project of this test: the agent, its controllers, their consumers
     * and the servers they started, for as long as they run.
     *
     * @return list<string>
     */
    protected function processesNaming(string $path): array
    {
        $listing = new Process(['ps', '-ww', '-eo', 'pid=,args=']);
        $listing->setTimeout(5);
        $listing->mustRun();

        return array_values(array_filter(
            explode("\n", trim($listing->getOutput())),
            static fn (string $line): bool => str_contains($line, $path),
        ));
    }

    /**
     * The processes, other than this one, whose environment carries the path: everything the agent started
     * inherits it, down to a command of a tool call and a server of an MCP configuration.
     *
     * @return list<string>
     */
    protected function processesRaisedIn(string $path): array
    {
        $mine = getmypid();
        $found = [];
        foreach (glob('/proc/[0-9]*/environ') ?: [] as $environ) {
            $pid = (int) basename(\dirname($environ));
            if ($mine === $pid) {
                continue;
            }
            // The environment of a process of another user, or of one that ended meanwhile, is not readable: neither is a survivor.
            $variables = @file_get_contents($environ);
            if (false !== $variables && str_contains($variables, $path)) {
                $found[] = $pid.' '.trim(str_replace("\0", ' ', (string) (@file_get_contents(\dirname($environ).'/cmdline') ?: '')));
            }
        }

        sort($found);

        return $found;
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
