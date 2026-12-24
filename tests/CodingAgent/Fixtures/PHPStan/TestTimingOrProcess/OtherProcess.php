<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Fixtures\PHPStan\TestTimingOrProcess;

final class OtherProcess
{
    public static function fromShellCommandline(string $command): self
    {
        return new self();
    }

    /** @param list<string> $command */
    public static function start(array $command): self
    {
        return new self();
    }
}
