<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Session\LlmInput\DTO;

use Ineersa\AgentCore\Application\Replay\DTO\ReplayCursorDTO;

/**
 * Replay of one archive up to a verified start record: `endOffset` is that
 * record's exclusive end, `lastRecordOffset` its first byte and `startSeq`
 * its sequence.
 * `estimatedBytes` is the digest byte count of the replayed messages.
 */
final readonly class LlmInputReplayCacheEntryDTO
{
    public function __construct(
        public int $device,
        public int $inode,
        public int $endOffset,
        public int $lastRecordOffset,
        public int $startSeq,
        public ReplayCursorDTO $cursor,
        public int $estimatedBytes,
    ) {
    }
}
