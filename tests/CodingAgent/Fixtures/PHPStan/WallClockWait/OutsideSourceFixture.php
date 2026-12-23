<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Fixtures\PHPStan\WallClockWait;

final class OutsideSourceFixture
{
    public function now(): float
    {
        return microtime(true);
    }
}
