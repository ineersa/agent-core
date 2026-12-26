<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Extension\Support;

use Ineersa\CodingAgent\Extension\ExtensionInstallationLocks;
use Ineersa\Hatfield\ExtensionApi\ExtensionApiInterface;
use Ineersa\Hatfield\ExtensionApi\HatfieldExtensionInterface;

final class ThrowingExtension implements HatfieldExtensionInterface
{
    /** Names the pipe that receives the PID of each process after it has loaded its extensions. */
    public const string LOADED_FIFO = 'HATFIELD_TEST_EXTENSION_LOADED_FIFO';

    public function register(ExtensionApiInterface $api): void
    {
        // Every process loads more classes once its extensions are loaded. The first one requested outside the
        // locked operation comes after the release, also in a process that never runs an event loop.
        spl_autoload_register(static function (): void {
            static $reported = false;
            if (!$reported && !\in_array(ExtensionInstallationLocks::class, array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'class'), true)) {
                $reported = true;
                $fifo = getenv(self::LOADED_FIFO);
                if (false !== $fifo && '' !== $fifo) {
                    file_put_contents($fifo, getmypid()."\n");
                }
            }
        }, prepend: true);
        throw new \RuntimeException('Fixture extension failed to register');
    }
}
