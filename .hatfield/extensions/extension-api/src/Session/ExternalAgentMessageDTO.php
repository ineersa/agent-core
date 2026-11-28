<?php

declare(strict_types=1);

namespace Ineersa\Hatfield\ExtensionApi\Session;

/** An external agent message for the owning session, never human input or authorization. */
final readonly class ExternalAgentMessageDTO
{
    public function __construct(
        public string $runId,
        public string $source,
        public string $from,
        public string $messageId,
        public string $text,
        public ?string $replyTo = null,
        public bool $notice = false,
    ) {
    }
}
