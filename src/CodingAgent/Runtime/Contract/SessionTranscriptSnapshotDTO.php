<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Runtime\Contract;

use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlock;

/** Display blocks for explicit history selection, not owner recovery. */
final readonly class SessionTranscriptSnapshotDTO
{
    /**
     * @param list<TranscriptBlock> $transcriptBlocks
     * @param int                   $latestInputTokens The tokens in context at the last model answer, as the footer shows them; 0 when unknown
     */
    public function __construct(
        public array $transcriptBlocks,
        public int $latestInputTokens = 0,
    ) {
    }
}
