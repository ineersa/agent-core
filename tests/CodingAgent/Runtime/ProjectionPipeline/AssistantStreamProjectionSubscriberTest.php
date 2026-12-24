<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Runtime\ProjectionPipeline;

use Ineersa\AgentCore\Application\Pipeline\ToolExecutionEndPayloadCodec;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Tests\Support\AttributeSerializerValidatorTestFactory;
use Ineersa\CodingAgent\Runtime\Process\RuntimeEventPerRunCompactBuffer;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlock;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlockKindEnum;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptProjectionState;
use Ineersa\CodingAgent\Runtime\ProjectionPipeline\AssistantStreamProjectionSubscriber;
use Ineersa\CodingAgent\Runtime\ProjectionPipeline\TranscriptProjector;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEvent;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventMapper;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventTypeEnum;
use Ineersa\Tui\Runtime\TuiSessionState;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Bridge\OpenAIChatGPT\MessageItem;
use Symfony\Component\EventDispatcher\EventDispatcher;

final class AssistantStreamProjectionSubscriberTest extends TestCase
{
    private TranscriptProjector $projector;

    protected function setUp(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new AssistantStreamProjectionSubscriber());
        $this->projector = new TranscriptProjector($dispatcher, new TranscriptProjectionState());
    }

    public function testCanonicalReplayRetainsAdjacentMessagesAndToolOrderWithoutSignaturesOnTheWire(): void
    {
        $completion = $this->completion();
        $this->assertSame('', $completion->payload['text']);
        $this->assertStringNotContainsString('encrypted_content', json_encode($completion->payload, \JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('text_signature', json_encode($completion->payload, \JSON_THROW_ON_ERROR));
        $this->projector->accept($completion);
        $blocks = $this->projector->blocks();
        $this->assertSame(['Summary', 'same', 'read()', 'same', 'Answer'], array_column($blocks, 'text'));
        $this->assertSame([TranscriptBlockKindEnum::AssistantThinking, TranscriptBlockKindEnum::AssistantMessage, TranscriptBlockKindEnum::ToolCall, TranscriptBlockKindEnum::AssistantMessage, TranscriptBlockKindEnum::AssistantMessage], array_column($blocks, 'kind'));
        $this->assertSame(['commentary', 'commentary', 'final_answer'], array_column(array_column([$blocks[1], $blocks[3], $blocks[4]], 'meta'), 'phase'));
        $this->assertSame('call', $blocks[2]->meta['tool_call_id']);
        $this->assertSame('second', $blocks[3]->meta['item_id']);
        $this->assertCount(5, array_unique(array_column($blocks, 'id')));
        foreach ([$blocks[0], $blocks[1], $blocks[3], $blocks[4]] as $block) {
            $this->assertTrue($block->meta['message_completed'] ?? null);
        }
        $this->assertArrayNotHasKey('message_completed', $blocks[2]->meta);
        $serializer = AttributeSerializerValidatorTestFactory::serializer(withBackedEnumNormalizer: true);
        $restored = $serializer->denormalize($serializer->normalize($blocks[4]), TranscriptBlock::class);
        $this->assertInstanceOf(TranscriptBlock::class, $restored);
        $this->assertTrue($restored->meta['message_completed'] ?? null);
        $this->projector->accept($completion);
        $this->assertCount(5, $this->projector->blocks());
    }

    public function testLateTerminalMessagesReconcileIncrementallyWithoutLosingLocalUiBlocks(): void
    {
        $session = new TuiSessionState('run');
        $this->projector->accept(new RuntimeEvent(RuntimeEventTypeEnum::AssistantThinkingStarted->value, 'run', 0, ['step_id' => 'step', 'block_id' => 'thinking', 'text' => 'Summary']));
        $this->projector->accept(new RuntimeEvent(RuntimeEventTypeEnum::AssistantMessageCompleted->value, 'run', 0, ['message_id' => 'step', 'tool_calls' => [['id' => 'call', 'name' => 'read', 'arguments' => []]]]));
        $this->projector->accept(new RuntimeEvent(RuntimeEventTypeEnum::AssistantTextCompleted->value, 'run', 0, ['step_id' => 'step', 'block_id' => 'run_step_text_final', 'item_id' => 'final', 'output_index' => 4, 'phase' => 'final_answer', 'text' => 'Answer']));
        $session->applyTranscriptChangeSet($this->projector->drainChanges());
        // Native checkpoints must stand alone when process buffering prunes start/delta events.
        $this->assertSame(['Summary', 'read()', 'Answer'], array_column($session->transcript, 'text'));
        $session->transcript[] = new TranscriptBlock('local', TranscriptBlockKindEnum::System, 'run', 100, 'Local notification');
        $this->projector->accept($this->completion());
        $changes = $this->projector->drainChanges();
        $this->assertFalse($changes->isFull());
        $this->assertNotEmpty($changes->removals);
        $session->applyTranscriptChangeSet($changes);
        $this->assertContains('Local notification', array_column($session->transcript, 'text'));
        $content = array_values(array_filter($session->transcript, static fn ($block): bool => TranscriptBlockKindEnum::System !== $block->kind));
        $this->assertSame(['Summary', 'same', 'read()', 'same', 'Answer'], array_column($content, 'text'));
        $this->assertSame(array_column($this->projector->blocks(), 'id'), array_column($content, 'id'));
        $this->assertTrue($content[4]->meta['message_completed'] ?? null);
    }

    public function testRetryDropsOldNativeMessagesButLeavesUnphasedTextAlone(): void
    {
        $this->projector->accept(new RuntimeEvent(RuntimeEventTypeEnum::AssistantTextStarted->value, 'run', 0, ['step_id' => 'step', 'block_id' => 'native', 'item_id' => 'old', 'output_index' => 0, 'phase' => 'commentary', 'text' => 'Old attempt']));
        $this->projector->accept(new RuntimeEvent(RuntimeEventTypeEnum::AssistantTextStarted->value, 'run', 0, ['step_id' => 'other', 'block_id' => 'plain', 'text' => 'Plain']));
        $this->projector->accept(new RuntimeEvent(RuntimeEventTypeEnum::AssistantMessageFailed->value, 'run', 0, ['message_id' => 'step']));
        $this->assertFalse($this->projector->blocks()[0]->streaming);
        $this->assertArrayNotHasKey('message_completed', $this->projector->blocks()[0]->meta);
        $this->projector->accept(new RuntimeEvent(RuntimeEventTypeEnum::AssistantMessageStarted->value, 'run', 0, ['step_id' => 'step']));
        $blocks = $this->projector->blocks();
        $this->assertSame(['Plain', 'Assistant message failed'], array_column($blocks, 'text'));
        $this->assertArrayNotHasKey('message_completed', $blocks[0]->meta);
    }

    public function testALaterReasoningSegmentReopensTheThinkingBlockAndStreamsAfterTheEarlierText(): void
    {
        $segment = ['step_id' => 'step', 'block_id' => 'run_step_thinking'];
        $thinking = fn (): TranscriptBlock => $this->projector->blocks()[0];

        $this->projector->accept(new RuntimeEvent(RuntimeEventTypeEnum::AssistantThinkingStarted->value, 'run', 0, $segment));
        $this->projector->accept(new RuntimeEvent(RuntimeEventTypeEnum::AssistantThinkingDelta->value, 'run', 0, $segment + ['thinking' => 'First plan.']));
        $this->projector->accept(new RuntimeEvent(RuntimeEventTypeEnum::AssistantThinkingCompleted->value, 'run', 0, $segment + ['thinking' => 'First plan.']));
        $this->assertSame('First plan.', $thinking()->text);
        $this->assertFalse($thinking()->streaming);

        // The stream observer reports each completion with the cumulative text of the stream.
        $this->projector->accept(new RuntimeEvent(RuntimeEventTypeEnum::AssistantThinkingStarted->value, 'run', 0, $segment));
        $this->assertTrue($thinking()->streaming, 'A later segment reopens the completed block.');
        $this->projector->accept(new RuntimeEvent(RuntimeEventTypeEnum::AssistantThinkingDelta->value, 'run', 0, $segment + ['thinking' => 'Second look.']));
        $this->assertSame('First plan.Second look.', $thinking()->text, 'The later segment streams after the earlier one.');
        $this->projector->accept(new RuntimeEvent(RuntimeEventTypeEnum::AssistantThinkingCompleted->value, 'run', 0, $segment + ['thinking' => 'First plan.Second look.']));
        $this->assertSame('First plan.Second look.', $thinking()->text);
        $this->assertFalse($thinking()->streaming);
    }

    public function testCompletedMessageRestoresTextDroppedByCompactBuffer(): void
    {
        $buffer = new RuntimeEventPerRunCompactBuffer();
        $buffer->ingest(new RuntimeEvent(RuntimeEventTypeEnum::AssistantTextStarted->value, 'run', 0, ['step_id' => 'step', 'block_id' => 'run_step_text', 'text' => '21:08']), observedRun: true);
        $buffer->ingest(new RuntimeEvent(RuntimeEventTypeEnum::AssistantTextDelta->value, 'run', 0, ['step_id' => 'step', 'block_id' => 'run_step_text', 'text' => ':5']), observedRun: true);
        foreach ($buffer->drain('run') as $event) {
            $this->projector->accept($event);
        }
        $this->assertSame(['21:08:5'], array_column($this->projector->blocks(), 'text'));
        $this->assertTrue($this->projector->blocks()[0]->streaming);

        $buffer->ingest(new RuntimeEvent(RuntimeEventTypeEnum::AssistantTextDelta->value, 'run', 0, ['step_id' => 'step', 'block_id' => 'run_step_text', 'text' => '1']), observedRun: true);
        $buffer->ingest(new RuntimeEvent(RuntimeEventTypeEnum::AssistantMessageCompleted->value, 'run', 10, ['message_id' => 'step', 'text' => '21:08:51']), observedRun: true);
        foreach ($buffer->drain('run') as $event) {
            $this->projector->accept($event);
        }

        $blocks = $this->projector->blocks();
        $this->assertCount(1, $blocks);
        $this->assertSame('run_step_text', $blocks[0]->id);
        $this->assertSame(TranscriptBlockKindEnum::AssistantMessage, $blocks[0]->kind);
        $this->assertSame('21:08:51', $blocks[0]->text);
        $this->assertFalse($blocks[0]->streaming);
        $this->assertTrue($blocks[0]->meta['message_completed'] ?? null);
    }

    public function testCompletedMessageRestoresThinkingDroppedByCompactBuffer(): void
    {
        $buffer = new RuntimeEventPerRunCompactBuffer();
        $buffer->ingest(new RuntimeEvent(RuntimeEventTypeEnum::AssistantThinkingStarted->value, 'run', 0, ['step_id' => 'step', 'block_id' => 'run_step_thinking']), observedRun: true);
        $buffer->ingest(new RuntimeEvent(RuntimeEventTypeEnum::AssistantThinkingDelta->value, 'run', 0, ['step_id' => 'step', 'block_id' => 'run_step_thinking', 'thinking' => 'Checking the']), observedRun: true);
        foreach ($buffer->drain('run') as $event) {
            $this->projector->accept($event);
        }
        $this->assertSame(['Checking the'], array_column($this->projector->blocks(), 'text'));
        $this->assertTrue($this->projector->blocks()[0]->streaming);

        $buffer->ingest(new RuntimeEvent(RuntimeEventTypeEnum::AssistantThinkingDelta->value, 'run', 0, ['step_id' => 'step', 'block_id' => 'run_step_thinking', 'thinking' => ' clock.']), observedRun: true);
        $buffer->ingest(new RuntimeEvent(RuntimeEventTypeEnum::AssistantThinkingCompleted->value, 'run', 0, ['step_id' => 'step', 'block_id' => 'run_step_thinking', 'thinking' => 'Checking the clock.']), observedRun: true);
        $buffer->ingest(new RuntimeEvent(RuntimeEventTypeEnum::AssistantMessageCompleted->value, 'run', 10, ['message_id' => 'step', 'text' => '21:08:51', 'details' => ['thinking' => 'Checking the clock.']]), observedRun: true);
        foreach ($buffer->drain('run') as $event) {
            $this->projector->accept($event);
        }

        $blocks = $this->projector->blocks();
        $this->assertCount(2, $blocks);
        $this->assertSame([TranscriptBlockKindEnum::AssistantThinking, TranscriptBlockKindEnum::AssistantMessage], array_column($blocks, 'kind'));
        $this->assertSame('run_step_thinking', $blocks[0]->id);
        $this->assertSame('Checking the clock.', $blocks[0]->text);
        $this->assertFalse($blocks[0]->streaming);
        $this->assertTrue($blocks[0]->meta['message_completed'] ?? null);
        $this->assertSame('21:08:51', $blocks[1]->text);
    }

    public function testCompletedMessageReconciliationEdgeCases(): void
    {
        // Completed message without text/thinking keeps what is already shown.
        $this->projector->accept(new RuntimeEvent(RuntimeEventTypeEnum::AssistantThinkingStarted->value, 'run', 0, ['step_id' => 'empty', 'block_id' => 'run_empty_thinking']));
        $this->projector->accept(new RuntimeEvent(RuntimeEventTypeEnum::AssistantThinkingDelta->value, 'run', 0, ['step_id' => 'empty', 'block_id' => 'run_empty_thinking', 'thinking' => 'Kept thought']));
        $this->projector->accept(new RuntimeEvent(RuntimeEventTypeEnum::AssistantTextStarted->value, 'run', 0, ['step_id' => 'empty', 'block_id' => 'run_empty_text', 'text' => 'Kept reply']));
        $this->projector->accept(new RuntimeEvent(RuntimeEventTypeEnum::AssistantMessageCompleted->value, 'run', 1, ['message_id' => 'empty', 'text' => '']));

        $blocks = $this->projector->blocks();
        $this->assertSame(['Kept thought', 'Kept reply'], array_column($blocks, 'text'));
        $this->assertFalse($blocks[0]->streaming);
        $this->assertFalse($blocks[1]->streaming);

        // Unchanged text/thinking on an already completed message causes no dirty upsert (no repaint).
        $this->projector->drainChanges();
        $this->projector->accept(new RuntimeEvent(RuntimeEventTypeEnum::AssistantMessageCompleted->value, 'run', 2, ['message_id' => 'empty', 'text' => 'Kept reply', 'details' => ['thinking' => 'Kept thought']]));
        $this->assertTrue($this->projector->drainChanges()->isEmpty());
        $this->assertCount(2, $this->projector->blocks());

        // A reply without any earlier streamed pieces still appears once.
        $this->projector->accept(new RuntimeEvent(RuntimeEventTypeEnum::AssistantMessageCompleted->value, 'run', 3, ['message_id' => 'fresh', 'text' => 'Direct answer', 'details' => ['thinking' => 'Direct thought']]));
        $blocks = $this->projector->blocks();
        $this->assertSame(['Kept thought', 'Kept reply', 'Direct thought', 'Direct answer'], array_column($blocks, 'text'));

        // Multiple text blocks for one message id without content are not overwritten with the combined text.
        $this->projector->accept(new RuntimeEvent(RuntimeEventTypeEnum::AssistantTextStarted->value, 'run', 0, ['step_id' => 'multi', 'block_id' => 'multi_1', 'text' => 'Part A']));
        $this->projector->accept(new RuntimeEvent(RuntimeEventTypeEnum::AssistantTextStarted->value, 'run', 0, ['step_id' => 'multi', 'block_id' => 'multi_2', 'text' => 'Part B']));
        $this->projector->accept(new RuntimeEvent(RuntimeEventTypeEnum::AssistantMessageCompleted->value, 'run', 4, ['message_id' => 'multi', 'text' => 'Part APart B']));
        $multiBlocks = array_values(array_filter(
            $this->projector->blocks(),
            static fn (TranscriptBlock $block): bool => 'multi' === ($block->meta['message_id'] ?? ''),
        ));
        $this->assertSame(['Part A', 'Part B'], array_column($multiBlocks, 'text'));
        $this->assertFalse($multiBlocks[0]->streaming);
        $this->assertFalse($multiBlocks[1]->streaming);
    }

    private function completion(): RuntimeEvent
    {
        $content = [['type' => 'thinking', 'text' => 'Summary', 'thinking_signature' => '{"type":"reasoning","encrypted_content":"opaque"}']];
        foreach ([['first', 'commentary', 'same'], ['second', 'commentary', 'same'], ['final', 'final_answer', 'Answer'], ['empty', 'final_answer', '']] as $index => [$id, $phase, $text]) {
            $signed = MessageItem::toText(['type' => 'message', 'id' => $id, 'role' => 'assistant', 'phase' => $phase, 'content' => [['type' => 'output_text', 'text' => $text]]]);
            $content[] = ['type' => 'text', 'text' => $text, 'text_signature' => $signed->getSignature()];
            if (0 === $index) {
                $content[] = ['type' => 'tool_call', 'tool_call_index' => 0];
            }
        }
        $mapper = new RuntimeEventMapper(new EventDispatcher(), new ToolExecutionEndPayloadCodec(AttributeSerializerValidatorTestFactory::serializer()), AttributeSerializerValidatorTestFactory::serializer());
        $event = $mapper->toRuntimeEvent(new RunEvent('run', 10, 1, 'llm_step_completed', ['step_id' => 'step', 'assistant_message' => ['content' => $content, 'details' => ['thinking' => 'Summary'], 'tool_calls' => [['id' => 'call', 'name' => 'read', 'arguments' => []]]]]));
        $this->assertNotNull($event);

        return $event;
    }
}
