<?php

declare(strict_types=1);

namespace Ineersa\AgentCore\Domain\Run;

use Ineersa\AgentCore\Domain\Message\AgentMessage;

final readonly class StartRunInput
{
    /**
     * @param list<AgentMessage> $messages
     */
    public function __construct(
        public array $messages = [],
        public ?string $runId = null,
        public ?RunMetadata $metadata = null,
    ) {
    }
}
