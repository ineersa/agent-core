<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Castor;

use Ineersa\Tools\PHPStan\Rules\NoDroppedPhpReasonRule;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;

/**
 * Forbidden: each covered call behind `@`, a reason read only in a nested or
 * outer function, and a path that is not always under /proc. Allowed: a function
 * that calls error_get_last(), /proc paths (literal, concatenated, interpolated
 * or through a local variable), cleanup calls, unsilenced calls, methods of the
 * same name, and files outside the configured source directories.
 *
 * @extends RuleTestCase<NoDroppedPhpReasonRule>
 */
final class NoDroppedPhpReasonRuleTest extends RuleTestCase
{
    private const string FIXTURES = __DIR__.'/../Fixtures/PHPStan/DroppedPhpReason';

    public function testReportsSilencedCallsThatDropTheReason(): void
    {
        $this->analyse([self::FIXTURES.'/Source/DroppedPhpReasonFixture.php'], [
            [$this->message('file_get_contents'), 12],
            [$this->message('file_put_contents'), 13],
            [$this->message('fopen'), 14],
            [$this->message('mkdir'), 15],
            [$this->message('rename'), 16],
            [$this->message('copy'), 17],
            [$this->message('scandir'), 18],
            [$this->message('fwrite'), 19],
            [$this->message('mkdir'), 24], // reason read only inside a closure
            [$this->message('mkdir'), 34], // reason read only outside the closure
            [$this->message('file_get_contents'), 40], // arrow function
            [$this->message('file_get_contents'), 49], // /proc in one branch only
            [$this->message('file_get_contents'), 50], // /processes
            [$this->message('file_get_contents'), 51], // /proc later in the path
        ]);
    }

    public function testSkipsFilesOutsideSourceDirectories(): void
    {
        $this->analyse([self::FIXTURES.'/OutsideSourceFixture.php'], []);
    }

    protected function getRule(): Rule
    {
        return new NoDroppedPhpReasonRule([(string) realpath(self::FIXTURES.'/Source')]);
    }

    private function message(string $function): string
    {
        return \sprintf('Silenced %s() drops PHP\'s reason for a failure; use Symfony Filesystem, or call error_clear_last() before it and report error_get_last().', $function);
    }
}
