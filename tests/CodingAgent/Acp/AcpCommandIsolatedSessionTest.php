<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Acp;

use Ineersa\AcpSdk\Schema\ContentBlock\ResourceLink;
use Ineersa\AcpSdk\Schema\ContentBlock\Text;
use Ineersa\AcpSdk\Schema\ErrorCode;
use Ineersa\AcpSdk\Schema\InitializeRequest;
use Ineersa\AcpSdk\Schema\LoadSessionRequest;
use Ineersa\AcpSdk\Schema\McpServer\Stdio;
use Ineersa\AcpSdk\Schema\NewSessionRequest;
use Ineersa\AcpSdk\Schema\PromptRequest;
use Ineersa\AcpSdk\Schema\SessionSystemPromptCapabilities;
use Ineersa\AcpSdk\Schema\SessionUpdate\AvailableCommandsUpdate;
use Ineersa\AcpSdk\Schema\SetSessionConfigOptionRequest\ValueId;
use Ineersa\AcpSdk\Schema\SystemPrompt;
use Ineersa\AcpSdk\Schema\SystemPromptMode;
use Ineersa\CodingAgent\Extension\Builtin\Scheduling\SchedulingExtension;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Tests\Acp\Support\AcpProcessTestCase;
use Ineersa\CodingAgent\Tests\Acp\Support\IsolationSentinelExtension;
use PHPUnit\Framework\Attributes\Group;
use Psr\Container\ContainerInterface;

/**
 * An isolated session (an ACP systemPrompt in override mode) driven over the real pipes of `hatfield acp --temporary
 * --tools=none`, with a cassette as the provider and every request the provider receives recorded.
 *
 * Every source Hatfield could add to a session carries a sentinel: SYSTEM.md and APPEND_SYSTEM.md (the home and the
 * project of the harness are one directory, so one file of each serves both), AGENTS.md, a skill, an agent
 * definition, a prompt template named like the first word of the prompt, and an extension that contributes to the
 * prompt, registers a skill and marks the sessions it is given after every turn, at their start, in the process of the
 * agent and at their deletion. An append session of the same process is the control: its request
 * carries every sentinel, so each source is live.
 *
 * The isolated session's request is compared whole to the two messages its client sent, and it is the only request
 * that mentions the session. After the client disconnects, nothing of it is left in the database, on disk or in a log.
 *
 * Two sources have no positive control here, since neither has a point the test could wait on: a configured MCP
 * server is planted, but its connection is made by the MCP consumer while the turn runs, and a process without tools
 * offers no session its tools; the after-turn hook runs after the turn's end has reached the client. The isolated
 * request having no tools, being the only request about its session, and the isolated session having no after-turn
 * marker are the checks here; the unit tests of the session client and of the hook subscriber prove that neither is
 * started for an isolated session.
 *
 * No lower layer can prove what the provider receives from a process tree; timeouts are safety caps only.
 */
#[Group('controller-replay')]
final class AcpCommandIsolatedSessionTest extends AcpProcessTestCase
{
    private const string CLIENT_TEXT_FIRST = 'ISOLATED-CLIENT-7f3a: summarise — résumé only.  ';
    private const string CLIENT_TEXT_SECOND = 'Keep it to one paragraph.';
    private const string CLIENT_TEXT = self::CLIENT_TEXT_FIRST."\n".self::CLIENT_TEXT_SECOND;
    private const string PROMPT = '/brief ISOLATED-PROMPT-7f3a';
    private const string ANSWER = 'ISOLATED-ANSWER-7f3a';
    private const string APPEND_CLIENT_TEXT = 'APPEND-CLIENT-TEXT';
    private const string APPEND_PROMPT = '/brief append session';

