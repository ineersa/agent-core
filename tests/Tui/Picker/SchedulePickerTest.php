<?php

declare(strict_types=1);

namespace Ineersa\Tui\Tests\Picker;

use Ineersa\CodingAgent\Extension\Builtin\Scheduling\DTO\SessionScheduleDTO;
use Ineersa\CodingAgent\Extension\Builtin\Scheduling\SchedulePicker;
use Ineersa\CodingAgent\Extension\Builtin\Scheduling\SessionScheduleRepository;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\Hatfield\ExtensionApi\Command\CommandContextInterface;
use Ineersa\Hatfield\ExtensionApi\Session\SessionContextInterface;
use Ineersa\Tui\Runtime\BridgeTuiExtensionContext;
use Ineersa\Tui\Runtime\TuiSessionState;
use Ineersa\Tui\Tests\Support\TuiRuntimeContextBuilderTrait;
use Ineersa\Tui\Tests\Support\VirtualTuiHarness;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;

final class SchedulePickerTest extends TestCase
{
    use ClockSensitiveTrait;
    use TuiRuntimeContextBuilderTrait;

    public function testInspectAndCancelOnlyTheHighlightedSchedule(): void
    {
        $now = new \DateTimeImmutable('2026-12-17 11:46:15', \IntlTimeZone::createDefault()->toDateTimeZone());
        self::mockTime($now->setTimezone(new \DateTimeZone('UTC')));
        $dir = TestDirectoryIsolation::createProjectTempDir('schedule-picker');
        $harness = new VirtualTuiHarness(columns: 80, sessionId: 'owner');
        try {
            $repository = new SessionScheduleRepository(new FilesystemAdapter('schedules', 0, $dir), new LockFactory(new FlockStore($dir)));
            $repository->activate('owner');
            $controller = $repository->controllerId('owner');
            $this->assertNotNull($controller);
            $first = str_repeat('a', 32);
            $second = str_repeat('b', 32);
            $repository->save(new SessionScheduleDTO($first, 'owner', $controller, 'bash', ['command' => 'echo FIRST'], '1 minute', $now, null));
            $repository->save(new SessionScheduleDTO($second, 'owner', $controller, 'bash', ['command' => "echo SECOND\n".str_repeat('long ', 40).'TAIL'], '2 minutes', $now, $now->modify('+1 hour')));
            $repository->save(new SessionScheduleDTO('old', 'owner', $controller, 'bash', ['command' => 'EXPIRED'], '1 minute', $now->modify('-1 day'), $now));
            $session = $this->createStub(SessionContextInterface::class);
            $session->method('getSessionId')->willReturn('owner');
            $picker = new SchedulePicker($repository, $session);
            $picker->wire(new BridgeTuiExtensionContext($this->buildTuiContext()->withTui($harness->tui())->withScreen($harness->screen())->withState(new TuiSessionState('owner'))->build()));
            $harness->startInputLoop();
            $picker->handle('', $this->createStub(CommandContextInterface::class));
            $screen = $harness->plainScreenText();
            $this->assertStringNotContainsString('EXPIRED', $screen);
            $this->assertStringNotContainsString($first, $screen);
            $this->assertStringContainsString('11:47:15  echo FIRST', $screen);
            $this->assertStringContainsString('Every 1 minute', $screen);
            $this->assertStringContainsString('session close', $screen);
            $harness->sendInput("\x1b[B");
            $harness->terminal()->simulateResize(40, 30);
            $screen = $harness->plainScreenText();
            $this->assertStringContainsString('11:48:15  echo SECOND', $screen);
            $this->assertStringContainsString('Every 2 minutes', $screen);
            $this->assertStringContainsString('12:46:15', $screen);
            $this->assertStringContainsString('TAIL', $screen);
            foreach (["\r", "\x1b"] as $back) {
                $harness->sendInput("\r");
                $this->assertStringContainsString('echo SECOND', $harness->plainScreenText());
                $this->assertStringContainsString('→ No', $harness->plainScreenText());
                $harness->sendInput($back);
                $this->assertStringContainsString('→ 11:48:15  echo SECOND', $harness->plainScreenText());
                $this->assertArrayHasKey($second, $repository->all('owner'));
            }
            $harness->sendInput("\r");
            $harness->sendInput("\x1b[B");
            $harness->sendInput("\r");
            $this->assertArrayNotHasKey($second, $repository->all('owner'));
            $this->assertArrayHasKey($first, $repository->all('owner'));
            $this->assertFalse($harness->screen()->hasInputOverlay());

            // A schedule can expire while confirmation is open. The snapshot
            // must not imply another cancellation took place.
            $repository->cancel('owner', $first);
            $repository->save(new SessionScheduleDTO('ending', 'owner', $controller, 'bash', ['command' => 'echo LAST'], '1 hour', $now, $now->modify('+1 minute')));
            $picker->handle('', $this->createStub(CommandContextInterface::class));
            $this->assertStringContainsString('No repeat  echo LAST', $harness->plainScreenText());
            $harness->sendInput("\r");
            self::mockTime($now->modify('+1 minute'));
            $harness->sendInput("\x1b[B");
            $harness->sendInput("\r");
            $this->assertSame('Schedule is no longer active.', $harness->screen()->status('scheduling'));
            $context = $this->createMock(CommandContextInterface::class);
            $context->expects($this->once())->method('notify')->with('No schedules in this live session.');
            $picker->handle('', $context);
            $this->assertFalse($harness->screen()->hasInputOverlay());
        } finally {
            $harness->stopInputLoop();
            TestDirectoryIsolation::removeDirectory($dir);
        }
    }
}
