<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Acp;

use Ineersa\AcpSdk\Schema\ClientCapabilities;
use Ineersa\AcpSdk\Schema\ClientSessionCapabilities;
use Ineersa\AcpSdk\Schema\ElicitationCapabilities;
use Ineersa\AcpSdk\Schema\ElicitationFormCapabilities;
use Ineersa\AcpSdk\Schema\NoticeCapabilities;
use Ineersa\CodingAgent\Acp\DTO\AcpClientCapabilities;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AcpClientCapabilitiesTest extends TestCase
{
    #[DataProvider('clients')]
    public function testAClientCanShowOnlyWhatItAdvertised(?ClientCapabilities $client, bool $forms, bool $notices): void
    {
        $capabilities = AcpClientCapabilities::fromClientCapabilities($client);

        $this->assertSame($forms, $capabilities->formElicitation);
        $this->assertSame($notices, $capabilities->notices);
    }

    /** @return iterable<string, array{ClientCapabilities|null, bool, bool}> */
    public static function clients(): iterable
    {
        $forms = new ElicitationCapabilities(form: new ElicitationFormCapabilities());
        $sessionNotices = new ClientSessionCapabilities(notices: new NoticeCapabilities());

        yield 'no capabilities at all' => [null, false, false];
        yield 'nothing of either' => [new ClientCapabilities(), false, false];
        yield 'forms only' => [new ClientCapabilities(elicitation: $forms), true, false];
        yield 'notices only' => [new ClientCapabilities(session: $sessionNotices), false, true];
        yield 'both' => [new ClientCapabilities(session: $sessionNotices, elicitation: $forms), true, true];
        yield 'elicitation without forms' => [new ClientCapabilities(elicitation: new ElicitationCapabilities()), false, false];
        yield 'session capabilities without notices' => [new ClientCapabilities(session: new ClientSessionCapabilities()), false, false];
    }

    #[DataProvider('writtenClients')]
    public function testACapabilityTheClientWroteAsNullIsAsAnOmittedOne(array $wire, bool $forms, bool $notices): void
    {
        // Through the SDK's reader, as the agent reads what the client sent at initialize. It keeps a null the
        // client wrote apart from an omitted member; neither is a capability.
        $capabilities = AcpClientCapabilities::fromClientCapabilities(ClientCapabilities::fromArray($wire));

        $this->assertSame($forms, $capabilities->formElicitation);
        $this->assertSame($notices, $capabilities->notices);
    }

    /** @return iterable<string, array{array<string, mixed>, bool, bool}> */
    public static function writtenClients(): iterable
    {
        yield 'nothing written' => [[], false, false];
        yield 'elicitation written as null' => [['elicitation' => null], false, false];
        yield 'form written as null' => [['elicitation' => ['form' => null]], false, false];
        yield 'session written as null' => [['session' => null], false, false];
        yield 'notices written as null' => [['session' => ['notices' => null]], false, false];
        // What a client that can show them sends: an empty object for each.
        yield 'forms' => [['elicitation' => ['form' => []]], true, false];
        yield 'notices' => [['session' => ['notices' => []]], false, true];
    }
}