    /** @var array<string, string> Sentinel by the source that carries it */
    private const array SOURCES = [
        'SYSTEM.md' => 'SENTINEL-SYSTEM-MD',
        'APPEND_SYSTEM.md' => 'SENTINEL-APPEND-SYSTEM-MD',
        'AGENTS.md' => 'SENTINEL-AGENTS-MD',
        'skill' => 'SENTINEL-SKILL',
        'agent definition' => 'SENTINEL-AGENT-DEFINITION',
        'prompt template' => 'SENTINEL-PROMPT-TEMPLATE',
        'extension contributor' => IsolationSentinelExtension::CONTRIBUTOR,
        'extension skill' => 'SENTINEL-EXTENSION-SKILL',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        // Every level is written, so the scan of the logs sees whatever any of them would say.
        $this->extraSettings['logging']['level'] = 'debug';
        $this->extraSettings['extensions']['enabled'] = [SchedulingExtension::class, IsolationSentinelExtension::class];
        // A second model, with levels, so that the model and the effort a client sets show in the request.
        $this->extraSettings['ai']['providers']['llama_cpp_test']['supports_thinking_levels'] = true;
        $this->extraSettings['ai']['providers']['llama_cpp_test']['models']['thinker'] = [
            'name' => 'thinker',
            'context_window' => 32768,
            'max_tokens' => 256,
            'input' => ['text'],
            'tool_calling' => true,
            'reasoning' => true,
            'thinking_level_map' => ['low' => 'low', 'high' => 'high'],
            'cost' => ['input' => 0, 'output' => 0, 'cache_read' => 0, 'cache_write' => 0],
        ];
    }

