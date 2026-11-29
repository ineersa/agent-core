<?php

declare(strict_types=1);

namespace Ineersa\HatfieldExt\Hatfield360\DTO;

final readonly class MailFrameDTO
{
    /** @param list<array<string, mixed>>|null $agents
     * @param array{id: string, from: string, text: string, replyTo: ?string, sentAt: int|float}|null $message
     */
    public function __construct(
        public string $type,
        public ?bool $ok = null,
        public ?string $name = null,
        public ?string $error = null,
        public ?int $id = null,
        public ?array $agents = null,
        public ?string $messageId = null,
        public ?bool $delivered = null,
        public ?array $message = null,
    ) {
    }
}
