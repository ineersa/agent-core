<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Acp\Live;

use Ineersa\AcpSdk\Client\ClientConnection;
use Ineersa\AcpSdk\Schema\ContentBlock\Text;
use Ineersa\AcpSdk\Schema\LoadSessionRequest;
use Ineersa\AcpSdk\Schema\NewSessionRequest;
use Ineersa\AcpSdk\Schema\PromptRequest;
use Ineersa\AcpSdk\Schema\SystemPrompt;
use Ineersa\AcpSdk\Schema\SystemPromptMode;
use Ineersa\CodingAgent\Tests\Acp\Support\AcpLiveTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * The scenario of the acceptance suite (#956) that came with the client system prompt of #1001: what a client's
 * text does to the request the model is asked with, on a live agent.
 *
 * The model is live (llama_cpp/flash): the scenario asserts what the controllers asked the model, never what the
 * model answered.
 */
#[Group('acp-live')]
final class AcpLiveSystemPromptTest extends AcpLiveTestCase
{
    private const string ANSWER_PROMPT = 'Do not call any tools. Reply with exactly the single word: pomme';
    private const string CLIENT_TEXT = 'The client asks: name no files and change nothing.';
    private const string CLIENT_TEXT_AGAIN = 'The client asks again: keep every answer to one word.';

    /** Scenario 21. One turn per agent: the request ends with the text the session was given. */
    public function testAClientsSystemPromptEndsTheSystemMessageTheModelIsAskedWith(): void
    {
        // Given at session/new.
        $sessionId = $this->startAgent(function (ClientConnection $connection): string {
            $sessionId = $connection->newSession(new NewSessionRequest(
                cwd: $this->tempDir,
                mcpServers: [],
                systemPrompt: self::appending(self::CLIENT_TEXT),
            ))->await()->sessionId;

            $response = $connection->prompt(new PromptRequest($sessionId, [new Text(self::ANSWER_PROMPT)]))->await();
            $this->assertSame('end_turn', $this->stopReason($response));

            return $sessionId;
        });
        $this->assertEveryRequestEndsWith($this->providerRequests(), self::CLIENT_TEXT, 'a session created with the text');

        // Loaded without the field: the session keeps the text it was given. The cassette keeps what the earlier
        // agents' controllers recorded, so this reads what was recorded since.
        $before = \count($this->providerRequests());
        $this->startAgent(function (ClientConnection $connection) use ($sessionId): void {
            $connection->loadSession(new LoadSessionRequest(mcpServers: [], cwd: $this->tempDir, sessionId: $sessionId))->await();

            $response = $connection->prompt(new PromptRequest($sessionId, [new Text(self::ANSWER_PROMPT)]))->await();
            $this->assertSame('end_turn', $this->stopReason($response));
        });
        $this->assertEveryRequestEndsWith(\array_slice($this->providerRequests(), $before), self::CLIENT_TEXT, 'a session loaded without the field');

        // Loaded with another text: it replaces the first.
        $before = \count($this->providerRequests());
        $this->startAgent(function (ClientConnection $connection) use ($sessionId): void {
            $connection->loadSession(new LoadSessionRequest(
                mcpServers: [],
                cwd: $this->tempDir,
                sessionId: $sessionId,
                systemPrompt: self::appending(self::CLIENT_TEXT_AGAIN),
            ))->await();

            $response = $connection->prompt(new PromptRequest($sessionId, [new Text(self::ANSWER_PROMPT)]))->await();
            $this->assertSame('end_turn', $this->stopReason($response));
        });
        $requests = \array_slice($this->providerRequests(), $before);
        $this->assertEveryRequestEndsWith($requests, self::CLIENT_TEXT_AGAIN, 'a session loaded with another text');
        foreach ($requests as $request) {
            // The text of the session's first load is gone, not kept beside the new one.
            $this->assertStringNotContainsString(self::CLIENT_TEXT, self::systemTexts($request)[0]);
        }
    }

    private static function appending(string $text): SystemPrompt
    {
        return new SystemPrompt(SystemPromptMode::Append, [new Text($text)]);
    }

    /**
     * Every request carries one system message, and nothing after the client's text: Hatfield's instructions come
     * first, then the client's text after a blank line.
     *
     * @param list<array<string, mixed>> $requests
     */
    private function assertEveryRequestEndsWith(array $requests, string $text, string $session): void
    {
        $this->assertNotEmpty($requests, 'The turn of '.$session.' made no request to the model. '.$this->whatTheAgentReported());
        foreach ($requests as $request) {
            $systems = self::systemTexts($request);
            $this->assertCount(1, $systems, 'The request of '.$session.' carries this many system messages.');
            $this->assertStringEndsWith("\n\n".$text, $systems[0], 'The system message of a request of '.$session);
            $this->assertStringStartsWith(self::hatfieldPromptOpening(), $systems[0], 'Hatfield\'s own instructions come first, of a request of '.$session);
        }
    }

    /** The first line of Hatfield's built-in system prompt, which nothing overrides in the isolated project. */
    private static function hatfieldPromptOpening(): string
    {
        return trim(file(__DIR__.'/../../../../config/SYSTEM.md', \FILE_IGNORE_NEW_LINES)[0]);
    }

    /**
     * @param array<string, mixed> $request
     *
     * @return list<string> The text of every system message, in order
     */
    private static function systemTexts(array $request): array
    {
        $texts = [];
        foreach ($request['messages'] ?? [] as $message) {
            if (\is_array($message) && 'system' === ($message['role'] ?? null)) {
                $texts[] = self::textOf($message['content'] ?? null);
            }
        }

        return $texts;
    }
}