    public function testAnIsolatedSessionGivesItsModelTheClientsTextAndItsPromptAloneAndLeavesNothingBehind(): void
    {
        [$isolatedId, $appendId, $scratch] = $this->withCompletions('acp-isolated-session.json', function (): array {
            $this->plantSentinels();

            return $this->startAgent(function ($connection, $client): array {
                // The process offers override, with what Hatfield guarantees for it.
                $answer = $connection->initialize(new InitializeRequest(1))->await();
                self::assertSame(
                    '{"mode":{"override":{"_meta":{"hatfield.isolation":{"version":1}}}}}',
                    json_encode($answer->agentCapabilities?->sessionCapabilities?->systemPrompt, \JSON_THROW_ON_ERROR),
                );

                $override = new SystemPrompt(SystemPromptMode::Override, [new Text(self::CLIENT_TEXT_FIRST), new Text(''), new Text(self::CLIENT_TEXT_SECOND)]);
                // Each refusal comes before a session exists.
                self::assertRpcError(
                    fn () => $connection->newSession(new NewSessionRequest(cwd: $this->tempDir, mcpServers: [new Stdio('client-server', 'php', ['-v'], [])], systemPrompt: $override))->await(),
                    ErrorCode::InvalidParams,
                    'systemPrompt.mode "override" requires mcpServers to be an empty list',
                );
                self::assertRpcError(
                    fn () => $connection->newSession(new NewSessionRequest(cwd: $this->tempDir, mcpServers: [], systemPrompt: new SystemPrompt(SystemPromptMode::Override, [new ResourceLink('notes', 'file:///etc/hosts')])))->await(),
                    ErrorCode::InvalidParams,
                    'Unsupported systemPrompt block type "resourcelink" at position 0',
                );
                self::assertRpcError(
                    fn () => $connection->newSession(new NewSessionRequest(cwd: $this->tempDir, mcpServers: [], systemPrompt: new SystemPrompt(SystemPromptMode::Override, [new Text('')])))->await(),
                    ErrorCode::InvalidParams,
                    'systemPrompt.content carries no text',
                );
                self::assertSame([], $this->storedRows(), 'A refused session/new created a session.');

                $isolatedId = $connection->newSession(new NewSessionRequest(cwd: $this->tempDir, mcpServers: [], systemPrompt: $override))->await()->sessionId;
                // A temporary process loads nothing, override or not.
                self::assertRpcError(
                    fn () => $connection->loadSession(new LoadSessionRequest(mcpServers: [], cwd: $this->tempDir, sessionId: $isolatedId, systemPrompt: $override))->await(),
                    ErrorCode::InvalidParams,
                    'session/load cannot be used with --temporary',
                );
                // Append behaves as anywhere else, in this process too.
                $appendId = $connection->newSession(new NewSessionRequest(cwd: $this->tempDir, mcpServers: [], systemPrompt: new SystemPrompt(SystemPromptMode::Append, [new Text(self::APPEND_CLIENT_TEXT)])))->await()->sessionId;

                // The model and the effort the client sets are those the request goes by.
                $connection->setSessionConfigOption(new ValueId(sessionId: $isolatedId, configId: 'model', value: 'llama_cpp_test/thinker'))->await();
                $connection->setSessionConfigOption(new ValueId(sessionId: $isolatedId, configId: 'effort', value: 'high'))->await();

                // A block other than text is refused, not dropped, and reaches no model.
                self::assertRpcError(
                    fn () => $connection->prompt(new PromptRequest($isolatedId, [new Text('Brief me on'), new ResourceLink('notes', 'file://'.$this->tempDir.'/notes.txt')]))->await(),
                    ErrorCode::InvalidParams,
                    'Unsupported prompt block type "resourcelink" at position 1: an isolated session takes text blocks only.',
                );

                // A prompt without text, with no block or with an empty text block, is refused before the session takes
                // it: the session is not used up, and the real prompt below is still the one it takes.
                foreach ([[], [new Text('')]] as $empty) {
                    self::assertRpcError(
                        static fn () => $connection->prompt(new PromptRequest($isolatedId, $empty))->await(),
                        ErrorCode::InvalidParams,
                        'The prompt carries no text: an isolated session takes one prompt, which must have text.',
                    );
                }

                // The one prompt, and another sent while it runs: requests are handled in the order they are written.
                $turn = $connection->prompt(new PromptRequest($isolatedId, [new Text(self::PROMPT)]));
                $concurrent = $connection->prompt(new PromptRequest($isolatedId, [new Text('And this too.')]));
                $oneOnly = \sprintf('Session "%s" is isolated and takes one prompt, which it was given already.', $isolatedId);
                self::assertRpcError(static fn () => $concurrent->await(), ErrorCode::InvalidParams, $oneOnly);
                self::assertSame('end_turn', self::stopReason($turn->await()));
                self::assertSame([self::ANSWER], self::agentMessages($client->updatesFor($isolatedId)));
                self::assertRpcError(
                    static fn () => $connection->prompt(new PromptRequest($isolatedId, [new Text('One more.')]))->await(),
                    ErrorCode::InvalidParams,
                    $oneOnly,
                );

                self::assertSame('end_turn', self::stopReason($connection->prompt(new PromptRequest($appendId, [new Text(self::APPEND_PROMPT)]))->await()));
                // The prompt templates of the project are advertised for the append session alone.
                $advertised = static fn (string $sessionId): int => \count(array_filter($client->updatesFor($sessionId), static fn ($update): bool => $update instanceof AvailableCommandsUpdate));
                self::assertSame(0, $advertised($isolatedId));
                self::assertSame(1, $advertised($appendId));

                $scratch = $this->withAgentDatabase(static fn (ContainerInterface $container): string => $container->get(HatfieldSessionStore::class)->resolveScratchDirectory($isolatedId));

                return [$isolatedId, $appendId, $scratch];
            }, arguments: ['--temporary', '--tools=none']);
        });

        $requests = $this->completionRequests();
        $aboutTheIsolatedSession = array_values(array_filter($requests, static fn (array $request): bool => self::mentionsTheIsolatedSession($request, $isolatedId)));
        $this->assertCount(1, $aboutTheIsolatedSession, 'Another request than the one of its turn carried the isolated session: '.json_encode($requests));
        $request = $aboutTheIsolatedSession[0];
        $this->assertSame(
            [['role' => 'system', 'content' => self::CLIENT_TEXT], ['role' => 'user', 'content' => self::PROMPT]],
            $request['messages'],
        );
        $this->assertNotContains('tools', $request['keys']);
        $this->assertNotContains('tool_choice', $request['keys']);
        $this->assertSame('thinker', $request['model']);
        $this->assertSame('high', $request['reasoning_effort']);

        // The control: every sentinel reaches the append session's request, so each source was live.
        $appendRequests = array_values(array_filter($requests, static fn (array $request): bool => str_contains(json_encode($request['messages'], \JSON_THROW_ON_ERROR), self::APPEND_CLIENT_TEXT)));
        $this->assertNotEmpty($appendRequests, 'The append session reached no provider.');
        $appendMessages = json_encode($appendRequests[0]['messages'], \JSON_THROW_ON_ERROR);
        foreach (self::SOURCES as $source => $sentinel) {
            $this->assertStringContainsString($sentinel, $appendMessages, \sprintf('The sentinel of %s did not reach the append session: the source is not live.', $source));
        }
        $this->assertStringEndsWith("\n\n".self::APPEND_CLIENT_TEXT, $appendRequests[0]['system'][0]);
        $this->assertFileExists(IsolationSentinelExtension::markerPath($this->tempDir, 'selected', $appendId));
        $this->assertFileExists(IsolationSentinelExtension::markerPath($this->tempDir, 'session-start', $appendId));
        // Both sessions were deleted when the client disconnected; the extension was told of the append session's.
        $this->assertFileExists(IsolationSentinelExtension::markerPath($this->tempDir, 'deleted', $appendId));
        // No extension was given the isolated session, in the agent or in its controller.
        $this->assertFileDoesNotExist(IsolationSentinelExtension::markerPath($this->tempDir, 'selected', $isolatedId));
        $this->assertFileDoesNotExist(IsolationSentinelExtension::markerPath($this->tempDir, 'session-start', $isolatedId));
        $this->assertFileDoesNotExist(IsolationSentinelExtension::markerPath($this->tempDir, 'deleted', $isolatedId));
        $this->assertFileDoesNotExist(IsolationSentinelExtension::markerPath($this->tempDir, 'after-turn', $isolatedId));

        // Nothing of the session is left: no row, no directory, no scratch directory, and its content is in no file
        // and no row of the project and home, and in no line the agent wrote.
        $this->assertSame([], $this->storedRows());
        $this->assertDirectoryDoesNotExist($this->tempDir.'/.hatfield/sessions/'.$isolatedId);
        $this->assertDirectoryDoesNotExist($scratch);
        foreach ([self::CLIENT_TEXT_FIRST, self::CLIENT_TEXT_SECOND, 'ISOLATED-PROMPT-7f3a', self::ANSWER] as $content) {
            $this->assertSame([], $this->filesHolding($content), \sprintf('A file holds "%s".', $content));
            $this->assertSame([], $this->rowsHolding($content), \sprintf('A row holds "%s".', $content));
            $this->assertSame([], array_values(array_filter($this->agentStderr, static fn (string $line): bool => str_contains($line, $content))), \sprintf('The agent wrote "%s".', $content));
        }
        $this->assertNotSame([], glob($this->tempDir.'/.hatfield/logs/*') ?: [], 'No log was written: the scan proves nothing.');
    }

