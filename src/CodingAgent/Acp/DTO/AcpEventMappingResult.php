<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Acp\DTO;

use Ineersa\AcpSdk\Schema\Error;
use Ineersa\AcpSdk\Schema\SessionUpdate;
use Ineersa\AcpSdk\Schema\StopReason;

/**
 * What one runtime event contributes to an ACP session.
 */
final readonly class AcpEventMappingResult
{
    /**
     * @param list<SessionUpdate> $updates    Sent to the client before the turn outcome is applied
     * @param StopReason|null     $stopReason Set when the event ends the prompt turn normally
     * @param Error|null          $failure    Set when the event fails the prompt turn and the session
     */
    public function __construct(
        public array $updates = [],
        public ?StopReason $stopReason = null,
        public ?Error $failure = null,
    ) {
    }
}
