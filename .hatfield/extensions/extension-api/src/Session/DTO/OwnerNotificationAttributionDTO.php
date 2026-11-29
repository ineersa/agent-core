<?php

declare(strict_types=1);

namespace Ineersa\Hatfield\ExtensionApi\Session\DTO;

final readonly class OwnerNotificationAttributionDTO
{
    public function __construct(
        public string $source,
        public string $sender,
        public string $messageId,
        public ?string $replyTo = null,
        public bool $notice = false,
    ) {
    }
}
