<?php

declare(strict_types=1);

namespace Ineersa\Hatfield\ExtensionApi\Session\Event;

/** The main run, or the child named by $childRunId, waits for a question answer or an approval. */
final readonly class InputRequestedEvent
{
    /**
     * @param array<string, mixed>|null                            $arguments
     * @param list<array{label: string, description: string}>|null $options
     */
    public function __construct(
        public string $sessionId,
        public int $sequence,
        public string $requestId,
        public InputRequestTypeEnum $type,
        public ?string $childRunId = null,
        public ?string $toolName = null,
        public ?array $arguments = null,
        public ?string $question = null,
        public ?array $options = null,
    ) {
    }
}
