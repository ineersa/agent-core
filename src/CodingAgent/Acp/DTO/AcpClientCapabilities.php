<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Acp\DTO;

use Ineersa\AcpSdk\Schema\ClientCapabilities;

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
        return new self(
            formElicitation: null !== $client?->elicitation?->form,
            notices: null !== $client?->session?->notices,
        );
    }
}
