<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Acp\Support;

use Amp\Cancellation;
use Amp\NullCancellation;
use Ineersa\AcpSdk\Schema\PermissionOption;
use Ineersa\AcpSdk\Schema\PermissionOptionKind;
use Ineersa\AcpSdk\Schema\RequestPermissionOutcome\Cancelled;
use Ineersa\AcpSdk\Schema\RequestPermissionOutcome\Selected;
use Ineersa\AcpSdk\Schema\RequestPermissionRequest;
use Ineersa\AcpSdk\Schema\ToolCallUpdate;
use PHPUnit\Framework\TestCase;

/** How the client of the process tests answers a permission request, which a scenario relies on. */
final class AcpTestClientTest extends TestCase
{
    /** The script gives one answer per request; a request that finds the script used up is cancelled. */
    public function testAPermissionRequestTakesTheNextOptionOfTheScriptAndIsCancelledOnceTheScriptIsEmpty(): void
    {
        $client = new AcpTestClient();
        $client->permissionAnswers = ['✅ Allow', '❌ Deny'];

        $first = $client->requestPermission($this->permissionRequest('call-1'), $this->cancellation())->outcome;
        $second = $client->requestPermission($this->permissionRequest('call-2'), $this->cancellation())->outcome;
        $third = $client->requestPermission($this->permissionRequest('call-3'), $this->cancellation())->outcome;

        $this->assertInstanceOf(Selected::class, $first);
        $this->assertSame('✅ Allow', $first->optionId);
        $this->assertInstanceOf(Selected::class, $second);
        $this->assertSame('❌ Deny', $second->optionId);
        $this->assertInstanceOf(Cancelled::class, $third);
    }

    /**
     * A scenario that answers every approval of a turn one way gives that answer as a standing one, so that a model
     * which asks again after a refusal gets the same refusal and not a cancellation.
     */
    public function testAStandingAnswerIsGivenToEveryPermissionRequest(): void
    {
        $client = new AcpTestClient();
        $client->standingPermissionAnswer = '❌ Deny';

        foreach (['call-1', 'call-2', 'call-3'] as $callId) {
            $outcome = $client->requestPermission($this->permissionRequest($callId), $this->cancellation())->outcome;

            $this->assertInstanceOf(Selected::class, $outcome, "The request for {$callId} was not answered with the standing answer.");
            $this->assertSame('❌ Deny', $outcome->optionId);
        }
    }

    private function permissionRequest(string $toolCallId): RequestPermissionRequest
    {
        return new RequestPermissionRequest(
            sessionId: 'session-1',
            toolCall: new ToolCallUpdate(toolCallId: $toolCallId, title: 'bash: rm -f probe.txt'),
            options: [
                new PermissionOption('✅ Allow', 'Allow', PermissionOptionKind::AllowOnce),
                new PermissionOption('❌ Deny', 'Deny', PermissionOptionKind::RejectOnce),
            ],
        );
    }

    private function cancellation(): Cancellation
    {
        return new NullCancellation();
    }
}
