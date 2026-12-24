<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Extension\Support;

use Ineersa\Hatfield\ExtensionApi\ExtensionApiInterface;
use Ineersa\Hatfield\ExtensionApi\HatfieldExtensionInterface;

final class ThrowingExtension implements HatfieldExtensionInterface
{
    /** Names the pipe that receives the PID of each process that loads this extension. */
    public const string LOADING_FIFO = 'HATFIELD_TEST_EXTENSION_LOADING_FIFO';

    public function register(ExtensionApiInterface $api): void
    {
        file_put_contents((string) getenv(self::LOADING_FIFO), getmypid()."\n");
        throw new \RuntimeException('Fixture extension failed to register');
    }
}
