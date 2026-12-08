<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Compaction;

use Ineersa\AgentCore\Contract\Compaction\CompactionPrepareResult;
use Ineersa\AgentCore\Contract\Compaction\CompactionServiceInterface;
use Ineersa\AgentCore\Contract\Compaction\CompactResult;
use Ineersa\CodingAgent\Config\AppConfig;

/**
 * CodingAgent adapter that implements the AgentCore compaction contract.
 *
 * Delegates preparation and message assembly to {@see SessionCompactor}.
 */
final readonly class CompactionService implements CompactionServiceInterface
{
    public function __construct(
        private SessionCompactor $sessionCompactor,
        private AppConfig $appConfig,
    ) {
    }

    public function prepare(array $messages): CompactionPrepareResult
    {
        return $this->sessionCompactor->prepare($messages, $this->appConfig->compaction);
    }

    public function buildSummarizationMessages(
        CompactionPrepareResult $result,
        ?string $customInstructions,
    ): array {
        return $this->sessionCompactor->buildSummarizationMessages($result, $customInstructions);
    }

    public function buildCompactedMessages(
        string $summaryText,
        CompactionPrepareResult $result,
    ): CompactResult {
        return $this->sessionCompactor->buildCompactedMessages($summaryText, $result);
    }
}
