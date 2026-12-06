<?php

declare(strict_types=1);

namespace Ineersa\AgentCore\Tests\Infrastructure\SymfonyAi;

use Ineersa\AgentCore\Domain\Message\AgentMessage;
use Ineersa\AgentCore\Infrastructure\SymfonyAi\ConversationHistoryConversion;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ConversationHistoryConversionTest extends TestCase
{
    private const SOURCE = 'zai/glm-5.4';
    private const TARGET = 'openai-codex/gpt-6-astra';

    public function testSameModelKeepsThinkingForNativeReplay(): void
    {
        $message = self::assistant(
            content: [['type' => 'text', 'text' => 'Done']],
            details: ['thinking' => 'plan', 'thinking_signature' => '{"type":"reasoning","id":"rs_1"}'],
            metadata: ['source_model' => self::SOURCE],
        );

        $converted = self::convert([$message], self::SOURCE);

        $this->assertSame($message->content, $converted[0]->content);
        $this->assertSame($message->details, $converted[0]->details);
        $this->assertTrue($converted[0]->metadata[ConversationHistoryConversion::METADATA_PRESERVE_NATIVE_ITEM_IDS]);
    }

    /**
     * Subject: another model's reasoning is private to that model. Replaying it as a
     * visible text part makes the target model treat it as part of the assistant's reply.
     */
    public function testOtherModelDropsThinkingInsteadOfConvertingItToText(): void
    {
        $message = self::assistant(
            content: [['type' => 'text', 'text' => 'Done']],
            details: ['thinking' => 'secret plan', 'thinking_signature' => '{"type":"reasoning","id":"rs_1"}'],
            metadata: ['source_model' => self::SOURCE],
        );

        $converted = self::convert([$message]);

        $this->assertSame([['type' => 'text', 'text' => 'Done']], $converted[0]->content);
        $this->assertNull($converted[0]->details);
        $this->assertFalse($converted[0]->metadata[ConversationHistoryConversion::METADATA_PRESERVE_NATIVE_ITEM_IDS]);
    }

    public function testOtherModelKeepsUnrelatedDetailsAndStripsTextSignatures(): void
    {
        $message = self::assistant(
            content: [['type' => 'text', 'text' => 'Done', 'text_signature' => 'sig_1']],
            details: ['thinking' => 'plan', 'stop_reason' => 'end_turn'],
            metadata: ['source_model' => self::SOURCE],
        );

        $converted = self::convert([$message]);

        $this->assertSame([['type' => 'text', 'text' => 'Done']], $converted[0]->content);
        $this->assertSame(['stop_reason' => 'end_turn'], $converted[0]->details);
    }

    public function testOtherModelRemovesOrderedThinkingPartsWithoutAddingText(): void
    {
        $message = self::assistant(
            content: [
                ['type' => 'thinking'],
                ['type' => 'text', 'text' => 'answer'],
                ['type' => 'thinking', 'thinking_signature' => '{"type":"reasoning","id":"rs_2"}'],
            ],
            details: ['thinking' => 'plan'],
            metadata: ['source_model' => self::SOURCE],
        );

        $converted = self::convert([$message]);

        $this->assertSame([['type' => 'text', 'text' => 'answer']], $converted[0]->content);
        $this->assertNull($converted[0]->details);
    }

    public function testOtherModelThinkingOnlyMessageKeepsNoContent(): void
    {
        $message = self::assistant(
            content: [],
            details: ['thinking' => 'interrupted before answering'],
            metadata: ['source_model' => self::SOURCE],
        );

        $converted = self::convert([$message]);

        $this->assertSame([], $converted[0]->content);
        $this->assertNull($converted[0]->details);
    }

    /**
     * @param array<string, mixed> $metadata
     */
    #[DataProvider('unknownSourceModels')]
    public function testUnknownSourceModelDropsThinking(array $metadata): void
    {
        $message = self::assistant(
            content: [['type' => 'text', 'text' => 'Done']],
            details: ['thinking' => 'plan'],
            metadata: $metadata,
        );

        $converted = self::convert([$message]);

        $this->assertSame([['type' => 'text', 'text' => 'Done']], $converted[0]->content);
        $this->assertNull($converted[0]->details);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function unknownSourceModels(): iterable
    {
        yield 'missing' => [[]];
        yield 'empty string' => [['source_model' => '']];
        yield 'non-string' => [['source_model' => [self::SOURCE]]];
    }

    public function testOtherModelStillRemapsToolCallIds(): void
    {
        $message = self::assistant(
            content: [['type' => 'text', 'text' => 'Done']],
            details: ['thinking' => 'plan'],
            metadata: [
                'source_model' => self::SOURCE,
                'tool_calls' => [['id' => 'call_native|fc_native', 'name' => 'bash', 'arguments' => ['command' => 'pwd']]],
            ],
        );

        $converted = self::convert([$message]);

        $this->assertSame([['type' => 'text', 'text' => 'Done']], $converted[0]->content);
        $this->assertSame('call_native_fc_native', $converted[0]->metadata['tool_calls'][0]['id']);
    }

    public function testSourceMessageIsNotMutated(): void
    {
        $message = self::assistant(
            content: [['type' => 'thinking'], ['type' => 'text', 'text' => 'answer']],
            details: ['thinking' => 'plan', 'thinking_signature' => '{"type":"reasoning","id":"rs_1"}'],
            metadata: ['source_model' => self::SOURCE],
        );
        $snapshot = [$message->content, $message->details, $message->metadata];

        self::convert([$message]);

        $this->assertSame($snapshot, [$message->content, $message->details, $message->metadata]);
    }

    /**
     * @param list<array<string, mixed>> $content
     * @param array<string, mixed>|null  $details
     * @param array<string, mixed>       $metadata
     */
    private static function assistant(array $content, ?array $details, array $metadata): AgentMessage
    {
        return new AgentMessage(role: 'assistant', content: $content, details: $details, metadata: $metadata);
    }

    /**
     * @param list<AgentMessage> $messages
     *
     * @return list<AgentMessage>
     */
    private static function convert(array $messages, string $target = self::TARGET): array
    {
        $idMap = [];
        $usedIds = [];

        return (new ConversationHistoryConversion())->convertMessages($messages, $target, $idMap, $usedIds);
    }
}
