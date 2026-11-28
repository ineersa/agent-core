<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Session\Goal\DTO;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class PauseStalledGoalDTO
{
    public function __construct(
        #[Assert\Regex('/^[0-9]+$/')]
        public string $runId,
        #[Assert\NotBlank]
        public string $objective,
        #[Assert\PositiveOrZero]
        public int $completionOrdinal,
    ) {
    }
}
