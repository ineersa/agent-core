<?php

declare(strict_types=1);

namespace Ineersa\AgentCore\Tests\Application\Replay;

use Ineersa\AgentCore\Application\Replay\ReplayAssistantMessageFactory;
use Ineersa\AgentCore\Domain\Message\AgentMessageNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\Content\Text;
use Symfony\AI\Platform\Result\ToolCall;

final class ReplayAssistantMessageFactoryTest extends TestCase
{
    public static function assistantMessages(): iterable
    {
        yield 'text with tool call' => [new AssistantMessage(new Text('Reading.'), new ToolCall('call-1', 'read', ['path' => './a.txt']))];
        yield 'tool call only' => [new AssistantMessage(new ToolCall('call-1', 'read', ['path' => './a.txt']), new ToolCall('call-2', 'probe', ['b' => 1.0]))];
        yield 'text only' => [new AssistantMessage(new Text('Done.'))];
    }

    /** Replay builds metadata with the live builder: same keys, same order. */
    #[DataProvider('assistantMessages')]
    public function testReplayedMetadataMatchesLiveMetadataOrder(AssistantMessage $assistant): void
    {
        $normalizer = new AgentMessageNormalizer();
        $live = $normalizer->assistantMessage($assistant, 'provider/model');
        // RunStateReducer passes the canonical payload with the step model.
        $replayed = (new ReplayAssistantMessageFactory())->create($normalizer->assistantMessagePayload($assistant) + ['model' => 'provider/model']);

        $this->assertNotNull($replayed);
        $this->assertSame($live->metadata, $replayed->metadata);
        $this->assertSame(array_keys($live->metadata), array_keys($replayed->metadata));
    }

    public function testContentlessToolCallRecordUsesTheSameMetadataOrder(): void
    {
        $replayed = (new ReplayAssistantMessageFactory())->create([
            'role' => 'assistant',
            'content' => null,
            'tool_calls' => [['id' => 'call-1', 'name' => 'read', 'arguments' => ['n' => -0.0], 'order_index' => 0]],
            'model' => 'provider/model',
        ]);

        $this->assertNotNull($replayed);
        $this->assertSame([], $replayed->content);
        $this->assertSame(['source_model', 'tool_calls'], array_keys($replayed->metadata));
    }

    public function testPayloadMetadataKeepsItsKeysAheadOfReplayedIdentity(): void
    {
        $replayed = (new ReplayAssistantMessageFactory())->create([
            'role' => 'assistant',
            'content' => [['type' => 'text', 'text' => 'Done.']],
            'metadata' => ['custom' => true],
            'tool_calls' => [['id' => 'call-1', 'name' => 'read', 'arguments' => [], 'order_index' => 0]],
            'model' => 'provider/model',
        ]);

        $this->assertNotNull($replayed);
        $this->assertSame(['custom', 'source_model', 'tool_calls'], array_keys($replayed->metadata));
    }
}
