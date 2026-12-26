<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Castor;

use Amp\Process\Process as AmpProcess;
use Ineersa\CodingAgent\Tests\Fixtures\PHPStan\TestTimingOrProcess\CustomProcessSubclass;
use Ineersa\Tools\PHPStan\Rules\NoSleepClockOrProcessInTestsRule;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Symfony\Component\Process\PhpProcess;
use Symfony\Component\Process\PhpSubprocess;
use Symfony\Component\Process\Process;

/**
 * Forbidden: sleeps, clock calls, Symfony/Amp/native process creation (including
 * Process subclasses), named ignore comments for the three identifiers, and
 * blanket ignore comments on lines with those calls. Allowed: methods of the
 * same name on other classes, time(), and blanket ignores on unrelated lines.
 *
 * @extends RuleTestCase<NoSleepClockOrProcessInTestsRule>
 */
final class NoSleepClockOrProcessInTestsRuleTest extends RuleTestCase
{
    private const string GUIDANCE = 'test the logic directly, wait for a real event through an existing shared helper, or leave the test out; a new exception needs the owner\'s approval';

    public function testReportsSleepsClockProcessesAndIgnoreComments(): void
    {
        $this->analyse([__DIR__.'/../Fixtures/PHPStan/TestTimingOrProcess/TestTimingOrProcessFixture.php'], [
            [$this->callMessage('sleep()'), 19],
            [$this->callMessage('usleep()'), 20],
            [$this->callMessage('usleep()'), 21],
            [$this->callMessage('time_nanosleep()'), 22],
            [$this->callMessage('time_sleep_until()'), 23],
            [$this->callMessage('Amp\delay()'), 24],
            [$this->callMessage('Amp\delay()'), 25],
            [$this->callMessage('microtime()'), 30],
            [$this->callMessage('hrtime()'), 31],
            [$this->callMessage('new '.Process::class), 36],
            [$this->callMessage('new '.PhpProcess::class), 37],
            [$this->callMessage('new '.PhpSubprocess::class), 38],
            [$this->callMessage('new '.CustomProcessSubclass::class), 39],
            [$this->callMessage('new '.Process::class), 40],
            [$this->callMessage(Process::class.'::fromShellCommandline()'), 41],
            [$this->callMessage(Process::class.'::fromShellCommandline()'), 42],
            [$this->callMessage(AmpProcess::class.'::start()'), 43],
            [$this->callMessage('proc_open()'), 44],
            [$this->callMessage('popen()'), 45],
            [$this->callMessage('pcntl_fork()'), 46],
            [$this->callMessage('exec()'), 47],
            [$this->callMessage('shell_exec()'), 48],
            [$this->callMessage('passthru()'), 49],
            [$this->callMessage('system()'), 50],
            [$this->callMessage('backtick shell execution'), 51],
            [$this->callMessage('Revolt\EventLoop::delay()'), 52],
            [$this->namedIgnoreMessage(NoSleepClockOrProcessInTestsRule::IDENTIFIER_SLEEP), 57],
            [$this->namedIgnoreMessage(NoSleepClockOrProcessInTestsRule::IDENTIFIER_CLOCK), 59],
            [$this->namedIgnoreMessage(NoSleepClockOrProcessInTestsRule::IDENTIFIER_PROCESS), 61],
            [$this->namedIgnoreMessage(NoSleepClockOrProcessInTestsRule::IDENTIFIER_PROCESS), 63],
            ['No error with identifier hatfield.testProcess is reported on line 63.', 63],
            [$this->blanketIgnoreMessage('usleep()', NoSleepClockOrProcessInTestsRule::IDENTIFIER_SLEEP), 64],
            [$this->blanketIgnoreMessage('new '.Process::class, NoSleepClockOrProcessInTestsRule::IDENTIFIER_PROCESS), 66],
            // Blanket ignore on an unrelated line is not rejected by this rule (only unmatched by PHPStan here).
            ['No error to ignore is reported on line 80.', 80],
        ]);
    }

    protected function getRule(): Rule
    {
        return new NoSleepClockOrProcessInTestsRule($this->createReflectionProvider());
    }

    private function callMessage(string $call): string
    {
        return \sprintf('%s is forbidden in tests: %s.', $call, self::GUIDANCE);
    }

    private function namedIgnoreMessage(string $identifier): string
    {
        return \sprintf('Ignore comment for %s is forbidden in tests: %s in the test baseline.', $identifier, self::GUIDANCE);
    }

    private function blanketIgnoreMessage(string $call, string $identifier): string
    {
        return \sprintf('Blanket ignore comment cannot silence %s (%s) in tests: %s in the test baseline.', $call, $identifier, self::GUIDANCE);
    }
}
