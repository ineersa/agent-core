<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Application\Message\DTO;

use Ineersa\AgentCore\Domain\Message\AbstractAgentBusMessage;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class DeliverBackgroundCompletionDTO extends AbstractAgentBusMessage
{
    // Native PHP rejects unknown fields on readonly objects. Previously queued
    // Bash and child notifications require these null-only wire fields.
    public null $deferredId;
    public null $invocation;

    /** @param array<string, mixed> $origin Host-recorded producer identities, retained with the first admission. */
    public function __construct(
        string $runId,
        #[Assert\NotBlank, Assert\Length(max: 255)] public string $identity,
        public string $text,
        #[Assert\NotBlank(allowNull: true)] public ?string $sourceRunId = null,
        public array $origin = [],
        #[Assert\Positive] public ?int $processRecordId = null,
        public ?string $outputTail = null,
    ) {
        $this->deferredId = null;
        $this->invocation = null;
        parent::__construct($runId, 0, $identity, 1, $identity);
    }
}
