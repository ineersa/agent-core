<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Castor;

use Ineersa\Tools\PHPStan\Rules\NoWallClockWaitRule;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;

/**
 * Forbidden: microtime(), also fully qualified or in another case. Allowed:
 * hrtime(), time(), a method of the same name, and files outside the configured
 * source directory.
 *
 * @extends RuleTestCase<NoWallClockWaitRule>
 */
final class NoWallClockWaitRuleTest extends RuleTestCase
{
    private const string FIXTURES = __DIR__.'/../Fixtures/PHPStan/WallClockWait';
    private const string MESSAGE = 'microtime() follows system clock changes; use hrtime(true) for durations and deadlines.';

    public function testReportsOnlyMicrotimeInTheSourceDirectory(): void
    {
        $this->analyse([
            self::FIXTURES.'/Source/WallClockWaitFixture.php',
            self::FIXTURES.'/OutsideSourceFixture.php',
        ], [
            [self::MESSAGE, 11],
            [self::MESSAGE, 12],
        ]);
    }

    protected function getRule(): Rule
    {
        return new NoWallClockWaitRule((string) realpath(self::FIXTURES.'/Source'));
    }
}
