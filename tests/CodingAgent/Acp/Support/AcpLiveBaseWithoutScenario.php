<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Acp\Support;

use Ineersa\AcpSdk\Schema\PromptResponse;
use PHPUnit\Framework\AssertionFailedError;

/**
 * The live base reached without a scenario, for the tests of what it reads and of what it reports when an assertion
 * fails. Its helpers are for the scenarios, which run under `castor test:acp-live` only; this class is never a test.
 */
final class AcpLiveBaseWithoutScenario extends AcpLiveTestCase
{
    public static function forgetTheTurnEnds(): void
    {
        self::$turnEnds = [];
    }

    public static function howTheTurnEnded(PromptResponse $response): string
    {
        return self::stopReason($response);
    }

    public function reportOf(?AcpTestClient $client): string
    {
        return $this->whatTheAgentReported($client);
    }

    public function failureWithReport(AssertionFailedError $failure, AcpTestClient $client): AssertionFailedError
    {
        return $this->withWhatTheAgentReported($failure, $client);
    }

    public static function callOf(array $request, string $tool, array $named): ?array
    {
        return self::callMade($request, $tool, $named);
    }
}
