<?php

declare(strict_types=1);

namespace Ineersa\Tui\Transcript;

/**
 * Live/session-only mutable display state for the transcript.
 *
 * Initialized from TuiTranscriptConfig at TUI startup. Changes
 * (Ctrl+O for previews, Ctrl+G for compact grouping) affect this state only
 * and are NOT persisted to Hatfield settings or session metadata.
 *
 * Thinking visibility is not session-mutable; the renderer reads
 * the immutable transcript thinking setting directly.
 */
final class TranscriptDisplayState
{
    /**
     * @param bool $previewableBlocksExpanded Whether previewable blocks (tool results, diffs)
     *                                        are currently expanded in the transcript.
     *                                        Toggled by Ctrl+O; initialized from config.
     * @param bool $compactGroups             Whether tool activity is grouped; toggled by Ctrl+G.
     */
    public function __construct(
        public bool $previewableBlocksExpanded = false,
        public bool $compactGroups = false,
    ) {
    }
}
