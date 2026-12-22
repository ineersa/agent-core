<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Application\Message\DTO;

use Symfony\Component\Validator\Constraints as Assert;

/** The cancelled parent run no longer waits for this invocation. Written with the parent's own commit. */
final readonly class ClaimParentCancellationDTO
{
    public function __construct(
        #[Assert\NotBlank]
        public string $lifecycleId,
    ) {
    }
}
