<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Runtime\Projection;

use Ineersa\CodingAgent\Runtime\Projection\ActivityTimeFormatter;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

final class ActivityTimeFormatterTest extends TestCase
{
    use ClockSensitiveTrait;

    public function testLocalTimeUsesTheHostCalendarEvenWhenPhpUsesAnotherZone(): void
    {
        $zone = \IntlTimeZone::createDefault()->toDateTimeZone();
        $local = new \DateTimeImmutable('2026-01-02 00:00:05', $zone);
        $other = '00:00:05' === $local->setTimezone(new \DateTimeZone('UTC'))->format('H:i:s') ? 'America/Toronto' : 'UTC';
        $original = date_default_timezone_get();
        try {
            date_default_timezone_set($other);
            self::mockTime($local->setTimezone(new \DateTimeZone($other)));
            $this->assertSame('00:00:05', ActivityTimeFormatter::local($local->getTimestamp()));
            $this->assertSame('2026-01-01 23:59:55', ActivityTimeFormatter::local($local->getTimestamp() - 10));
            $this->assertSame($other, date_default_timezone_get());
        } finally {
            date_default_timezone_set($original);
        }
    }
}
