<?php

declare(strict_types=1);

namespace Ineersa\Tui\Listener;

use Ineersa\Tui\Completion\CompletionState;
use Ineersa\Tui\Completion\CompletionSuggestion;
use Ineersa\Tui\Picker\PickerListLabelFormatter;
use Ineersa\Tui\Screen\ChatScreen;
use Ineersa\Tui\Theme\DefaultTheme;
use Ineersa\Tui\Theme\ThemeColorEnum;
use Ineersa\Tui\Widget\SelectListKeybindings;
use Symfony\Component\Tui\Event\SelectionChangeEvent;
use Symfony\Component\Tui\Terminal\TerminalInterface;
use Symfony\Component\Tui\Widget\ContainerWidget;
use Symfony\Component\Tui\Widget\SelectListWidget;
use Symfony\Component\Tui\Widget\TextWidget;

/**
 * Transient completion menu overlay rendered below the editor.
 *
 * Owns the {@see SelectListWidget} and {@see ContainerWidget} lifecycle:
 * open (build + mount), close (remove).
 *
 * The SelectListWidget is intentionally NOT focused; the editor keeps
 * focus so printable typing flows into the editor while the completion
 * menu stays visible. Navigation is driven by {@see CompletionListener}
 * forwarding raw Up/Down into {@see SelectListWidget::handleInput()} so
 * the native widget owns wrapping, visible-window scrolling, and
 * {@see SelectionChangeEvent} dispatch. Accept / cancel remain listener-owned.
 * Only the shared max-visible policy ({@see SelectListKeybindings::MAX_VISIBLE})
 * is reused here; the standard keybindings are deliberately NOT applied
 * because the widget's bindings are never consulted (unfocused, raw
 * Up/Down forwarding only) and passing them would be dead surface.
 *
 * Selected-row highlighting uses the app theme accent colour. On selection
 * change the labels are rebuilt so the accent follows the native selection.
 *
 * Uses {@see ChatScreen::insertOverlayAfterEditor()} so the menu renders
 * below the prompt instead of overlaying it.
 */
final class CompletionMenu
{
    private ?ContainerWidget $container = null;
    private ?SelectListWidget $listWidget = null;

    public function __construct(
        private readonly DefaultTheme $theme,
    ) {
    }

    /**
     * Build and mount the completion menu overlay.
     *
     * Safe to call when already open — the previous overlay is torn down
     * first so callers don't need to track close-before-open manually.
     */
    public function open(ChatScreen $screen, CompletionState $state, TerminalInterface $terminal): void
    {
        if (null !== $this->container) {
            $this->close($screen);
        }

        $this->container = new ContainerWidget();

        $header = new TextWidget(
            text: $this->theme->muted(
                'Completions — arrows move, Tab inserts, Enter accepts+submits, Esc closes',
            ),
            truncate: true,
        );
        $this->container->add($header);

        $this->listWidget = new SelectListWidget(
            items: self::buildItems($state->getSuggestions(), $this->theme, 0, $terminal->getColumns()),
            maxVisible: SelectListKeybindings::MAX_VISIBLE,
        );
        $this->listWidget->setSelectedIndex(0);
        $this->listWidget->onSelectionChange(
            function (SelectionChangeEvent $event) use ($state, $terminal): void {
                $selectedIndex = (int) $event->getValue();
                $items = self::buildItems($state->getSuggestions(), $this->theme, $selectedIndex, $terminal->getColumns());
                // setItems() resets selection to index 0; setSelectedIndex() restores it.
                // Neither dispatches SelectionChangeEvent (only handleInput() does), so no
                // re-entry guard is needed here.
                $this->listWidget->setItems($items);
                $this->listWidget->setSelectedIndex($selectedIndex);
            },
        );
        $this->container->add($this->listWidget);

        $screen->insertOverlayAfterEditor($this->container);
    }

    /**
     * Forward raw input to the unfocused SelectListWidget (Up/Down navigation).
     */
    public function handleNavigationInput(string $data): void
    {
        $this->listWidget?->handleInput($data);
    }

    /**
     * Selected SelectListWidget item value (suggestion index as string), or null.
     */
    public function selectedValue(): ?string
    {
        $item = $this->listWidget?->getSelectedItem();

        return \is_array($item) && isset($item['value']) && \is_string($item['value'])
            ? $item['value']
            : null;
    }

    /**
     * Remove the overlay from the screen and reset internal state.
     *
     * Idempotent — safe to call any number of times.
     */
    public function close(ChatScreen $screen): void
    {
        if (null !== $this->container) {
            $screen->removeOverlay($this->container);
        }
        $this->container = null;
        $this->listWidget = null;
    }

    /**
     * @param list<CompletionSuggestion> $suggestions
     *
     * @return list<array{value: string, label: string, description?: string}>
     */
    private static function buildItems(
        array $suggestions,
        DefaultTheme $theme,
        int $selectedIndex,
        int $columns,
    ): array {
        $items = [];
        foreach ($suggestions as $i => $s) {
            $label = $i === $selectedIndex
                ? $theme->color(ThemeColorEnum::Accent, $s->display)
                : $s->display;

            $description = '' !== $s->description
                ? $theme->muted($s->description)
                : '';

            $item = [
                'value' => (string) $i,
                'label' => $label,
            ];

            if ('' !== $description) {
                $item['description'] = $description;
            }

            $items[] = PickerListLabelFormatter::formatItems([$item], $columns, $s->truncateFromStart)[0];
        }

        return $items;
    }
}
