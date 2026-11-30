<?php

declare(strict_types=1);

namespace Ineersa\AgentCore\Tests\Application\Pipeline;

use Ineersa\AgentCore\Application\Pipeline\RunContextAppender;
use Ineersa\AgentCore\Contract\RunContextContributorInterface;
use Ineersa\AgentCore\Domain\Command\CoreCommandKind;
use Ineersa\AgentCore\Domain\Event\RunEventTypeEnum;
use Ineersa\AgentCore\Domain\Message\AgentMessage;
use Ineersa\AgentCore\Domain\Run\RunState;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use PHPUnit\Framework\TestCase;

final class RunContextAppenderTest extends TestCase
{
    public function testAppendsContextWithoutRewritingPrefixOrCreatingMailboxReceipts(): void
    {
        $state = new RunState('run', RunStatus::Running, messages: [new AgentMessage('system', [['type' => 'text', 'text' => 'Stable']])]);
        $message = new AgentMessage('user-context', [['type' => 'text', 'text' => 'Current capabilities']]);
        $contributor = $this->createMock(RunContextContributorInterface::class);
        $contributor->expects($this->once())->method('contextMessage')->with($state)->willReturn($message);
        $result = (new RunContextAppender([$contributor]))->append($state);
        $this->assertSame([$state->messages[0], $message], $result->state->messages);
        $this->assertSame([[
            'type' => RunEventTypeEnum::AgentCommandApplied->value,
            'payload' => ['kind' => CoreCommandKind::AppendMessage, 'message' => $message->toArray()],
        ]], $result->eventSpecs);
        $this->assertFalse($result->shouldContinue);
        $this->assertSame([], $result->effects);
    }

    public function testNoContributionProducesNoEvent(): void
    {
        $state = new RunState('run', RunStatus::Running);
        $contributor = $this->createStub(RunContextContributorInterface::class);
        $contributor->method('contextMessage')->willReturn(null);
        $result = (new RunContextAppender([$contributor]))->append($state);
        $this->assertEquals($state, $result->state);
        $this->assertSame([], $result->eventSpecs);
    }

    public function testContributorCannotInjectSystemMessages(): void
    {
        $contributor = $this->createStub(RunContextContributorInterface::class);
        $contributor->method('contextMessage')->willReturn(new AgentMessage('system', []));
        $this->expectExceptionMessage('Run context contributors must return user-context messages.');
        (new RunContextAppender([$contributor]))->append(new RunState('run', RunStatus::Running));
    }
}
