<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Acp\Live;

use Ineersa\AcpSdk\Client\ClientConnection;
use Ineersa\AcpSdk\Schema\ContentBlock\Text;
use Ineersa\AcpSdk\Schema\ErrorCode;
use Ineersa\AcpSdk\Schema\InitializeRequest;
use Ineersa\AcpSdk\Schema\LoadSessionRequest;
use Ineersa\AcpSdk\Schema\NewSessionRequest;
use Ineersa\AcpSdk\Schema\PromptRequest;
use Ineersa\AcpSdk\Schema\SessionConfigOptionCategory;
use Ineersa\AcpSdk\Schema\SetSessionConfigOptionRequest\ValueId;
use Ineersa\CodingAgent\Tests\Acp\Support\AcpConfigOptions;
use Ineersa\CodingAgent\Tests\Acp\Support\AcpLiveTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * The scenarios of the acceptance suite (#956) that came with the session options, as each landed: what a client
 * gets from an agent started with the process options of #997, and from the config options of #1000.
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

    /** Scenario 20. One turn per agent: the turn is asked with what the session was set to. */
    public function testAModelOrAnEffortSetOnASessionIsWhatItsTurnAsksTheModelWith(): void
    {
        // What the model of the suite cannot show as it is declared: a level to set, and a second name on the
        // endpoint. They go into the settings of the isolated project of this scenario alone, and nowhere else;
        // its settings are written when the project is created, so it is created again.
        $provider = &$this->extraSettings['ai']['providers']['llama_cpp'];
        $provider['models']['flash']['thinking_level_map'] = ['off' => 'none', 'low' => 'low', 'high' => 'high'];
        $provider['models']['flash-again'] = ['name' => 'flash-again'] + $provider['models']['flash'];
        $this->createIsolatedProjectDir();
        $effort = static fn (string $current): array => ['category' => SessionConfigOptionCategory::ThoughtLevel, 'current' => $current, 'values' => ['off', 'low', 'high']];

        // The options of a new session, and an effort set: the answer says so, and the turn asks the model at it.
        $this->startAgent(function (ClientConnection $connection) use ($effort): void {
            $created = $connection->newSession(new NewSessionRequest(cwd: $this->tempDir, mcpServers: []))->await();
            $sessionId = $created->sessionId;

            $options = AcpConfigOptions::of($created->configOptions);
            $this->assertSame('llama_cpp/flash', $options['model']['current']);
            $this->assertContains('llama_cpp/flash-again', $options['model']['values']);
            $this->assertSame($effort('off'), $options['effort']);
            $set = AcpConfigOptions::of($connection->setSessionConfigOption(new ValueId(sessionId: $sessionId, configId: 'effort', value: 'high'))->await()->configOptions);
            $this->assertSame($effort('high'), $set['effort']);

            $response = $connection->prompt(new PromptRequest($sessionId, [new Text(self::ANSWER_PROMPT)]))->await();
            $this->assertSame('end_turn', $this->stopReason($response));
        });
        $requests = $this->providerRequests();
        $this->assertNotEmpty($requests, 'The turn made no request to the model. '.$this->whatTheAgentReported());
        foreach ($requests as $request) {
            $this->assertSame('high', $request['reasoning_effort'] ?? null);
        }

        // A model set: the answer says so, and the turn asks the model under the name that was set. The cassette
        // keeps what the first agent's controller recorded, so this reads what was recorded since.
        $before = \count($this->providerRequests());
        $this->startAgent(function (ClientConnection $connection): void {
            $sessionId = $this->newSession($connection);

            $set = AcpConfigOptions::of($connection->setSessionConfigOption(new ValueId(sessionId: $sessionId, configId: 'model', value: 'llama_cpp/flash-again'))->await()->configOptions);

            $this->assertSame('llama_cpp/flash-again', $set['model']['current']);
            $response = $connection->prompt(new PromptRequest($sessionId, [new Text(self::ANSWER_PROMPT)]))->await();
            $this->assertSame('end_turn', $this->stopReason($response));
        });
        $requests = \array_slice($this->providerRequests(), $before);
        $this->assertNotEmpty($requests, 'The turn made no request to the model. '.$this->whatTheAgentReported());
        foreach ($requests as $request) {
            $this->assertSame('flash-again', $request['model'] ?? null);
        }
    }
}
