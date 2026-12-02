<?php

declare(strict_types=1);

namespace Ineersa\Hatfield\ExtensionApi\Session;

use Ineersa\Hatfield\ExtensionApi\Session\DTO\BackgroundSnapshotDTO;
use Ineersa\Hatfield\ExtensionApi\Session\DTO\SessionContextUsageDTO;
use Ineersa\Hatfield\ExtensionApi\Session\DTO\SessionMessageDTO;
use Ineersa\Hatfield\ExtensionApi\Session\Exception\SessionInputUnavailableException;

/**
 * Session selected in the interactive process.
 *
 * Other processes have no selected session. Reads are synchronous; call them
 * from listeners or commands, not in a tight loop.
 */
interface SessionContextInterface
{
    /** Selected session ID, or an empty string when none is selected. */
    public function getSessionId(): string;

    /** Canonical picker title of the selected session, or null when unavailable. */
    public function getSessionDisplayTitle(): ?string;

    /** Absolute path to the selected session's canonical events.jsonl, or null when no session is selected. */
    public function getSessionEventsPath(): ?string;

    /** Reads background agents, scripts and schedules of the selected session. */
    public function getBackgroundSnapshot(): BackgroundSnapshotDTO;

    /** Reads the selected session's model and latest context usage; null when no session is selected. */
    public function getContextUsage(): ?SessionContextUsageDTO;

    /**
     * Delivers an automatic user-role message to the selected session as a
     * follow-up, like typed input: an idle or cancelled session starts a turn,
     * an active one receives it at its next safe boundary.
     *
     * The model receives only the text; it is not human input and confers no
     * authority. The transcript shows it as an automatic message under the label.
     *
     * Fails validation when source, label, text or a given preview is blank.
     *
     * @throws SessionInputUnavailableException when no session is selected, its agent run has not started, or a cancellation is in progress
     */
    public function sendMessage(SessionMessageDTO $message): void;
}
