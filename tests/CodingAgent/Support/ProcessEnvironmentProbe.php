<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Support;

/**
 * The processes an environment variable identifies. A server a test asked for is told from every other by a token
 * nothing else in the test run carries, which is why the test process itself must not have it in its environment.
 */
final class ProcessEnvironmentProbe
{
    /**
     * @return list<int> The pids whose environment holds NAME=value
     */
    public static function pidsCarrying(string $name, string $value): array
    {
        $needle = '/(?:^|\x00)'.preg_quote($name, '/').'='.preg_quote($value, '/').'/';
        $pids = [];
        foreach (glob('/proc/[0-9]*') ?: [] as $process) {
            $environ = @file_get_contents($process.'/environ');
            if (false !== $environ && 1 === preg_match($needle, $environ)) {
                $pids[] = (int) basename($process);
            }
        }

        return $pids;
    }
}
