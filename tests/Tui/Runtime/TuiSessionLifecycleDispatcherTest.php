<?php

declare(strict_types=1);

namespace Ineersa\Tests\Tui\Runtime;

use Ineersa\Tui\Runtime\TuiSessionLifecycleDispatcher;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(TuiSessionLifecycleDispatcher::class)]
final class TuiSessionLifecycleDispatcherTest extends TestCase
{
    #[Test]
    public function testDispatchSessionEndedCallsSubscribersInRegistrationOrder(): void
    {
        $dispatcher = new TuiSessionLifecycleDispatcher();

        $received = [];
        $dispatcher->subscribe(static function () use (&$received): void {
            $received[] = 'first';
        });
        $dispatcher->subscribe(static function () use (&$received): void {
            $received[] = 'second';
        });

        $dispatcher->dispatchSessionEnded();

        $this->assertSame(['first', 'second'], $received);
    }

    #[Test]
    public function testDispatchStopsAtFirstSubscriberException(): void
    {
        $dispatcher = new TuiSessionLifecycleDispatcher();

        $dispatcher->subscribe(static function (): void {
            throw new \RuntimeException('First subscriber error');
        });
        $dispatcher->subscribe(static function (): void {
            self::fail('Second subscriber must NOT be reached after first throw.');
        });

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('First subscriber error');

        $dispatcher->dispatchSessionEnded();
    }
}
