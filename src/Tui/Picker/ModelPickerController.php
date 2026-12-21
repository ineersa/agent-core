<?php

declare(strict_types=1);

namespace Ineersa\Tui\Picker;

use Ineersa\CodingAgent\Config\Ai\AiModelReference;
use Ineersa\CodingAgent\Config\AppConfig;
use Ineersa\CodingAgent\Config\ModelResolver;
use Ineersa\CodingAgent\Config\ModelSelectionService;
use Ineersa\Tui\Listener\FooterStateInitializer;
use Ineersa\Tui\Runtime\TuiSessionState;
use Ineersa\Tui\Screen\ChatScreen;
use Ineersa\Tui\Theme\DefaultTheme;
use Ineersa\Tui\Theme\ThemeColorEnum;
use Ineersa\Tui\Widget\SelectListKeybindings;
use Psr\Log\LoggerInterface;
use Symfony\Component\Tui\Event\CancelEvent;
use Symfony\Component\Tui\Event\SelectEvent;
use Symfony\Component\Tui\Input\Key;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\SelectListWidget;
use Symfony\Component\Tui\Widget\TextWidget;

/**
 * Manages the interactive model and favourites picker overlays.
 *
 * /model opens the model picker: Enter selects the model, Ctrl+F toggles a
 * favourite. Entries are sorted favorites-first with ★ (favorite) and
 * ❯ (current) markers.
 *
 * /model-favourites opens the favourites picker over the same list: Space
 * toggles a favourite (* marker) and Enter closes without changing the model.
 *
 * Escape cancels either picker. The controller is stateless between picker
 * sessions — it creates and destroys the SelectListWidget per invocation.
 */
final class ModelPickerController
{
    private ?PickerOverlay $overlay = null;

