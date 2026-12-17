<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Application\BackgroundCompletion\DTO;

use Ineersa\CodingAgent\Application\BackgroundCompletion\BackgroundCompletionDispositionEnum;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class BackgroundCompletionReceiptDTO
{
    // Native PHP rejects unknown fields on readonly objects. Previously queued
    // Bash and child notifications require these null-only wire fields.
    public null $deferredId;
    public null $invocation;

    /** @param array<string, mixed> $origin Host-recorded producer identities, retained with the first admission. */
    public function __construct(
        #[Assert\NotBlank] public string $identity,
        #[Assert\NotBlank] public string $sourceRunId,
        #[Assert\NotBlank] public string $acceptedDestinationRunId,
        #[Assert\NotBlank] public string $destinationRunId,
        #[Assert\NotBlank] public string $rootRunId,
        public string $text,
        public string $forwardedText,
        public BackgroundCompletionDispositionEnum $disposition,
        public array $origin = [],
    ) {
        $this->deferredId = null;
        $this->invocation = null;
    }
}
