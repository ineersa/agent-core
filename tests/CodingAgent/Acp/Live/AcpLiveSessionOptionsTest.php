<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Acp\Live;

use Ineersa\AcpSdk\Client\ClientConnection;
use Ineersa\AcpSdk\Schema\ContentBlock\Text;
use Ineersa\AcpSdk\Schema\ErrorCode;
use Ineersa\AcpSdk\Schema\InitializeRequest;
use Ineersa\AcpSdk\Schema\LoadSessionRequest;
use Ineersa\AcpSdk\Schema\PromptRequest;
use Ineersa\CodingAgent\Tests\Acp\Support\AcpLiveTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * The scenarios of the acceptance suite (#956) that came with the process options of #997, as each landed: what a
 * client gets from an agent started with one of them.
 *
 * The model is live (llama_cpp/flash): the scenarios assert what the protocol reports, never what the model says.
 */
#[Group('acp-live')]
final class AcpLiveSessionOptionsTest extends AcpLiveTestCase
{
    private const string ANSWER_PROMPT = 'Do not call any tools. Reply with exactly the single word: pong';

    /** Scenario 19. */
    public function testATemporarySessionIsListedByNothingIsGoneOnceTheClientLeftAndCannotBeLoaded(): void
    {
        $sessionId = $this->startAgent(function (ClientConnection $connection) use (&$directory): string {
            $sessionId = $this->newSession($connection);
            $directory = $this->tempDir.'/.hatfield/sessions/'.$sessionId;

            // Temporary from its creation on: kept by nothing that lists a session.
            $this->assertTrue($this->storedSessions([$sessionId])[$sessionId]->temporary);
            $this->assertSame([], $this->storedListing());
            $this->assertDirectoryExists($directory);

            $response = $connection->prompt(new PromptRequest($sessionId, [new Text(self::ANSWER_PROMPT)]))->await();

            $this->assertSame('end_turn', $this->stopReason($response));
            // Prompted, it is a session like any other, and still kept by nothing that lists one.
            $this->assertFalse($this->storedSessions([$sessionId])[$sessionId]->draft);
            $this->assertSame([], $this->storedListing());

            return $sessionId;
        }, null, ['--temporary']);

        // The client left: the row of the session and its directory are gone.
        $this->assertNull($this->storedSessions([$sessionId])[$sessionId]);
        $this->assertDirectoryDoesNotExist($directory);

        // An agent that serves temporary sessions cannot load one, and says so in its capabilities.
        $this->startAgent(function (ClientConnection $connection) use ($sessionId): void {
            $this->assertFalse($connection->initialize(new InitializeRequest(1))->await()->agentCapabilities->loadSession);

            $this->assertRpcError(
                fn () => $connection->loadSession(new LoadSessionRequest(mcpServers: [], cwd: $this->tempDir, sessionId: $sessionId))->await(),
                ErrorCode::InvalidParams,
                'session/load cannot be used with --temporary',
            );
        }, null, ['--temporary']);

        // An agent that keeps sessions has none to load: the session is gone, not only hidden.
        $this->startAgent(function (ClientConnection $connection) use ($sessionId): void {
            $this->assertTrue($connection->initialize(new InitializeRequest(1))->await()->agentCapabilities->loadSession);

            $this->assertRpcError(
                fn () => $connection->loadSession(new LoadSessionRequest(mcpServers: [], cwd: $this->tempDir, sessionId: $sessionId))->await(),
                ErrorCode::ResourceNotFound,
                'No resumable session "'.$sessionId.'".',
            );
        });
    }
}
