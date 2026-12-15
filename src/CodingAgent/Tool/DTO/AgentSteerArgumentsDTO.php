<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tool\DTO;

use Ineersa\CodingAgent\Agent\Artifact\AgentIdFactory;
use Symfony\AI\Platform\Contract\JsonSchema\Attribute\Schema;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class AgentSteerArgumentsDTO
{
    public function __construct(
        #[Schema(description: 'Nonblank UTF-8 text, at most 8192 bytes.', minLength: 1, maxLength: 8192)]
        #[Assert\NotBlank(normalizer: 'trim')]
        #[Assert\Length(max: 8192, countUnit: Assert\Length::COUNT_BYTES)]
        #[Assert\Charset('UTF-8')]
        public string $text,
        #[Schema(description: AgentIdFactory::SCHEMA_DESCRIPTION)]
        #[Assert\NotBlank]
        #[Assert\Regex(pattern: AgentIdFactory::PATTERN, message: AgentIdFactory::INVALID_MESSAGE, htmlPattern: AgentIdFactory::SCHEMA_PATTERN)]
        public string $agent_id,
    ) {
    }
}
