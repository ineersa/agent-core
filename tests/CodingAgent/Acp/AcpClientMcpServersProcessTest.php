<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Acp;

use Ineersa\AcpSdk\Schema\ContentBlock\Text;
use Ineersa\AcpSdk\Schema\EnvVariable;
use Ineersa\AcpSdk\Schema\InitializeRequest;
use Ineersa\AcpSdk\Schema\McpCapabilities;
use Ineersa\AcpSdk\Schema\McpServer\Sse;
use Ineersa\AcpSdk\Schema\McpServer\Stdio;
use Ineersa\AcpSdk\Schema\NewSessionRequest;
use Ineersa\AcpSdk\Schema\PromptRequest;
use Ineersa\AcpSdk\Schema\SessionUpdate\AgentMessageChunk;
use Ineersa\AcpSdk\Schema\ToolCallStatus;
use Ineersa\CodingAgent\Tests\Acp\Support\AcpProcessTestCase;
use Ineersa\CodingAgent\Tests\Acp\Support\AcpTestClient;
use Ineersa\CodingAgent\Tests\Support\ProcessEnvironmentProbe;
use Ineersa\CodingAgent\Tests\Support\ProjectDir;
use PHPUnit\Framework\Attributes\Group;

use function Amp\delay;

/**
 * `hatfield acp` with the stdio MCP server a client gives a session, over the real pipes: the agent advertises
 * what it can take, the MCP of the session connects the server, the model is offered its tool and is answered
 * by it, and a second session of the same agent has none of it. A declaration the agent cannot take is told to
 * the client and costs the session nothing, and nothing the session wrote keeps a value the client gave. The
 * provider is an HTTP fixture answering from a cassette; timeouts are safety caps only.
 */
#[Group('controller-replay')]
final class AcpClientMcpServersProcessTest extends AcpProcessTestCase
{
    private const string WARM_UP_PROMPT = 'Say you are ready.';
    private const string ECHO_PROMPT = 'Call the echo tool of the client server with the text "from the client", then tell me what it answered.';
    private const string PLAIN_PROMPT = 'Reply with exactly the single word: done';
    private const string SERVER = 'client-echo';
    private const string TOOL = 'client-echo_echo';

