<?php

declare(strict_types=1);

namespace Ineersa\Tui\Tests\Listener;

use Ineersa\Tui\Command\NoOp;
use Ineersa\Tui\Command\SlashCommand;
use Ineersa\Tui\Listener\TemporarySessionCommandHandler;
use Ineersa\Tui\Runtime\Contract\TuiSessionSwitchServiceInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(TemporarySessionCommandHandler::class)]
final class TemporarySessionCommandHandlerTest extends TestCase
{
    #[Test]
    public function testHandleRequestsATemporaryDraftAndReturnsNoOp(): void
    {
        $switch = $this->createMock(TuiSessionSwitchServiceInterface::class);
        $switch->expects($this->once())->method('requestNewDraft')->with(null, true);
        $switch->expects($this->never())->method('requestResume');

        $result = (new TemporarySessionCommandHandler($switch))->handle(new SlashCommand('temporary', '', '/temporary'));

        $this->assertInstanceOf(NoOp::class, $result);
    }

    #[Test]
    public function testHandleIgnoresArgs(): void
    {
        $switch = $this->createMock(TuiSessionSwitchServiceInterface::class);
        $switch->expects($this->once())->method('requestNewDraft')->with(null, true);

        $result = (new TemporarySessionCommandHandler($switch))->handle(new SlashCommand('temporary', 'some args', '/temporary some args'));

        $this->assertInstanceOf(NoOp::class, $result);
    }
}
