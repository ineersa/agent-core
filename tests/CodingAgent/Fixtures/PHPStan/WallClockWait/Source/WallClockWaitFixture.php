<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Fixtures\PHPStan\WallClockWait\Source;

final class WallClockWaitFixture
{
    public function forbidden(): void
    {
        $deadline = microtime(true) + 5.0;
        while (microtime(true) < $deadline) {
            break;
        }
    }

    public function allowed(): int
    {
        $this->microtime();

        return hrtime(true) + time();
    }

    private function microtime(): void
    {
    }
}
