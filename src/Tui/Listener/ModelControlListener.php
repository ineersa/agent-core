<?php

declare(strict_types=1);

namespace Ineersa\Tui\Listener;

use Ineersa\CodingAgent\Config\AppConfig;
use Ineersa\CodingAgent\Config\ModelResolver;
use Ineersa\CodingAgent\Config\ModelSelectionService;
use Ineersa\Tui\Command\BuiltInSlashCommands;
use Ineersa\Tui\Command\ModelCommandHandler;
use Ineersa\Tui\Layout\InputPriority;
use Ineersa\Tui\Runtime\TuiRuntimeContext;
use Psr\Log\LoggerInterface;
use Symfony\Component\Tui\Event\InputEvent;

/**
 * Registers model/reasoning controls in the TUI.
 *
 * On registration:
 *  - /model command: open interactive model picker or select by ref
 *  - /model-favourites command: open favorites picker or toggle by ref
 *  - Ctrl+P listener cycles favorite models
 *  - Shift+Tab listener cycles reasoning levels
 *
 * Persists changes through ModelSelectionService so settings, session
 * metadata stay aligned. Updates TuiSessionState
 * for immediate footer refresh.
 *
 * Command metadata is static data in {@see BuiltInSlashCommands}; each
 * session binds fresh handlers wired to the session's picker controllers.
 */
final class ModelControlListener implements TuiListenerRegistrar
{
    public function __construct(
        private readonly ModelSelectionService $modelService,
        private readonly ModelResolver $modelResolver,
        private readonly AppConfig $appConfig,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function register(TuiRuntimeContext $context): void
    {
        $services = $context->sessionServices;
        $state = $context->state;
        $tui = $context->tui;
        $screen = $context->screen;
        $modelService = $this->modelService;
        $modelResolver = $this->modelResolver;
        $appConfig = $this->appConfig;
        $commandRegistry = $services->commandRegistry;
        $pickerController = $services->modelPicker;
        $favPickerController = $services->favoritePicker;

        // ── Bind /model slash command to the session handler ──
        $modelHandler = new ModelCommandHandler($modelService, $modelResolver, $appConfig, $state, $pickerController, $favPickerController, $this->logger, $screen);
        $commandRegistry->bind('model', $modelHandler);

        // ── Bind /model-favourites slash command ──
        $favCmdHandler = new ModelCommandHandler($modelService, $modelResolver, $appConfig, $state, $pickerController, $favPickerController, $this->logger, $screen, isFavourites: true);
        $commandRegistry->bind('model-favourites', $favCmdHandler);

        // ── Register Ctrl+P — cycle favorite models ──
        $tui->addListener(static function (InputEvent $event) use (
            $modelService, $modelResolver, $state, $appConfig, $screen,
        ): void {
            $keys = $screen->editorWidget()->getKeybindings();
            if (!$keys->matches($event->getData(), 'cycle_favorite_model')) {
                return;
            }
            $event->stopPropagation();

            $nextRef = $modelService->nextFavoriteModel($state->sessionId);
            if (null === $nextRef) {
                return;
            }

            $modelService->changeModel($nextRef, $state->sessionId);

            // Update footer state for immediate refresh.
            // getDisplayReasoning returns 'off' for non-thinking models so
            // the diamond/model colour resets correctly.
            FooterStateInitializer::applyModelSelection($state, $nextRef, $modelResolver, $appConfig);

            // Apply editor border colour matching the new reasoning level.
            $screen->applyEditorBorderColor($state->footerReasoning);
        }, priority: InputPriority::MODEL_CONTROL);

        // ── Register Shift+Tab — cycle reasoning levels ──
        $tui->addListener(static function (InputEvent $event) use (
            $modelService, $state, $screen,
        ): void {
            $keys = $screen->editorWidget()->getKeybindings();
            if (!$keys->matches($event->getData(), 'cycle_reasoning')) {
                return;
            }
            $event->stopPropagation();

            // Only cycle when the current model supports thinking levels.
            // When the model does not support thinking, do nothing — no
            // status entry, no footer colour change, no misleading feedback.
            $nextLevel = $modelService->nextReasoningLevel($state->sessionId);
            if (null === $nextLevel) {
                return;
            }

            $modelService->changeReasoning($nextLevel, $state->sessionId);

            // Update footer colour through the state field.
            // The FooterStateSegmentProvider reads this to colour the ◆
            // diamond and model name with the appropriate Thinking* token.
            $state->footerReasoning = $nextLevel;

            // Panel-only keyed status (setStatus does not touch the footer).
            $screen->setStatus('reasoning', $nextLevel);
            // Footer segments read footerReasoning; invalidate so colour updates this frame.
            $screen->refreshFooter();

            // Apply editor border colour matching the new reasoning level.
            $screen->applyEditorBorderColor($nextLevel);
        }, priority: InputPriority::MODEL_CONTROL);
    }
}
