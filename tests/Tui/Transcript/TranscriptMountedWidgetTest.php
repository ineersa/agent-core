<?php

declare(strict_types=1);

namespace Ineersa\Tui\Tests\Transcript;

use Ineersa\CodingAgent\Config\TuiTranscriptConfig;
use Ineersa\CodingAgent\Config\TuiTranscriptThinkingConfig;
use Ineersa\CodingAgent\Runtime\DTO\SubagentProgressSnapshotDTO;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlock;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlockKindEnum as Kind;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptChangeSet;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptProjectionState;
use Ineersa\Tui\Theme\DefaultTheme;
use Ineersa\Tui\Theme\ThemePalette;
use Ineersa\Tui\Transcript\TranscriptMountedWidget;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;

final class TranscriptMountedWidgetTest extends TestCase
{
    #[DataProvider('blockStates')]
    public function testCommitRule(Kind $kind, array $meta, bool $streaming, bool $final): void
    {
        $widget = $this->widget();
        $widget->setBlocks([new TranscriptBlock('block', $kind, 'run', 1, 'Visible content', $meta, $streaming)]);
        $this->assertSame($final, array_values($widget->all())[0]->isFinal());
    }

    public static function blockStates(): iterable
    {
        foreach ([Kind::AssistantMessage, Kind::AssistantThinking] as $kind) {
            yield $kind->value.' stopped segment' => [$kind, [], false, false];
            yield $kind->value.' streaming' => [$kind, [TranscriptProjectionState::MESSAGE_COMPLETED_META_KEY => true], true, false];
            yield $kind->value.' completed' => [$kind, [TranscriptProjectionState::MESSAGE_COMPLETED_META_KEY => true], false, true];
        }
        yield 'call awaiting result' => [Kind::ToolCall, ['tool_name' => 'bash', 'tool_call_id' => 'call'], false, false];
        yield 'running result' => [Kind::ToolResult, ['tool_name' => 'bash'], true, false];
        $card = ['tool_name' => 'subagent', 'subagent_progress' => new SubagentProgressSnapshotDTO('running', 'scout', 'agent_1', 'child_1', 'Task', 'test/model', 'medium')];
        yield 'live subagent card' => [Kind::ToolResult, $card, true, false];
        yield 'unsettled subagent card' => [Kind::ToolResult, $card, false, false];
        yield 'terminal subagent card' => [Kind::ToolResult, [...$card, 'subagent_final' => true], false, true];
        foreach (['is_error' => false, 'cancelled' => true, 'timed_out' => true, 'backgrounded' => true] as $key => $value) {
            yield 'terminal '.$key => [Kind::ToolResult, ['tool_name' => 'bash', $key => $value], false, true];
        }
        foreach ([Kind::Question, Kind::Approval] as $kind) {
            yield $kind->value.' pending' => [$kind, ['status' => 'pending'], false, false];
            yield $kind->value.' answered' => [$kind, ['status' => 'answered'], false, true];
        }
        foreach ([Kind::UserMessage, Kind::System, Kind::Error, Kind::Cancelled, Kind::Progress] as $kind) {
            yield $kind->value => [$kind, [], false, true];
            yield $kind->value.' streaming' => [$kind, [], true, false];
        }
    }

    public function testFinalPrefixWaitsForEarlierExchange(): void
    {
        $widget = $this->widget();
        $call = new TranscriptBlock('call', Kind::ToolCall, 'run', 1, 'bash', ['tool_call_id' => 'call', 'tool_name' => 'bash']);
        $later = new TranscriptBlock('later', Kind::System, 'run', 2, 'Later');
        $widget->setBlocks([$call, $later]);
        $this->assertSame([false, false], array_map(static fn ($node) => $node->isFinal(), array_values($widget->all())));
        $widget->applyChangeSet(TranscriptChangeSet::incremental([new TranscriptBlock('result', Kind::ToolResult, 'run', 3, 'Done', ['tool_call_id' => 'call', 'tool_name' => 'bash', 'is_error' => false])]));
        $this->assertSame([true, true], array_map(static fn ($node) => $node->isFinal(), array_values($widget->all())));
    }

    public function testSeparateSubagentResultReleasesTheCallAndFollowingNodes(): void
    {
        $widget = $this->widget();
        $call = new TranscriptBlock('call', Kind::ToolCall, 'run', 1, 'subagent', ['tool_call_id' => 'call', 'tool_name' => 'subagent']);
        $progress = new SubagentProgressSnapshotDTO('running', 'scout', 'agent_1', 'child_1', 'Task', 'test/model', 'medium');
        $result = new TranscriptBlock('result', Kind::ToolResult, 'run', 2, '', ['tool_call_id' => 'call', 'tool_name' => 'subagent', 'subagent_progress' => $progress], streaming: true);
        $later = new TranscriptBlock('later', Kind::System, 'run', 3, 'Later');
        $widget->setBlocks([$call, $result, $later]);
        $this->assertSame([false, false, false], array_map(static fn ($node) => $node->isFinal(), array_values($widget->all())));
        $widget->applyChangeSet(TranscriptChangeSet::incremental([$result->with(streaming: false, meta: [...$result->meta, 'subagent_final' => true, 'is_error' => false])]));
        $this->assertSame([true, true, true], array_map(static fn ($node) => $node->isFinal(), array_values($widget->all())));
    }