    /** Tells the processes of the server this test asked for from every other, in any run. */
    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->token = 'client-mcp-'.bin2hex(random_bytes(8));
    }

    public function testASessionIsOfferedTheToolOfTheStdioServerAClientGivesAndAnotherSessionIsNot(): void
    {
        $this->withCompletions('acp-client-mcp-server.json', function (): void {
            $this->startAgent(function ($connection, AcpTestClient $client): void {
                // The negotiation a client repeats is what the agent advertises: the two transports its MCP client has.
                $negotiated = $connection->initialize(new InitializeRequest(1))->await();
                self::assertEquals(new McpCapabilities(http: true, sse: false), $negotiated->agentCapabilities?->mcpCapabilities);

                $withServer = $connection->newSession(new NewSessionRequest(cwd: $this->tempDir, mcpServers: [
                    new Stdio(
                        name: self::SERVER,
                        command: \PHP_BINARY,
                        args: [ProjectDir::get().'/tests/CodingAgent/Mcp/Fixtures/stdio-echo-server.php'],
                        env: [new EnvVariable('CLIENT_ECHO_TOKEN', $this->token)],
                    ),
                    // Refused, and said: the session is created all the same.
                    new Sse(name: 'client-stream', url: 'http://127.0.0.1:9/sse', headers: []),
                ]))->await()->sessionId;

                // A new session's first request is not ordered after its MCP discovery, so the tool is used once
                // the server is in the catalog of the session.
                $response = $connection->prompt(new PromptRequest($withServer, [new Text(self::WARM_UP_PROMPT)]))->await();
                self::assertSame('end_turn', self::stopReason($response));
                $warmUp = $client->updatesFor($withServer);
                $first = $warmUp[0] ?? null;
                self::assertInstanceOf(AgentMessageChunk::class, $first, 'The first thing the session says is the refusal.');
                self::assertStringContainsString('MCP server "client-stream" was not taken', $first->content->text);
                self::assertSame(['Ready.'], self::agentMessages(\array_slice($warmUp, 1)));
                $this->awaitServerInTheCatalogOf($withServer);
                $client->forgetUpdates();

                $response = $connection->prompt(new PromptRequest($withServer, [new Text(self::ECHO_PROMPT)]))->await();
                self::assertSame('end_turn', self::stopReason($response));
                $call = self::lastToolUpdate($client->updatesFor($withServer));
                self::assertSame(ToolCallStatus::Completed, $call->status);
                self::assertSame('echo: from the client', self::toolContent($call));

                $withoutServer = $this->newSession($connection);
                $client->forgetUpdates();
                $response = $connection->prompt(new PromptRequest($withoutServer, [new Text(self::PLAIN_PROMPT)]))->await();
                self::assertSame('end_turn', self::stopReason($response));
                self::assertSame(['done'], self::agentMessages($client->updatesFor($withoutServer)));
                // What the model of the second session is offered comes from its own catalog.
                self::assertArrayNotHasKey(self::SERVER, $this->awaitCatalogOf($withoutServer)['servers']);
            });
        });

        $requests = $this->completionRequests();
        $this->assertSame(['user', 'user', 'tool', 'user'], array_column($requests, 'role'));
        $this->assertContains(self::TOOL, $requests[1]['tools'], 'The session was offered the tool of its server');
        $this->assertStringContainsString('echo: from the client', $requests[2]['content'], 'The tool was called on the server the client gave');
        $this->awaitNoProcessCarrying($this->token);
        $this->assertNoFileKeepsTheToken();
    }

    /**
     * The catalog of a session once the MCP of the session wrote it: the state itself, read from where the tools
     * of the run come from. The deadline only bounds a hang.
     *
     * @return array<string, mixed>
     */
    private function awaitCatalogOf(string $sessionId): array
    {
        $path = $this->tempDir.'/.hatfield/sessions/'.$sessionId.'/mcp-tools.json';
        $deadline = hrtime(true) + 20_000_000_000;
        do {
            $catalog = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
            if (\is_array($catalog)) {
                return $catalog;
            }
            delay(0.02);
        } while (hrtime(true) < $deadline);

        $this->fail('The MCP of the session wrote no catalog.');
    }

    /**
     * Waits for what the MCP of the session reports: the state itself, read from the catalog the run's tools
     * come from. The deadline only bounds a hang.
     */
    private function awaitServerInTheCatalogOf(string $sessionId): void
    {
        $path = $this->tempDir.'/.hatfield/sessions/'.$sessionId.'/mcp-tools.json';
        $deadline = hrtime(true) + 20_000_000_000;
        do {
            $catalog = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
            if ('connected' === ($catalog['servers'][self::SERVER]['status'] ?? null)) {
                return;
            }
            delay(0.02);
        } while (hrtime(true) < $deadline);

        $this->fail('The server the client gave was not connected for its session. Catalog: '.(is_file($path) ? (string) file_get_contents($path) : 'none'));
    }

    /**
     * Waits for the server to be gone once the agent is. The SDK stops the shell it started a stdio server
     * through; the server under it ends once it reads the end of its input, which is not synchronous with that.
     */
    private function awaitNoProcessCarrying(string $token): void
    {
        $deadline = hrtime(true) + 5_000_000_000;
        do {
            $left = ProcessEnvironmentProbe::pidsCarrying('CLIENT_ECHO_TOKEN', $token);
            if ([] === $left) {
                return;
            }
            delay(0.02);
        } while (hrtime(true) < $deadline);

        $this->assertSame([], $left, 'The server the client gave outlived the agent');
    }

    /**
     * Nothing the session wrote keeps the value the client gave its server: not its history, its catalog, a log, a
     * setting or a database. The queue of the session is left out on purpose: the servers cross to the process that
     * connects them on it, as every command of a session does, and what a taken message leaves in its file is up to
     * the queue.
     */
    private function assertNoFileKeepsTheToken(): void
    {
        $keeping = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->tempDir, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            \assert($file instanceof \SplFileInfo);
            if (!$file->isFile() || str_starts_with($file->getFilename(), 'messenger-queue.sqlite')) {
                continue;
            }
            if (str_contains((string) @file_get_contents($file->getPathname()), $this->token)) {
                $keeping[] = substr($file->getPathname(), \strlen($this->tempDir));
            }
        }

        $this->assertSame([], $keeping, 'A value the client gave its server was kept');
    }
}
