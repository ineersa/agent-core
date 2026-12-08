<?php

declare(strict_types=1);

namespace Ineersa\AgentCore\Domain\Tool\DTO;

use Symfony\Component\Validator\Constraints as Assert;

/** Worker-local resolved invocation input. Never serialized into execution envelopes. */
final readonly class ToolLaunchContextDTO
{
    public const string KIND_SUBAGENT = 'subagent';

    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Choice(choices: [self::KIND_SUBAGENT])]
        public string $kind,
        #[Assert\NotBlank]
        public string $producingRunId,
        #[Assert\GreaterThanOrEqual(0)]
        public int $producingTurnNo,
        #[Assert\NotBlank]
        public string $producingModel,
        public string $agentsContext = '',
    ) {
    }

    public function isSubagent(): bool
    {
        return self::KIND_SUBAGENT === $this->kind;
    }
}