    public function testReorderedAndPrunedCommittedPrefixesRequireReplay(): void
    {
        $widget = $this->widget();
        $tui = new Tui(terminal: new VirtualTerminal(columns: 80, rows: 24));
        $tui->add($widget);
        $a = new TranscriptBlock('a', Kind::System, 'run', 1, 'A');
        $b = new TranscriptBlock('b', Kind::System, 'run', 2, 'B');
        $widget->setBlocks([$a, $b]);
        $tui->requestRender();
        $tui->processRender();
        $this->assertFalse($widget->setBlocks([$a, $b]));
        $this->assertTrue($widget->setBlocks([
            new TranscriptBlock('b', Kind::System, 'run', 1, 'B'),
            new TranscriptBlock('a', Kind::System, 'run', 2, 'A'),
        ]));
        $this->assertTrue($widget->applyChangeSet(TranscriptChangeSet::full([$a])));
        $this->assertFalse($widget->applyChangeSet(TranscriptChangeSet::full([$a])));
    }

    public function testReorderClearsFinalFlagsBeyondTheFormerBoundary(): void
    {
        $widget = $this->widget();
        $a = new TranscriptBlock('a', Kind::System, 'run', 1, 'A');
        $b = new TranscriptBlock('b', Kind::System, 'run', 2, 'B');
        $widget->setBlocks([$a, $b]);
        $widget->setBlocks([new TranscriptBlock('pending', Kind::Question, 'run', 0, 'Pending', ['status' => 'pending']), $a, $b]);
        $this->assertSame([false, false, false], array_map(static fn ($node) => $node->isFinal(), array_values($widget->all())));
    }

    public function testOnlyChangedCommittedRowsRequireReplay(): void
    {
        $widget = $this->widget();
        $tui = new Tui(terminal: new VirtualTerminal(columns: 80, rows: 24));
        $tui->add($widget);
        $final = new TranscriptBlock('final', Kind::System, 'run', 1, 'Committed');
        $live = new TranscriptBlock('live', Kind::AssistantMessage, 'run', 2, 'Live', streaming: true);
        $widget->setBlocks([$final, $live]);
        $tui->requestRender();
        $tui->processRender();
        $this->assertFalse($widget->applyChangeSet(TranscriptChangeSet::incremental([$live->with(text: 'Live changed')])));
        $this->assertFalse($widget->applyChangeSet(TranscriptChangeSet::incremental([$final->with(meta: ['invisible' => true])])));
        $this->assertTrue($widget->applyChangeSet(TranscriptChangeSet::incremental([$final->with(text: 'Committed changed')])));
        $this->assertTrue($widget->setBlocks([$live]));
        $this->assertFalse($widget->setBlocks([]));
        $this->assertFalse(array_values($widget->all())[0]->isFinal(), 'Welcome is replaced on first submission, so it stays live.');
    }

    #[TestWith([Kind::AssistantMessage])]
    #[TestWith([Kind::AssistantThinking])]
    public function testStreamingPartsRespectTheFinalPrefix(Kind $kind): void
    {
        $widget = $this->widget();
        $live = new TranscriptBlock('live', $kind, 'run', 2, "First paragraph\n\nSecond paragraph", streaming: true);
        $widget->setBlocks([$live]);
        $message = array_values($widget->all())[0];
        $this->assertFalse($message->isFinal());
        $this->assertSame([true, false], array_map(static fn ($part) => $part->isFinal(), array_values($message->all())));

        $pending = new TranscriptBlock('pending', Kind::Question, 'run', 1, 'Pending', ['status' => 'pending']);
        $widget->setBlocks([$pending, $live]);
        $this->assertSame([false, false], array_map(static fn ($part) => $part->isFinal(), array_values($message->all())));
    }

    public function testHiddenThinkingKeepsOneLivePlaceholder(): void
    {
        $widget = new TranscriptMountedWidget(new DefaultTheme(new ThemePalette('test', [])), new TuiTranscriptConfig(thinking: new TuiTranscriptThinkingConfig(visible: false)));
        $widget->setBlocks([new TranscriptBlock('live', Kind::AssistantThinking, 'run', 1, "First\n\nSecond", streaming: true)]);
        $message = array_values($widget->all())[0];
        $this->assertCount(1, $message->all());
        $this->assertFalse(array_values($message->all())[0]->isFinal());
    }

    public function testStreamingSuffixDoesNotCommitAnOpenListAndChunksStayCached(): void
    {
        $widget = $this->widget();
        $live = new TranscriptBlock('live', Kind::AssistantMessage, 'run', 1, "Intro\n\n1. one\n\n", streaming: true);
        $widget->setBlocks([$live]);
        $message = array_values($widget->all())[0];
        $chunk = array_values($message->all())[0];
        $this->assertStringNotContainsString('one', $chunk->getText());
        $revision = $chunk->getRenderRevision();
        $live = $live->with(text: $live->text.'1. two');
        $widget->applyChangeSet(TranscriptChangeSet::incremental([$live]));
        $this->assertSame($chunk, array_values($message->all())[0]);
        $this->assertSame($revision, $chunk->getRenderRevision(), 'Tail tokens must not invalidate committed markdown.');
        $this->assertStringContainsString("1. one\n\n1. two", array_values($message->all())[1]->getText());
        $widget->applyChangeSet(TranscriptChangeSet::incremental([$live->with(text: $live->text."\n\nNext")]));
        $this->assertCount(3, $message->all());
        $this->assertSame($chunk, array_values($message->all())[0]);
        $this->assertSame($revision, $chunk->getRenderRevision());
    }

    private function widget(): TranscriptMountedWidget
    {
        return new TranscriptMountedWidget(new DefaultTheme(new ThemePalette('test', [])));
    }
}
