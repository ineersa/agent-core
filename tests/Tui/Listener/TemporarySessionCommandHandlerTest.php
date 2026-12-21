<?php

declare(strict_types=1);

namespace Ineersa\Tui\Tests\Listener;

use Ineersa\Tui\Application\TuiSessionSwitchTargetDTO;
use Ineersa\Tui\Command\NoOp;
use Ineersa\Tui\Command\SlashCommand;
use Ineersa\Tui\Listener\TemporarySessionCommandHandler;
use Ineersa\Tui\Tests\Support\TuiSessionSwitchServiceTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(TemporarySessionCommandHandler::class)]
final class TemporarySessionCommandHandlerTest extends TestCase
{
    use TuiSessionSwitchServiceTrait;

    #[Test]
    public function testHandleRequestsATemporaryDraftAndReturnsNoOp(): void
    {
        $switch = $this->sessionSwitch();

        $result = (new TemporarySessionCommandHandler($switch))->handle(new SlashCommand('temporary', '', '/temporary'));

        $this->assertInstanceOf(NoOp::class, $result);
        $this->assertEquals(new TuiSessionSwitchTargetDTO(isDraft: true, sessionId: null, request: null, temporary: true), $switch->consumePendingSwitch());
    }

    #[Test]
    public function testHandleIgnoresArgs(): void
    {
        $switch = $this->sessionSwitch();

        $result = (new TemporarySessionCommandHandler($switch))->handle(new SlashCommand('temporary', 'some args', '/temporary some args'));

        $this->assertInstanceOf(NoOp::class, $result);
        $this->assertEquals(new TuiSessionSwitchTargetDTO(isDraft: true, sessionId: null, request: null, temporary: true), $switch->consumePendingSwitch());
    }
}
