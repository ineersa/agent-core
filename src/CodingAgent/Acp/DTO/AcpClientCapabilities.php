<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Acp\DTO;

use Ineersa\AcpSdk\Schema\ClientCapabilities;
use Ineersa\AcpSdk\Schema\ClientSessionCapabilities;
use Ineersa\AcpSdk\Schema\ElicitationCapabilities;
use Ineersa\AcpSdk\Schema\ElicitationFormCapabilities;
use Ineersa\AcpSdk\Schema\NoticeCapabilities;

/**
 * What the ACP client said it can show, as the sessions of its connection need it.
 */
final readonly class AcpClientCapabilities
{
    public function __construct(
        /** Whether the client shows the form an ask_human question is asked as. */
        public bool $formElicitation = false,
        /** Whether the client shows a notice; one it cannot show is the text of the agent instead. */
        public bool $notices = false,
    ) {
    }

    public static function fromClientCapabilities(?ClientCapabilities $client): self
    {
        // What a member holds decides, not whether it is null: the SDK keeps a null the client wrote apart from an
        // omitted member, and neither is a capability.
        $elicitation = $client?->elicitation;
        $session = $client?->session;

        return new self(
            formElicitation: $elicitation instanceof ElicitationCapabilities && $elicitation->form instanceof ElicitationFormCapabilities,
            notices: $session instanceof ClientSessionCapabilities && $session->notices instanceof NoticeCapabilities,
        );
    }
}
