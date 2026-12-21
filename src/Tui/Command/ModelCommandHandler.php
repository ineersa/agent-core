<?php

declare(strict_types=1);

namespace Ineersa\Tui\Command;

use Ineersa\CodingAgent\Config\Ai\AiModelReference;
use Ineersa\CodingAgent\Config\AppConfig;
use Ineersa\CodingAgent\Config\ModelResolver;
use Ineersa\CodingAgent\Config\ModelSelectionService;
use Ineersa\Tui\Listener\FooterStateInitializer;
use Ineersa\Tui\Picker\ModelPickerController;
use Ineersa\Tui\Runtime\TuiSessionState;
use Ineersa\Tui\Screen\ChatScreen;
use Psr\Log\LoggerInterface;

/**
 * Handles /model and /model-favourites slash commands.
 *
 * /model: no args opens the interactive model picker; with a
 * provider/modelname ref selects the model directly.
 *
 * /model-favourites: no args opens the favorites picker; with a
 * provider/modelname ref toggles favorite status.
 *
 * Updates TuiSessionState fields for immediate footer refresh after
 * model/reasoning changes.
 */
final class ModelCommandHandler implements SlashCommandHandler
{
    public function __construct(
        private readonly ModelSelectionService $modelService,
        private readonly ModelResolver $modelResolver,
        private readonly AppConfig $appConfig,
        private readonly TuiSessionState $state,
        private readonly ModelPickerController $pickerController,
        private readonly LoggerInterface $logger,
        private readonly ?ChatScreen $screen = null,
        private readonly bool $isFavourites = false,
    ) {
    }

    public function handle(SlashCommand $command): CommandResult
    {
        $args = trim($command->args);

        if ($this->isFavourites) {
            return $this->handleFavourites($args);
        }

        return $this->handleModel($args);
    }

    // ── /model ──────────────────────────────────────────────────────

    private function handleModel(string $args): CommandResult
    {
        if ('' === $args) {
            $this->pickerController->open();

            return new NoOp();
        }

        return $this->selectModel($args);
    }

    // ── /model-favourites ────────────────────────────────────────────

    private function handleFavourites(string $args): CommandResult
    {
        if ('' === $args) {
            $this->pickerController->openFavorites();

            return new NoOp();
        }

        return $this->toggleFavorite($args);
    }

    // ── Model selection ─────────────────────────────────────────────

    private function selectModel(string $modelSpec): CommandResult
    {
        $ref = AiModelReference::tryParse($modelSpec);
        if (null === $ref) {
            return new TranscriptMessage(
                \sprintf(
                    'Invalid model reference: "%s". Use the format provider/modelname, e.g. deepseek/deepseek-v4-pro.',
                    $modelSpec,
                ),
                'system',
                'muted',
            );
        }

        try {
            $this->modelService->changeModel($ref, $this->state->sessionId);
        } catch (\RuntimeException $e) {
            $this->logger->warning('Failed to change model', [
                'exception' => $e,
                'model' => $ref->toString(),
            ]);

            return new TranscriptMessage($e->getMessage(), 'system', 'muted');
        }

        FooterStateInitializer::applyModelSelection($this->state, $ref, $this->modelResolver, $this->appConfig);

        // Apply editor border colour matching the new reasoning level.
        $this->screen?->applyEditorBorderColor($this->state->footerReasoning);

        return new TranscriptMessage(
            \sprintf('Model changed to %s.', $ref->toString()),
            'system',
        );
    }

    // ── Favorite toggling ───────────────────────────────────────────

    private function toggleFavorite(string $modelSpec): CommandResult
    {
        $ref = AiModelReference::tryParse($modelSpec);
        if (null === $ref) {
            return new TranscriptMessage(
                \sprintf(
                    'Invalid model reference: "%s". Use the format provider/modelname.',
                    $modelSpec,
                ),
                'system',
                'muted',
            );
        }

        try {
            $wasFavorite = $this->modelService->isFavorite($ref);
            $this->modelService->toggleFavorite($ref);

            if ($wasFavorite) {
                return new TranscriptMessage(
                    \sprintf('Removed %s from favourites.', $ref->toString()),
                    'system',
                );
            }

            return new TranscriptMessage(
                \sprintf('Added %s to favourites.', $ref->toString()),
                'system',
            );
        } catch (\RuntimeException $e) {
            $this->logger->warning('Failed to toggle favourite', [
                'exception' => $e,
                'model' => $ref->toString(),
            ]);

            return new TranscriptMessage($e->getMessage(), 'system', 'muted');
        }
    }
}
