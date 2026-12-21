<?php

declare(strict_types=1);

namespace Ineersa\HatfieldExt\Hatfield360\DTO;

final readonly class MailFrameDTO
{
    /** @param list<array<string, mixed>>|null $agents
     * @param array{id: string, from: string, text: string, replyTo: ?string, sentAt: int|float, to?: string, cc?: string}|null $message
     * @param list<array{name: string, provider: string, folder: string}>|null                                                  $closed
     * @param list<string>|null                                                                                                 $folders
     * @param list<array{session: string, provider: string, folder: string, title: ?string, lastActivity: string}>|null         $recent
     * @param array{view: string, content: string, nextCursor: ?string, totalLength: ?int, incomplete: bool}|null               $reading
     * @param array{model: ?string, reasoning: ?string}|null                                                                    $requested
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
        public bool|string|null $worker = null,
        public ?array $closed = null,
        public ?array $folders = null,
        public ?array $recent = null,
        public ?array $reading = null,
        public ?string $provider = null,
        public ?array $requested = null,
        public bool $requestedPresent = false,
    ) {
    }
}
