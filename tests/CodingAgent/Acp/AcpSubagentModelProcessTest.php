<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Acp;

use Ineersa\AcpSdk\Schema\ContentBlock\Text;
use Ineersa\AcpSdk\Schema\PromptRequest;
use Ineersa\AcpSdk\Schema\ToolCallStatus;
use Ineersa\CodingAgent\Tests\Acp\Support\AcpProcessTestCase;
use Ineersa\CodingAgent\Tests\Acp\Support\AcpTestClient;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use PHPUnit\Framework\Attributes\Group;

/**
 * The subagent tool's model argument, through the real process tree: the parent runs on one model and starts
 * its child on another by argument; a model that is not enabled is refused before any child exists.
 *
 * No lower layer proves that the child's own provider request carries the requested model. The provider is the
 * cassette HTTP fixture; timeouts are safety caps only.
 */
#[Group('controller-replay')]
final class AcpSubagentModelProcessTest extends AcpProcessTestCase
{
    private const string DELEGATE_PROMPT = 'Delegate the greeting to the helper on the other model.';
    private const string MISSING_MODEL_PROMPT = 'Delegate the greeting to the helper on a missing model.';
    private const string CHILD_TASK = 'Greet the parent briefly.';
    private const string REFUSED_CHILD_TASK = 'Greet the parent again.';

    protected function setUp(): void
    {
        parent::setUp();

        $this->extraSettings = ['ai' => ['providers' => ['llama_cpp_test' => ['models' => ['other' => [
            'name' => 'other',
            'context_window' => 32768,
            'max_tokens' => 256,
            'input' => ['text'],
            'tool_calling' => true,
            'reasoning' => false,
            'cost' => ['input' => 0, 'output' => 0, 'cache_read' => 0, 'cache_write' => 0],
        ]]]]]];
        // The definition pins the parent's model: only the tool argument can move the child to the other one.
        $agents = $this->tempDir.'/.hatfield/agents';
        TestDirectoryIsolation::ensureDirectory($agents);
        $this->assertSame($this->tempDir.'/.hatfield/agents', realpath($agents));
        file_put_contents($agents.'/helper.md', <<<'MD'
            ---
            name: helper
            description: Greets the parent
            model: llama_cpp_test/test
            tools: [read]
            ---

            Answer with one short greeting.
            MD);
    }

    public function testTheChildRunsOnTheModelTheToolCallNamesAndAMissingModelStartsNoChild(): void
    {
        $this->withCompletions('acp-subagent-model.json', function (): void {
            $this->startAgent(function ($connection, AcpTestClient $client): void {
                $sessionId = $this->newSession($connection);

                $response = $connection->prompt(new PromptRequest($sessionId, [new Text(self::DELEGATE_PROMPT)]))->await();

                self::assertSame('end_turn', self::stopReason($response));
                $updates = $client->updatesFor($sessionId);
                $result = self::lastToolUpdate($updates);
                self::assertSame(ToolCallStatus::Completed, $result->status);
                self::assertStringContainsString("Model: llama_cpp_test/other (reasoning: off)\n", self::toolContent($result));
                self::assertStringContainsString('Hello from the child.', self::toolContent($result));
                self::assertSame(['The helper said hello.'], self::agentMessages($updates));
                $sessionsAfterChild = $this->sessionDirectories();
                $client->forgetUpdates();

                $response = $connection->prompt(new PromptRequest($sessionId, [new Text(self::MISSING_MODEL_PROMPT)]))->await();

                self::assertSame('end_turn', self::stopReason($response));
                $updates = $client->updatesFor($sessionId);
                $refusal = self::lastToolUpdate($updates);
                self::assertSame(ToolCallStatus::Failed, $refusal->status);
                self::assertStringContainsString('Model "nowhere/missing" is not an enabled model.', self::toolContent($refusal));
                self::assertSame(['That model is not available.'], self::agentMessages($updates));
                self::assertSame($sessionsAfterChild, $this->sessionDirectories(), 'A refused model must not start a child.');
            });
        });

        $requests = $this->completionRequests();
        $this->assertSame(['test', 'other', 'test', 'test', 'test'], array_column($requests, 'model'));
        $this->assertStringContainsString(self::CHILD_TASK, $requests[1]['content']);
        $this->assertSame([], array_values(array_filter(
            $requests,
            static fn (array $request): bool => str_contains($request['content'], self::REFUSED_CHILD_TASK),
        )), 'A refused model must not send the child task to any provider.');
    }
}
