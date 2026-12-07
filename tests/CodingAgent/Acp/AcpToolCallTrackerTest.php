<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Acp;

use Ineersa\AcpSdk\Schema\ContentBlock\Text;
use Ineersa\AcpSdk\Schema\SessionUpdate\ToolCall;
use Ineersa\AcpSdk\Schema\SessionUpdate\ToolCallUpdate;
use Ineersa\AcpSdk\Schema\ToolCallContent\Content;
use Ineersa\AcpSdk\Schema\ToolCallStatus;
use Ineersa\AcpSdk\Schema\ToolKind;
use Ineersa\CodingAgent\Acp\AcpToolCallTracker;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class AcpToolCallTrackerTest extends TestCase
{
    public function testAToolCallIsAnnouncedOncePerTurn(): void
    {
        $tracker = new AcpToolCallTracker();

        $this->assertEquals(new ToolCall('call-1', 'read', kind: ToolKind::Read, status: ToolCallStatus::Pending), $tracker->announce('call-1', 'read'));
        $this->assertNull($tracker->announce('call-1', 'read'));
        $this->assertEquals(new ToolCall('call-2', 'read', kind: ToolKind::Read, status: ToolCallStatus::Pending), $tracker->announce('call-2', 'read'));
        $this->assertNull($tracker->announce('', 'read'));
    }

    public function testDecodedArgumentsAreSentOnce(): void
    {
        $tracker = new AcpToolCallTracker();

        $this->assertEquals(
            new ToolCallUpdate('call-1', title: 'read: notes.txt', rawInput: ['path' => 'notes.txt']),
            $tracker->arguments('call-1', 'read', ['path' => 'notes.txt']),
        );
        $this->assertNull($tracker->arguments('call-1', 'read', ['path' => 'notes.txt']));
        // Arguments still streaming are a string, not the object the update carries.
        $this->assertNull($tracker->arguments('call-2', 'read', '{"path":"notes.txt"}'));
        $this->assertNull($tracker->arguments('call-3', 'read', null));
        $this->assertNull($tracker->arguments('', 'read', ['path' => 'notes.txt']));
    }

    public function testArgumentsGoOutAsAnObjectOnTheWire(): void
    {
        $tracker = new AcpToolCallTracker();

        // A tool called without arguments decodes to an empty array; encoded as it is, it would be an empty list.
        $this->assertSame(
            '{"sessionUpdate":"tool_call_update","toolCallId":"call-1","title":"list_files","rawInput":{}}',
            json_encode($tracker->arguments('call-1', 'list_files', [])),
        );
        $this->assertSame(
            '{"sessionUpdate":"tool_call_update","toolCallId":"call-2","title":"read: notes.txt","rawInput":{"path":"notes.txt"}}',
            json_encode($tracker->arguments('call-2', 'read', ['path' => 'notes.txt'])),
        );
    }

    public function testStreamedOutputAccumulatesPerToolCall(): void
    {
        $tracker = new AcpToolCallTracker();

        $this->assertSame('hello ', $tracker->appendOutput('call-1', 'hello '));
        $this->assertSame('hello world', $tracker->appendOutput('call-1', 'world'));
        $this->assertSame('hello world', $tracker->output('call-1'));
        $this->assertSame('', $tracker->output('call-2'));
    }

    public function testResetForgetsTheToolCallsOfTheTurn(): void
    {
        $tracker = new AcpToolCallTracker();
        $tracker->announce('call-1', 'read');
        $tracker->arguments('call-1', 'read', ['path' => 'notes.txt']);
        $tracker->appendOutput('call-1', 'hello');
        $tracker->asked('call-1', 'q-1');

        $tracker->reset();

        $this->assertNotNull($tracker->announce('call-1', 'read'));
        $this->assertNotNull($tracker->arguments('call-1', 'read', ['path' => 'other.txt']));
        $this->assertSame('', $tracker->output('call-1'));
        $this->assertNull($tracker->answered('q-1', true));
    }

    public function testAToolCallThatAskedTheUserIsCompletedByItsAnswer(): void
    {
        $tracker = new AcpToolCallTracker();
        $tracker->asked('call-ask', 'q-1');

        // The answer to another question completes nothing, and the same answer completes nothing twice.
        $this->assertNull($tracker->answered('q-2', true));
        $this->assertEquals(
            new ToolCallUpdate('call-ask', status: ToolCallStatus::Completed, content: [new Content(new Text('true'))]),
            $tracker->answered('q-1', true),
        );
        $this->assertNull($tracker->answered('q-1', true));
    }

    #[TestWith([false, 'false'])]
    #[TestWith(['red', 'red'])]
    #[TestWith([3, '3'])]
    #[TestWith([['red', 'blue'], '["red","blue"]'])]
    #[TestWith([null, 'null'])]
    public function testAnAnswerIsShownAsText(mixed $answer, string $text): void
    {
        $tracker = new AcpToolCallTracker();
        $tracker->asked('call-ask', 'q-1');

        $this->assertEquals(
            new ToolCallUpdate('call-ask', status: ToolCallStatus::Completed, content: [new Content(new Text($text))]),
            $tracker->answered('q-1', $answer),
        );
    }

    #[TestWith(['read', ToolKind::Read])]
    #[TestWith(['view_image', ToolKind::Read])]
    #[TestWith(['bash', ToolKind::Execute])]
    #[TestWith(['exec', ToolKind::Execute])]
    #[TestWith(['edit', ToolKind::Edit])]
    #[TestWith(['write', ToolKind::Edit])]
    #[TestWith(['delete', ToolKind::Delete])]
    #[TestWith(['move', ToolKind::Move])]
    #[TestWith(['grep', ToolKind::Search])]
    #[TestWith(['glob_files', ToolKind::Search])]
    #[TestWith(['fetch', ToolKind::Fetch])]
    #[TestWith(['subagent', ToolKind::Other])]
    #[TestWith(['ask_human', ToolKind::Other])]
    public function testTheKindOfAToolCallFollowsItsName(string $name, ToolKind $kind): void
    {
        $this->assertSame($kind, AcpToolCallTracker::kind($name));
    }

    public function testTheTitleNamesTheToolAndTheCommandOrPathItActsOn(): void
    {
        $this->assertSame('bash: rm -rf scratch', AcpToolCallTracker::title('bash', ['command' => "rm  -rf\nscratch"]));
        $this->assertSame('read: notes.txt', AcpToolCallTracker::title('read', ['path' => 'notes.txt']));
        $this->assertSame('edit: notes.txt', AcpToolCallTracker::title('edit', ['path' => 'notes.txt']));
        $this->assertSame('write: notes.txt', AcpToolCallTracker::title('write', ['path' => 'notes.txt']));
        // A tool whose arguments name neither a command nor a path keeps its name alone.
        $this->assertSame('ask_human', AcpToolCallTracker::title('ask_human', ['question' => 'Continue?']));
        $this->assertSame('bash', AcpToolCallTracker::title('bash', ['command' => " \n "]));
        $this->assertSame('read', AcpToolCallTracker::title('read', ['path' => ['notes.txt']]));
    }

    public function testALongTitleIsCut(): void
    {
        $title = AcpToolCallTracker::title('bash', ['command' => str_repeat('x', 240)]);

        // The limit is on the command; the tool name stands before it.
        $this->assertSame('bash: '.str_repeat('x', 200).'…', $title);
    }
}
