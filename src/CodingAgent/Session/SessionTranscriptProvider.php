<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Session;

use Ineersa\CodingAgent\Runtime\Contract\SessionTranscriptSnapshotDTO;
use Ineersa\CodingAgent\Session\Replay\SessionReplayCoordinator;

/** Indexed display-only history projection. Never reconstructs execution state. */
final readonly class SessionTranscriptProvider
{
    public function __construct(private SessionReplayCoordinator $coordinator)
    {
    }

    /**
     * @param int|null $positionTurnNo Turn to read the display at; null reads the current history
     * @param int|null $throughSeq     Last event to read, for a reader that gets the later ones live; null reads all
     */
    public function transcriptAtPosition(string $runId, ?int $positionTurnNo, ?int $throughSeq = null): SessionTranscriptSnapshotDTO
    {
        return new SessionTranscriptSnapshotDTO($this->coordinator->transcriptAtPosition($runId, $positionTurnNo, $throughSeq));
    }
}
