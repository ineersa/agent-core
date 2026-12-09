<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tool\DTO;

use Symfony\AI\Platform\Contract\JsonSchema\Attribute\Schema;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class AgentResumeArgumentsDTO
{
    public function __construct(
        #[Schema(description: 'Follow-up task.')]
        #[Assert\NotBlank(normalizer: 'trim')]
        public string $task,
        #[Assert\When(expression: 'this.agent_run_id === null', constraints: [new Assert\NotBlank()])]
        public ?string $artifact_id = null,
        public ?string $agent_run_id = null,
        #[Schema(description: 'Default false; true returns on acceptance and the result arrives on completion.')]
        public bool $backgrounded = false,
    ) {
    }
}
