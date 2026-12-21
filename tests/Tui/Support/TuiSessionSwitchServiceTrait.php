<?php

declare(strict_types=1);

namespace Ineersa\Tui\Tests\Support;

use Ineersa\CodingAgent\Runtime\Contract\AgentSessionClient;
use Ineersa\Tui\Application\TuiSessionSwitchService;
use Ineersa\Tui\Runtime\TuiSessionState;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;

/**
 * Builds a real {@see TuiSessionSwitchService} over a virtual terminal. Its pending
 * target ({@see TuiSessionSwitchService::consumePendingSwitch()}) and reload
 * intent show what a test's code under test requested.
 */
trait TuiSessionSwitchServiceTrait
{
    private function sessionSwitch(?TuiSessionState $state = null, ?Tui $tui = null, ?AgentSessionClient $client = null): TuiSessionSwitchService
    {
        \assert($this instanceof TestCase, 'TuiSessionSwitchServiceTrait can only be used in PHPUnit TestCase classes');

        return new TuiSessionSwitchService(
            $tui ?? new Tui(terminal: new VirtualTerminal()),
            $client ?? $this->createStub(AgentSessionClient::class),
            $state ?? new TuiSessionState('session-switch-test'),
            new NullLogger(),
        );
    }
}