    public function testAProcessWithoutBothOptionsOffersAppendAloneAndRefusesOverride(): void
    {
        $this->withCompletions('acp-isolated-session.json', function (): void {
            $this->startAgent(function ($connection): void {
                $answer = $connection->initialize(new InitializeRequest(1))->await();
                self::assertEquals(new SessionSystemPromptCapabilities(), $answer->agentCapabilities?->sessionCapabilities?->systemPrompt);
                self::assertRpcError(
                    fn () => $connection->newSession(new NewSessionRequest(cwd: $this->tempDir, mcpServers: [], systemPrompt: new SystemPrompt(SystemPromptMode::Override, [new Text('Replace everything.')])))->await(),
                    ErrorCode::InvalidParams,
                    'Override is offered only by a process started with --temporary and --tools=none',
                );
                self::assertSame([], $this->storedRows());
            }, arguments: ['--temporary']);
        });
        $this->assertSame([], $this->completionRequests());
    }

    /** Whether a recorded request carries anything of the isolated session: its text, its prompt or its run. */
    private static function mentionsTheIsolatedSession(array $request, string $sessionId): bool
    {
        $wire = json_encode($request, \JSON_THROW_ON_ERROR);

        return str_contains($wire, 'ISOLATED-CLIENT-7f3a') || str_contains($wire, 'ISOLATED-PROMPT-7f3a') || str_contains($wire, 'for run '.$sessionId);
    }

