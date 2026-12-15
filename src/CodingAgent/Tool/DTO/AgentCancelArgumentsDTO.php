<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tool\DTO;

use Ineersa\CodingAgent\Agent\Artifact\AgentIdFactory;
use Symfony\AI\Platform\Contract\JsonSchema\Attribute\Schema;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class AgentCancelArgumentsDTO
{
    public function __construct(
        #[Schema(description: AgentIdFactory::SCHEMA_DESCRIPTION)]
        #[Assert\NotBlank]
        #[Assert\Regex(pattern: AgentIdFactory::PATTERN, message: AgentIdFactory::INVALID_MESSAGE, htmlPattern: AgentIdFactory::SCHEMA_PATTERN)]
        public string $agent_id,
    ) {
    }
}
