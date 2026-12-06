<?php

declare(strict_types=1);

namespace Ineersa\Tui\Listener;

use Ineersa\Tui\Layout\InputPriority;
use Ineersa\Tui\Runtime\TuiRuntimeContext;
use Ineersa\Tui\Runtime\TuiSessionState;
use Ineersa\Tui\Transcript\TranscriptDisplayState;
use Symfony\Component\Tui\Event\InputEvent;

/**
 * Toggles session-local transcript previews (Ctrl+O) and compact grouping (Ctrl+G).
 *
 * Only mutates {@see TranscriptDisplayState}
 * on {@see TuiSessionState}. Does not touch Hatfield settings,
 * session metadata, runtime commands, or canonical events.
 *
 * Registered at priority {@see InputPriority::PREVIEW_EXPANSION}: Ctrl+C/D handling and completion-overlay cleanup
 * keep their higher-priority slots, while both toggles are consumed before lower-priority
 * model/completion/editor input routing can treat it as normal editor input.
 */
final class PreviewExpansionInputListener implements TuiListenerRegistrar
{
    public function register(TuiRuntimeContext $context): void
    {
        $state = $context->state;
        $screen = $context->screen;
        $tui = $context->tui;

        $context->tui->addListener(
            static function (InputEvent $event) use ($state, $screen, $tui): void {
                $keys = $screen->editorWidget()->getKeybindings();
                $display = $state->transcriptDisplayState;
                if ($keys->matches($event->getData(), 'toggle_preview_expansion')) {
                    $display->previewableBlocksExpanded = !$display->previewableBlocksExpanded;
                } elseif ($keys->matches($event->getData(), 'toggle_compact_transcript')) {
                    $display->compactGroups = !$display->compactGroups;
                } else {
                    return;
                }
                $event->stopPropagation();

                // Re-push the visible transcript so TranscriptMountedWidget reconciles
                // with the updated presentation revision. While live view owns the screen, the child
                // transcript must be re-pushed instead of the parent's.
                $screen->setTranscriptBlocks(
                    $state->subagentLiveView->active
                        ? $state->subagentLiveView->childTranscript()
                        : $state->transcript,
                );

                // Reconciliation updates every widget, but an overflowing frame
                // that shrinks uses ScreenWriter's viewport-only redraw and keeps
                // old expanded rows in terminal scrollback. Repaint the complete
                // frame through the native API for this global layout change.
                $tui->requestRender(force: true);
            },
            priority: InputPriority::PREVIEW_EXPANSION,
        );
    }
}