    private function plantSentinels(): void
    {
        // The placeholders of the built-in prompt: what the run adds there is part of what the control receives.
        $this->write('.hatfield/SYSTEM.md', self::SOURCES['SYSTEM.md']."\n\n{cwd}\n{mcp_servers}\n{scratch_directory}\n{appends_part}");
        $this->write('.hatfield/APPEND_SYSTEM.md', self::SOURCES['APPEND_SYSTEM.md']);
        $this->write('AGENTS.md', self::SOURCES['AGENTS.md']);
        $this->write('.hatfield/skills/sentinel-skill/SKILL.md', "---\nname: sentinel-skill\ndescription: ".self::SOURCES['skill']."\n---\nUse it.\n");
        $this->write('.hatfield/agents/sentinel.md', "---\nname: sentinel\ndescription: ".self::SOURCES['agent definition']."\n---\nYou are the sentinel.\n");
        $this->write('.hatfield/mcp.json', json_encode(['mcpServers' => ['sentinel-mcp-server' => ['command' => \PHP_BINARY, 'args' => ['-r', 'exit(1);']]]], \JSON_THROW_ON_ERROR));
        $this->write('.hatfield/prompts/brief.md', "---\ndescription: Brief\n---\n".self::SOURCES['prompt template']." \$ARGUMENTS\n");
        $this->write(IsolationSentinelExtension::SKILL_DIRECTORY.'/SKILL.md', "---\nname: ".IsolationSentinelExtension::SKILL_DIRECTORY."\ndescription: ".self::SOURCES['extension skill']."\n---\nUse it.\n");
    }

    /** Writes a fixture of the project, which must resolve inside the directory of this test. */
    private function write(string $relative, string $content): void
    {
        $path = $this->tempDir.'/'.$relative;
        if (!is_dir(\dirname($path))) {
            mkdir(\dirname($path), 0o777, true);
        }
        $root = realpath($this->tempDir);
        $this->assertNotFalse($root);
        $this->assertStringStartsWith($root.'/', realpath(\dirname($path)).'/', 'A fixture would be written outside the directory of the test.');
        file_put_contents($path, $content);
    }

    /** @return list<string> The session rows of the agent's database */
    private function storedRows(): array
    {
        return $this->withAgentDatabase(static fn (ContainerInterface $container): array => array_map(
            'strval',
            $container->get('doctrine.dbal.default_connection')->fetchFirstColumn('SELECT id FROM hatfield_session'),
        ));
    }

    /** @return list<string> The files of the project and home, besides databases and the provider's fixture, that hold the text */
    private function filesHolding(string $text): array
    {
        $found = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->tempDir, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            $path = (string) $file;
            // The provider's cassette and its record are outside the agent; the databases are read row by row below.
            if (!$file->isFile() || $file->isLink() || \in_array($path, [$this->tempDir.'/llm-requests.jsonl', $this->tempDir.'/llm-cassette.json'], true) || 1 === preg_match('/\.sqlite(-wal|-shm|-journal)?$/', $path)) {
                continue;
            }
            if (str_contains((string) file_get_contents($path), $text)) {
                $found[] = $path;
            }
        }

        return $found;
    }

    /** @return list<string> The tables of every database under the project and home that hold the text in a row */
    private function rowsHolding(string $text): array
    {
        $found = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->tempDir, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            $path = (string) $file;
            if (!$file->isFile() || !str_ends_with($path, '.sqlite')) {
                continue;
            }
            $pdo = new \PDO('sqlite:'.$path, options: [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
            foreach ($pdo->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(\PDO::FETCH_COLUMN) as $table) {
                foreach ($pdo->query('SELECT * FROM "'.str_replace('"', '""', $table).'"')->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                    if (str_contains(json_encode($row, \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR), $text)) {
                        $found[] = $path.':'.$table;
                    }
                }
            }
        }

        return array_values(array_unique($found));
    }
}