    public function __construct(
        private readonly Tui $tui,
        private readonly ChatScreen $screen,
        private readonly TuiSessionState $state,
        private readonly ModelSelectionService $modelService,
        private readonly ModelResolver $modelResolver,
        private readonly AppConfig $appConfig,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Open the interactive model picker on the TUI.
     */
    public function open(): void
    {
        $text = 'Select a model — arrows move, Enter selects, Esc cancels';
        $modelService = $this->modelService;
        $modelResolver = $this->modelResolver;
        $state = $this->state;
        $controller = $this;

        $this->openList(
            '' !== $this->state->footerModel ? $this->screen->theme()->muted($text) : $text,
            // cursor_right is unbound so Ctrl+F is not stolen by page-right.
            Key::ctrl('f'),
            static fn (DefaultTheme $theme): array => ModelPickerController::buildItemsStatic($modelService, $modelResolver, $state, $theme),
            static function (AiModelReference $ref) use ($controller): void {
                $controller->applySelectEffect($ref);
            },
        );
    }

    /**
     * Open the favourites picker: Space toggles a favourite, Enter closes
     * without changing the model.
     */
    public function openFavorites(): void
    {
        $modelService = $this->modelService;
        $modelResolver = $this->modelResolver;

        $this->openList(
            $this->screen->theme()->muted('Favorite models — arrows move, Space toggles favorite, Enter saves, Esc cancels'),
            Key::SPACE,
            static fn (DefaultTheme $theme): array => ModelPickerController::buildFavoritesItems($modelService, $modelResolver, $theme),
            null,
        );
    }

    /**
     * Whether the picker is currently visible.
     */
    public function isOpen(): bool
    {
        return $this->overlay?->isOpen() ?? false;
    }

    /**
     * Static variant so the onInput closure can rebuild without $this capture.
     *
     * The current model item is distinguished by a coloured ❯ marker;
     * favourite items by a coloured ★ marker.  No description field is
     * set — visual distinction relies on theme-coloured markers layered
     * on top of SelectListWidget's selected-row bold styling.
     *
     * @return list<array{value: string, label: string}>
     */
    public static function buildItemsStatic(ModelSelectionService $modelService, ModelResolver $modelResolver, TuiSessionState $state, DefaultTheme $theme): array
    {
        $ordered = $modelService->getOrderedModels();
        $favorites = $modelService->getFavoriteModels();
        $favSet = array_flip($favorites);
        $currentModel = $modelResolver->getCurrentModel($state->sessionId);
        $currentStr = null !== $currentModel ? $currentModel->toString() : null;

        $items = [];
        foreach ($ordered as $ref) {
            $refStr = $ref->toString();
            $isFav = isset($favSet[$refStr]);
            $isCurrent = $refStr === $currentStr;

            // Colour markers with semantic theme tokens so rows are
            // visibly styled rather than all-white.  Selected-row bold
            // from SelectListWidget\'s stylesheet layers on top.
            $pointer = $isCurrent
                ? $theme->color(ThemeColorEnum::Accent, '❯')
                : ' ';
            $star = $isFav
                ? $theme->color(ThemeColorEnum::Warning, '★')
                : ' ';

            $label = \sprintf(
                '%s %s  %s',
                $pointer,
                $star,
                $isCurrent
                    ? $theme->color(ThemeColorEnum::Accent, PickerListLabelFormatter::sanitizeTitle($refStr))
                    : PickerListLabelFormatter::sanitizeTitle($refStr),
            );

            $items[] = [
                'value' => $refStr,
                'label' => $label,
            ];
        }

        return $items;
    }

    /**
     * Find the index of a value in the items array.
     *
     * @param list<array{value: string, label?: string}> $items
     */
    public static function findItemIndex(array $items, string $value): ?int
    {
        foreach ($items as $i => $item) {
            if ($item['value'] === $value) {
                return $i;
            }
        }

        return null;
    }

    /**
     * Execute model selection, persist, and update footer state.
     *
     * Uses controller-owned dependencies bound via the constructor.
     *
     * @internal called from static closures within {@see open()}
     */
    public function applySelectEffect(AiModelReference $ref): void
    {
        try {
            $this->modelService->changeModel($ref, $this->state->sessionId);
        } catch (\RuntimeException $e) {
            $this->logger->warning('Failed to change model from picker', [
                'exception' => $e,
                'model' => $ref->toString(),
            ]);

            // Make the error visible in the TUI status bar.
            $this->screen->setStatus('error', 'Error: '.$e->getMessage());

            return;
        }

        // Update footer state — reset reasoning to off when model doesn't support thinking
        FooterStateInitializer::applyModelSelection($this->state, $ref, $this->modelResolver, $this->appConfig);

        // Apply editor border colour matching the new reasoning level.
        $this->screen->applyEditorBorderColor($this->state->footerReasoning);

        $this->screen->refresh();
    }

    /**
     * Close the picker overlay.
     *
     * Delegates to PickerOverlay::close() which removes the container
     * from the TUI and resets internal state.
     */
    public function closePicker(): void
    {
        $this->overlay?->close();
        $this->overlay = null;
    }

    /**
     * Build items: all models, favorites marked with * (warning token).
     *
     * The current model is not shown here — the favourites picker is only
     * for favorite toggles. The model picker owns the current-model accent
     * and ❯ marker.
     *
     * @return list<array{value: string, label: string}>
     */
    public static function buildFavoritesItems(ModelSelectionService $modelService, ModelResolver $modelResolver, DefaultTheme $theme): array
    {
        $favSet = array_flip($modelService->getFavoriteModels());

        $items = [];
        foreach ($modelResolver->getAvailableModels() as $ref) {
            $refStr = $ref->toString();
            // Favourite marker coloured with Warning token so
            // favourited rows stand out from plain ones.
            $marker = isset($favSet[$refStr])
                ? $theme->color(ThemeColorEnum::Warning, '*')
                : ' ';

            $items[] = [
                'value' => $refStr,
                'label' => \sprintf('%s %s', $marker, PickerListLabelFormatter::sanitizeTitle($refStr)),
            ];
        }

        return $items;
    }

    // ── Internal helpers ──

    /**
     * Mount a model list with a favourite toggle on $favoriteKey. Enter runs
     * $onConfirm (when given) on the selected model, then closes the picker.
     *
     * @param \Closure(DefaultTheme): list<array{value: string, label: string}> $buildItems
     * @param (\Closure(AiModelReference): void)|null                           $onConfirm
     */
    private function openList(string $headerText, string $favoriteKey, \Closure $buildItems, ?\Closure $onConfirm): void
    {
        if ($this->overlay?->isOpen() ?? false) {
            return;
        }

        $tui = $this->tui;
        $screen = $this->screen;

        // ── Header — instructional line above the list ──
        $header = new TextWidget(
            text: $headerText,
            truncate: true,
        );

        $listWidget = new SelectListWidget(
            items: PickerListLabelFormatter::formatItems($buildItems($screen->theme()), $tui->getTerminal()->getColumns()),
            maxVisible: SelectListKeybindings::MAX_VISIBLE,
            keybindings: SelectListKeybindings::withFavoriteToggle($favoriteKey),
        );

        // ── Favourite toggle ──
        $modelService = $this->modelService;
        $logger = $this->logger;

        $listWidget->onInput(static function (string $data) use (
            $screen, $modelService, $buildItems, $listWidget, $logger, $tui,
        ): bool {
            if (!$listWidget->getKeybindings()->matches($data, 'toggle_favorite')) {
                return false;
            }

            $selected = $listWidget->getSelectedItem();
            if (null === $selected) {
                return true; // consume but nothing to do
            }

            $ref = AiModelReference::tryParse($selected['value']);
            if (null === $ref) {
                return true;
            }

            try {
                $modelService->toggleFavorite($ref);
            } catch (\RuntimeException $e) {
                $logger->warning('Failed to toggle favorite from picker', [
                    'exception' => $e,
                    'model' => $ref->toString(),
                ]);

                $screen->setStatus('error', 'Error: '.$e->getMessage());
                $screen->refresh();

                return true;
            }

            // Rebuild items with updated favorite markers
            $newItems = PickerListLabelFormatter::formatItems($buildItems($screen->theme()), $tui->getTerminal()->getColumns());
            $listWidget->setItems($newItems);

            // Restore selection to the same model if it's still visible
            // (toggle doesn't remove items, just changes marker)
            $newSelIdx = ModelPickerController::findItemIndex($newItems, $ref->toString());
            if (null !== $newSelIdx) {
                $listWidget->setSelectedIndex($newSelIdx);
            }

            $screen->refresh();

            return true; // consumed
        });

        // ── Enter → apply the selection when the picker has one, then close ──
        $controller = $this;

        $listWidget->onSelect(static function (SelectEvent $event) use ($controller, $onConfirm): void {
            if (null !== $onConfirm) {
                $ref = AiModelReference::tryParse($event->getItem()['value']);
                if (null === $ref) {
                    return;
                }

                $onConfirm($ref);
            }
            $controller->closePicker();
        });

        // ── Escape / Ctrl+C → close without change ──
        $listWidget->onCancel(static function (CancelEvent $event) use ($controller): void {
            $controller->closePicker();
        });

        // ── Mount via PickerOverlay ──
        $this->overlay = new PickerOverlay();
        $this->overlay->mount($tui, $screen, $listWidget, $header);
    }
}
