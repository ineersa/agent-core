<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Acp;

use Ineersa\CodingAgent\Acp\AcpStreamTracker;
use PHPUnit\Framework\TestCase;

final class AcpStreamTrackerTest extends TestCase
{
    public function testACompletionDeliversOnlyWhatWasNotStreamed(): void
    {
        $tracker = new AcpStreamTracker();
        $tracker->streamText('run-1_s1_text_0', 's1', 'Hel');
        $tracker->streamText('run-1_s1_text_0', 's1', 'lo');

        $this->assertSame('', $tracker->completeText('run-1_s1_text_0', 's1', 'Hello'));
        $this->assertSame(' world', $tracker->completeText('run-1_s1_text_0', 's1', 'Hello world'));
        // The block completes once more, and its message with it: the client got everything by then.
        $this->assertSame('', $tracker->completeText('run-1_s1_text_0', 's1', 'Hello world'));
        $this->assertSame('', $tracker->completeMessageText('s1', 'Hello world'));
    }

    public function testABlockNothingWasStreammedOfIsDeliveredWholeByItsCompletion(): void
    {
        $tracker = new AcpStreamTracker();

        $this->assertSame('Hello', $tracker->completeText('run-1_s1_text_0', 's1', 'Hello'));
        $this->assertSame('Hmm', $tracker->completeThinking('run-1_s1_thinking', 's1', 'Hmm'));
        $this->assertSame('', $tracker->completeMessageThinking('s1', 'Hmm'));
    }

    public function testACompletionOfAnotherTextThanTheOneStreammedAddsNothing(): void
    {
        $tracker = new AcpStreamTracker();
        $tracker->streamText('run-1_s1_text_0', 's1', 'Goodbye!');

        // A signed completion may replace the text a provider streamed: appending to it would garble what the
        // client shows.
        $this->assertSame('', $tracker->completeText('run-1_s1_text_0', 's1', 'Hello'));
        $this->assertSame('', $tracker->completeMessageText('s1', 'Hello'));
        $this->assertSame('', $tracker->completeText('run-1_s1_text_0', 's1', ''));
    }

    public function testBlocksAreToldApartWhileTheirMessageCountsWhatAllOfThemStreamed(): void
    {
        $tracker = new AcpStreamTracker();
        $tracker->streamText('run-1_s1_text_0', 's1', 'Hello');
        $tracker->streamText('run-1_s1_text_1', 's1', ' cruel');

        $this->assertSame('', $tracker->completeText('run-1_s1_text_0', 's1', 'Hello'));
        $this->assertSame(' world', $tracker->completeText('run-1_s1_text_1', 's1', ' cruel world'));
        $this->assertSame('Hello cruel world', $tracker->streamedText('s1'));

        // A message reports its thinking as a whole: what its blocks streamed counts for it.
        $tracker->streamThinking('run-1_s1_thinking', 's1', 'Let me ');
        $this->assertSame('think.', $tracker->completeMessageThinking('s1', 'Let me think.'));
    }

    public function testResetForgetsWhatWasStreammed(): void
    {
        $tracker = new AcpStreamTracker();
        $tracker->streamText('run-1_s1_text_0', 's1', 'Hello');

        $tracker->reset();

        $this->assertSame('', $tracker->streamedText('s1'));
        $this->assertSame('Hello', $tracker->completeText('run-1_s1_text_0', 's1', 'Hello'));
    }
}
