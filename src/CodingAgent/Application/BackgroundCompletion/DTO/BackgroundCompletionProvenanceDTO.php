<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Application\BackgroundCompletion\DTO;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class BackgroundCompletionProvenanceDTO
{
    // Native PHP rejects unknown fields on readonly objects. Previously queued
    // Bash and child notifications require these null-only wire fields.
    public null $deferredId;

    public function __construct(
        #[Assert\NotBlank] public string $identity,
        #[Assert\NotBlank] public string $sourceRunId,
    ) {
        $this->deferredId = null;
    }
}
