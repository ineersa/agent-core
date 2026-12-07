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
}
