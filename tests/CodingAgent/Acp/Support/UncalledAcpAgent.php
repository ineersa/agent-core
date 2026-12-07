<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Acp\Support;

use Amp\Cancellation;
use Ineersa\AcpSdk\Agent\Agent;
use Ineersa\AcpSdk\Schema\CancelNotification;
use Ineersa\AcpSdk\Schema\InitializeRequest;
use Ineersa\AcpSdk\Schema\InitializeResponse;
use Ineersa\AcpSdk\Schema\NewSessionRequest;
use Ineersa\AcpSdk\Schema\NewSessionResponse;
use Ineersa\AcpSdk\Schema\PromptRequest;
use Ineersa\AcpSdk\Schema\PromptResponse;

/**
 * The agent of a connection whose sessions a test drives directly: no client request reaches it, so
 * every method fails the test that did.
 */
final class UncalledAcpAgent extends Agent
{
    public function initialize(InitializeRequest $request): InitializeResponse
    {
        throw self::neverCalled();
    }

    public function newSession(NewSessionRequest $request, Cancellation $cancellation): NewSessionResponse
    {
        throw self::neverCalled();
    }

    public function prompt(PromptRequest $request, Cancellation $cancellation): PromptResponse
    {
        throw self::neverCalled();
    }

    public function cancel(CancelNotification $notification): void
    {
        throw self::neverCalled();
    }

    private static function neverCalled(): \LogicException
    {
        return new \LogicException('No client request reaches the agent of this connection.');
    }
}
