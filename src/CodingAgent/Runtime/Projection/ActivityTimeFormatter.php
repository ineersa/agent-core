<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Runtime\Projection;

use Symfony\Component\Clock\Clock;

final class ActivityTimeFormatter
{
    public static function duration(int $ms, bool $live = false): string
    {
        $ms = max(0, $ms);
        $seconds = intdiv($ms, 1000);

        return match (true) {
            !$live && $ms < 1000 => $ms.'ms',
            $seconds < 60 => $seconds.'s',
            $seconds < 3600 => \sprintf('%dm%02ds', intdiv($seconds, 60), $seconds % 60),
            default => \sprintf('%dh%02dm%02ds', intdiv($seconds, 3600), intdiv($seconds, 60) % 60, $seconds % 60),
        };
    }

    public static function elapsed(int $start, ?int $end = null): string
    {
        return self::duration((($end ?? Clock::get()->now()->getTimestamp()) - $start) * 1000, live: true);
    }

    public static function local(int $timestamp): string
    {
        $today = Clock::get()->now()->format('Y-m-d');

        return date($today === date('Y-m-d', $timestamp) ? 'H:i:s' : 'Y-m-d H:i:s', $timestamp);
    }
}
