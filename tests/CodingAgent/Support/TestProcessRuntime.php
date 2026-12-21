<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Support;

use Ineersa\CodingAgent\Runtime\Process\AppExecutableLocator;
use Ineersa\CodingAgent\Runtime\Process\RuntimeProcessConfig;

final class TestProcessRuntime
{
    /** Runs this checkout's bin/console whatever HATFIELD_BINARY_PATH the test lane sets. */
    public static function source(): RuntimeProcessConfig
    {
        $root = \dirname(__DIR__, 3);

        return new RuntimeProcessConfig(new class($root.'/bin/console') implements AppExecutableLocator {
            public function __construct(private readonly string $console)
            {
            }

            public function command(): array
            {
                return [\PHP_BINARY, $this->console];
            }

            public function path(): string
            {
                return $this->console;
            }
        }, $root);
    }
}
