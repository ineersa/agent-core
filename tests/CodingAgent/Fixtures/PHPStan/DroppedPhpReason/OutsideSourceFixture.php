<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Fixtures\PHPStan\DroppedPhpReason;

final class OutsideSourceFixture
{
    public function read(string $path): string|false
    {
        return @file_get_contents($path);
    }
}
