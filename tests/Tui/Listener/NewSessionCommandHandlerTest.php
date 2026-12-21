<?php

declare(strict_types=1);

namespace Ineersa\Tui\Tests\Listener;

use Ineersa\Tui\Application\TuiSessionSwitchTargetDTO;
use Ineersa\Tui\Command\NoOp;
use Ineersa\Tui\Command\SlashCommand;
use Ineersa\Tui\Listener\NewSessionCommandHandler;
use Ineersa\Tui\Tests\Support\TuiSessionSwitchServiceTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(NewSessionCommandHandler::class)]
final class NewSessionCommandHandlerTest extends TestCase
{
    use TuiSessionSwitchServiceTrait;

    #[Test]
    public function testHandleCallsRequestNewDraftAndReturnsNoOp(): void
    {
        $switch = $this->sessionSwitch();

        $handler = new NewSessionCommandHandler($switch);

        $result = $handler->handle(new SlashCommand('new', '', '/new'));

        $this->assertInstanceOf(NoOp::class, $result);
        $this->assertEquals(new TuiSessionSwitchTargetDTO(isDraft: true, sessionId: null, request: null), $switch->consumePendingSwitch(), 'Expected requestNewDraft() to be called');
    }

    #[Test]
    public function testHandleReturnsNoOpWithArgsIgnored(): void
    {
        $switch = $this->sessionSwitch();
        $handler = new NewSessionCommandHandler($switch);

        // /new with extra args — handler ignores them
        $result = $handler->handle(new SlashCommand('new', 'some args', '/new some args'));

        $this->assertInstanceOf(NoOp::class, $result);
    }
}
