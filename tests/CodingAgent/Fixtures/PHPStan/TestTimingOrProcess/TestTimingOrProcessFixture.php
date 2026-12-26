<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Fixtures\PHPStan\TestTimingOrProcess;

use Amp\Process\Process as AmpProcess;
use Revolt\EventLoop;
use Symfony\Component\Process\PhpProcess;
use Symfony\Component\Process\PhpSubprocess;
use Symfony\Component\Process\Process;

use function Amp\delay;

final class TestTimingOrProcessFixture
{
    public function forbiddenSleeps(): void
    {
        sleep(1);
        usleep(1);
        usleep(1);
        time_nanosleep(0, 1);
        time_sleep_until(1.0);
        delay(0.0);
        \Amp\delay(0.0);
    }

    public function forbiddenClock(): void
    {
        microtime(true);
        hrtime(true);
    }

    public function forbiddenProcesses(): void
    {
        new Process(['echo']);
        new PhpProcess('<?php');
        new PhpSubprocess(['echo']);
        new CustomProcessSubclass(['echo']);
        new class(['echo']) extends Process {};
        Process::fromShellCommandline('echo');
        CustomProcessSubclass::fromShellCommandline('echo');
        AmpProcess::start(['echo']);
        proc_open(['echo'], [], $pipes);
        popen('echo', 'r');
        pcntl_fork();
        exec('echo');
        shell_exec('echo');
        passthru('echo');
        system('echo');
        `echo "test"`;
        EventLoop::delay(1.0, static function (): void {});
    }

    public function forbiddenIgnores(): void
    {
        usleep(1); // @phpstan-ignore hatfield.testSleep
        // @phpstan-ignore hatfield.testClock (reason)
        microtime(true);
        // @phpstan-ignore hatfield.testProcess
        new Process(['echo']);
        // @phpstan-ignore hatfield.testProcess
        $this->sleep();
        usleep(1); // @phpstan-ignore-line
        // @phpstan-ignore-next-line
        new Process(['echo']);
    }

    public function allowed(): int
    {
        $this->sleep();
        $this->usleep();
        $this->microtime();
        $this->hrtime();
        $this->exec();
        $this->system();
        OtherProcess::fromShellCommandline('echo');
        OtherProcess::start(['echo']);
        new OtherProcess();
        $this->sleep(); // @phpstan-ignore-line

        return time();
    }

    private function sleep(): void
    {
    }

    private function usleep(): void
    {
    }

    private function microtime(): void
    {
    }

    private function hrtime(): void
    {
    }

    private function exec(): void
    {
    }

    private function system(): void
    {
    }
}
