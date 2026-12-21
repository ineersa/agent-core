<?php

declare(strict_types=1);

namespace Ineersa\Tui\Picker;

use Ineersa\CodingAgent\Config\Ai\AiModelReference;
use Ineersa\CodingAgent\Config\ModelResolver;
use Ineersa\CodingAgent\Config\ModelSelectionService;
use Ineersa\Tui\Screen\ChatScreen;
use Ineersa\Tui\Theme\DefaultTheme;
use Ineersa\Tui\Theme\ThemeColorEnum;
use Ineersa\Tui\Widget\SelectListKeybindings;
use Psr\Log\LoggerInterface;
use Symfony\Component\Tui\Event\CancelEvent;
use Symfony\Component\Tui\Event\SelectEvent;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\SelectListWidget;
use Symfony\Component\Tui\Widget\TextWidget;

/**
 * Interactive favorites picker accessed via /model-favourites.
 *
 * Shows all available models with * markers for favorites.
 * Space toggles favorite on the selected row.
 * Enter closes the picker (no model change).
 * Escape cancels without changes.
 *
 * Only the favorite marker is shown — the current model marker
 * belongs in the main model picker, not here.
 */
final class FavoritePickerController
{
    private ?PickerOverlay $overlay = null;

    public function __construct(
        private readonly Tui $tui,
        private readonly ChatScreen $screen,
        private readonly ModelSelectionService $modelService,
        private readonly ModelResolver $modelResolver,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function open(): void
    {
        if ($this->overlay?->isOpen() ?? false) {
            return;
        }

        $tui = $this->tui;
        $screen = $this->screen;

        // ── Header — instructional line above the list (muted theme colour) ──
        $headerText = $screen->theme()->muted(
            'Favorite models — arrows move, Space toggles favorite, Enter saves, Esc cancels',
        );
        $header = new TextWidget(
            text: $headerText,
            truncate: true,
        );

        // Space toggles favorite; keep Ctrl+F unbound for this picker.
        $kb = SelectListKeybindings::withSpaceFavoriteToggle();

        $items = PickerListLabelFormatter::formatItems($this->buildItems(), $tui->getTerminal()->getColumns());

        $listWidget = new SelectListWidget(
            items: $items,
            maxVisible: SelectListKeybindings::MAX_VISIBLE,
            keybindings: $kb,
        );

        // ── Space toggles favorite ──
        $modelService = $this->modelService;
        $modelResolver = $this->modelResolver;
        $logger = $this->logger;

        $listWidget->onInput(static function (string $data) use (
            $modelService, $modelResolver, $listWidget, $screen, $logger, $tui,
        ): bool {
            // Space toggles favorite; match through the list's shared parser.
            if (!$listWidget->getKeybindings()->matches($data, 'toggle_favorite_space')) {
                return false;
            }

            $selected = $listWidget->getSelectedItem();
            if (null === $selected) {
                return true;
            }

            $ref = AiModelReference::tryParse($selected['value']);
            if (null === $ref) {
                return true;
            }

            try {
                $modelService->toggleFavorite($ref);
            } catch (\RuntimeException $e) {
                $logger->warning('Failed to toggle favorite from favorites picker', [
                    'exception' => $e,
                    'model' => $ref->toString(),
                ]);

                $screen->setStatus('error', 'Error: '.$e->getMessage());
                $screen->refresh();

                return true;
            }

            // Rebuild items with updated favorite markers
            $newItems = FavoritePickerController::buildFavoritesItems($modelService, $modelResolver, $screen->theme());
            $newItems = PickerListLabelFormatter::formatItems($newItems, $tui->getTerminal()->getColumns());
            $listWidget->setItems($newItems);

            // Restore selection
            $newSelIdx = ModelPickerController::findItemIndex($newItems, $ref->toString());
            if (null !== $newSelIdx) {
                $listWidget->setSelectedIndex($newSelIdx);
            }

            $screen->refresh();

            return true; // consumed
        });

        // ── Enter → close ──
        $controller = $this;

        $listWidget->onSelect(static function (SelectEvent $event) use ($controller): void {
            $controller->closePicker();
        });

        // ── Escape → close ──
        $listWidget->onCancel(static function (CancelEvent $event) use ($controller): void {
            $controller->closePicker();
        });

        // ── Mount via PickerOverlay ──
        $this->overlay = new PickerOverlay();
        $this->overlay->mount($tui, $screen, $listWidget, $header);
    }

    public function isOpen(): bool
    {
        return $this->overlay?->isOpen() ?? false;
    }

    /**
     * Close the picker overlay (no-op if already closed).
     */
    public function closePicker(): void
    {
        $this->overlay?->close();
        $this->overlay = null;
    }

    /**
     * Build items: all models, favorites marked with * (warning token).
     *
     * The current model is not shown here — this picker is only for
     * favorite toggles.  The main model picker owns the current-model
     * accent and ❯ marker.
     *
     * @return list<array{value: string, label: string}>
     */
    public static function buildFavoritesItems(ModelSelectionService $modelService, ModelResolver $modelResolver, DefaultTheme $theme): array
    {
        $all = $modelResolver->getAvailableModels();
        $favorites = $modelService->getFavoriteModels();
        $favSet = array_flip($favorites);

        $items = [];
        foreach ($all as $ref) {
            $refStr = $ref->toString();
            $isFav = isset($favSet[$refStr]);

            // Favourite marker coloured with Warning token so
            // favourited rows stand out from plain ones.
            $marker = $isFav
                ? $theme->color(ThemeColorEnum::Warning, '*')
                : ' ';

            $label = \sprintf(
                '%s %s',
                $marker,
                PickerListLabelFormatter::sanitizeTitle($refStr),
            );

            $items[] = [
                'value' => $refStr,
                'label' => $label,
            ];
        }

        return $items;
    }

    /**
     * Build items: all models, favorites marked with *.
     *
     * @return list<array{value: string, label: string}>
     */
    private function buildItems(): array
    {
        return self::buildFavoritesItems($this->modelService, $this->modelResolver, $this->screen->theme());
    }
}
