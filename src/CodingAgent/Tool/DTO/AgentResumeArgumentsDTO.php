<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tool\DTO;

use Ineersa\CodingAgent\Agent\Artifact\AgentIdFactory;
use Symfony\AI\Platform\Contract\JsonSchema\Attribute\Schema;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class AgentResumeArgumentsDTO
{
    public function __construct(
        #[Schema(description: AgentIdFactory::SCHEMA_DESCRIPTION)]
        #[Assert\NotBlank]
        #[Assert\Regex(pattern: AgentIdFactory::PATTERN, message: AgentIdFactory::INVALID_MESSAGE, htmlPattern: AgentIdFactory::SCHEMA_PATTERN)]
        public string $agent_id,
        #[Schema(description: 'Follow-up task.')]
        #[Assert\NotBlank(normalizer: 'trim')]
        public string $task,
        #[Schema(description: 'Default false; true returns on acceptance and the result arrives on completion.')]
        public bool $backgrounded = false,
    ) {
    }
}
