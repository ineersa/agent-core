<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Config;

use Ineersa\CodingAgent\Config\Ai\AiConfig;
use Ineersa\CodingAgent\Config\Ai\AiModelReference;
use Ineersa\CodingAgent\Config\Ai\HatfieldModelCatalog;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\Hatfield\ExtensionApi\Agent\ThinkingLevelEnum;

/**
 * Central model/reasoning selection with four-tier priority and persistence.
 *
 * Coordinates pure resolution ({@see ModelResolver}) with write/persist
 * ownership and favorites management with in-process caching.
 */
final class ModelSelectionService
{
    /**
     * In-process cache of the raw favorite_models list (provider/modelname strings).
     *
     * When null (uninitialized), getFavoriteRawList() reads from AppConfig.
     * After toggleFavorite() mutates the list, this cache is authoritative for
     * the remainder of the process lifetime so that callers see the toggle
     * immediately instead of waiting for an AppConfig rebuild.
     *
     * @var list<string>|null
     */
    private ?array $favRaw = null;

    public function __construct(
        private readonly AppConfig $appConfig,
        private readonly ModelResolver $resolver,
        private readonly SettingsOverrideWriter $settingsWriter,
        private readonly HatfieldSessionStore $sessionMetaStore,
    ) {
    }

    // ──────────────────────────────────────────────
    //  Model resolution (delegated)
    // ──────────────────────────────────────────────

    /**
     * Resolve the initial model for a session.
     */
    public function resolveInitialModel(
        ?string $explicitModel = null,
        string $sessionId = '',
    ): ?AiModelReference {
        return $this->resolver->resolveInitialModel($explicitModel, $sessionId);
    }

    /**
     * Get all available model references.
     *
     * @return list<AiModelReference>
     */
    public function getAvailableModels(): array
    {
        return $this->resolver->getAvailableModels();
    }

    // ──────────────────────────────────────────────
    //  Reasoning resolution (delegated)
    // ──────────────────────────────────────────────

    /**
     * Resolve the initial reasoning level for a session.
     */
    public function resolveInitialReasoning(
        ?string $explicitReasoning = null,
        string $sessionId = '',
    ): string {
        return $this->resolver->resolveInitialReasoning($explicitReasoning, $sessionId);
    }

    // ──────────────────────────────────────────────
    //  Persistence (model)
    // ──────────────────────────────────────────────

    public function validateExplicitSelection(?string $model, ?string $reasoning): ?AiModelReference
    {
        if (null !== $reasoning && null === ThinkingLevelEnum::tryFrom($reasoning)) {
            throw new \InvalidArgumentException(\sprintf('Invalid reasoning level "%s". Valid levels: %s.', $reasoning, implode(', ', ThinkingLevelEnum::values())));
        }
        if (null === $model) {
            return null;
        }
        $ref = AiModelReference::tryParse($model) ?? throw new \InvalidArgumentException(\sprintf('Invalid --model value "%s".', $model));
        $catalog = $this->appConfig->catalog;
        if (null === $catalog) {
            throw new \RuntimeException('No AI configuration available.');
        }
        if (!$catalog->isAvailable($ref)) {
            throw new \RuntimeException(\sprintf('Model "%s" is not available.', $model));
        }

        return $ref;
    }

    public function effectiveDisplayReasoning(string $level, ?AiModelReference $model): string
    {
        return $this->resolver->effectiveDisplayReasoning($level, $model);
    }

    /**
     * Change the model for the current session.
     *
     * Also clamps the persisted reasoning level to the new model's
     * supported levels so that a stale xhigh from a previous model
     * does not survive the switch for a high-only model.
     *
     * With $writeDefaults false the session alone changes: the user's defaults are not
     * written and AppConfig keeps what it holds of them, which is what a client that
     * changes one session from outside needs. The TUI writes both, as before.
     *
     * @throws \RuntimeException If the model is not available
     */
    public function changeModel(AiModelReference $model, string $sessionId, bool $writeDefaults = true): void
    {
        $catalog = $this->appConfig->catalog;
        if (null === $catalog) {
            throw new \RuntimeException('No AI configuration available.');
        }
        if (!$catalog->isAvailable($model)) {
            throw new \RuntimeException(\sprintf('Model "%s" is not available.', $model->toString()));
        }

        $this->persistModel($model->toString(), $model->providerId, $model->modelName, $sessionId, $writeDefaults);

        // Clamp reasoning to the new model's supported levels.
        // Without this, a previously-persisted xhigh survives for a model
        // that only supports up to high, causing the footer/API to show
        // xhigh with no reasoning-options effect (e.g. thinking.type, reasoning_effort).
        $currentReasoning = $this->getCurrentReasoning($sessionId);
        $clamped = $this->effectiveDisplayReasoning($currentReasoning, $model);
        if ($clamped !== $currentReasoning) {
            $this->changeReasoning($clamped, $sessionId, $writeDefaults);
        }

        if (!$writeDefaults) {
            return;
        }

        // Sync in-memory AppConfig (and its catalog) so current-process
        // consumers — footer state initializer, model resolver, Ctrl+P
        // cycling — see the updated default immediately. Without this,
        // AppConfig holds the value from process start while
        // SettingsOverrideWriter has already mutated the YAML on disk, causing
        // a visibility gap on /new session switches.
        $this->syncAppConfigAi(defaultModel: $model->toString());
    }

    // ──────────────────────────────────────────────
    //  Persistence (reasoning)
    // ──────────────────────────────────────────────

    /**
     * Change the reasoning level for the current session.
     *
     * Validates against the Hatfield thinking levels before any write.
     *
     * With $writeDefaults false the session alone changes; see {@see changeModel()}.
     *
     * @throws \InvalidArgumentException If the level is not a valid reasoning level
     */
    public function changeReasoning(string $level, string $sessionId, bool $writeDefaults = true): void
    {
        $this->persistReasoning($level, $sessionId, $writeDefaults);

        if (!$writeDefaults) {
            return;
        }

        // Sync in-memory AppConfig (and its catalog) so current-process
        // consumers see the updated reasoning default immediately.
        $this->syncAppConfigAi(defaultReasoning: $level);
    }

    // ──────────────────────────────────────────────
    //  Favorites
    // ──────────────────────────────────────────────

    /**
     * Get the persisted favorite model refs (provider/modelname strings).
     *
     * Only returns favorites that are actually available in the catalog.
     *
     * @return list<string>
     */
    public function getFavoriteModels(): array
    {
        $catalog = $this->appConfig->catalog;
        if (null === $catalog) {
            return [];
        }

        $raw = $this->getFavoriteRawList();
        if ([] === $raw) {
            return [];
        }

        return array_values(array_filter(
            $raw,
            static fn (string $ref): bool => $catalog->isAvailable($ref),
        ));
    }

    /**
     * Get all available models, with favorites first.
     *
     * @return list<AiModelReference>
     */
    public function getOrderedModels(): array
    {
        $catalog = $this->appConfig->catalog;
        if (null === $catalog) {
            return [];
        }

        $all = $catalog->allModels();
        $favorites = $this->getFavoriteModels();

        if ([] === $favorites) {
            return $all;
        }

        $favSet = array_flip($favorites);

        $favModels = [];
        $rest = [];

        foreach ($all as $ref) {
            if (isset($favSet[$ref->toString()])) {
                $favModels[] = $ref;
            } else {
                $rest[] = $ref;
            }
        }

        usort($favModels, static function (AiModelReference $a, AiModelReference $b) use ($favorites): int {
            $posA = array_search($a->toString(), $favorites, true);
            $posB = array_search($b->toString(), $favorites, true);

            return (false === $posA ? \PHP_INT_MAX : $posA) <=> (false === $posB ? \PHP_INT_MAX : $posB);
        });

        return array_merge($favModels, $rest);
    }

    /**
     * Is the given model ref a favorite?
     */
    public function isFavorite(AiModelReference|string $model): bool
    {
        $modelStr = \is_string($model) ? $model : $model->toString();

        return \in_array($modelStr, $this->getFavoriteModels(), true);
    }

    /**
     * Toggle a model as favorite (add if absent, remove if present).
     *
     * @throws \RuntimeException If the model is not available
     */
    public function toggleFavorite(AiModelReference $model): void
    {
        $catalog = $this->appConfig->catalog;
        if (null === $catalog) {
            throw new \RuntimeException('No AI configuration available.');
        }
        if (!$catalog->isAvailable($model)) {
            throw new \RuntimeException(\sprintf('Model "%s" is not available.', $model->toString()));
        }

        $current = $this->getFavoriteRawList();
        $modelStr = $model->toString();
        $pos = array_search($modelStr, $current, true);

        if (false !== $pos) {
            unset($current[$pos]);
            $current = array_values($current);
        } else {
            $current[] = $modelStr;
        }

        $this->favRaw = $current;

        $this->persistFavoriteModels($current);

        // Sync in-memory AppConfig (and its catalog) so current-process
        // consumers see the updated favorites list immediately.
        $this->syncAppConfigAi(favoriteModels: $current);
    }

    // ──────────────────────────────────────────────
    //  Cycling helpers
    // ──────────────────────────────────────────────

    /**
     * Get the currently active model for the session.
     */
    public function getCurrentModel(string $sessionId): ?AiModelReference
    {
        return $this->resolver->getCurrentModel($sessionId);
    }

    /**
     * Compute the next favorite model without persisting.
     *
     * Callers persist via {@see changeModel()}.
     */
    public function nextFavoriteModel(string $sessionId): ?AiModelReference
    {
        $favorites = $this->getFavoriteModels();
        if ([] === $favorites) {
            return null;
        }

        $current = $this->getCurrentModel($sessionId);
        $currentStr = null !== $current ? $current->toString() : null;

        $pos = null !== $currentStr ? array_search($currentStr, $favorites, true) : false;

        if (false === $pos) {
            $nextStr = $favorites[0];
        } else {
            $nextIdx = ($pos + 1) % \count($favorites);
            $nextStr = $favorites[$nextIdx];
        }

        return AiModelReference::tryParse($nextStr);
    }

    /**
     * Compute the next reasoning level for the current model without persisting.
     *
     * Callers persist via {@see changeReasoning()}.
     */
    public function nextReasoningLevel(string $sessionId): ?string
    {
        if (!$this->supportsThinkingLevelsForSession($sessionId)) {
            return null;
        }

        // Cycle from the level the model runs at: a persisted level the model does not
        // offer ("off" or an unsupported one on a model that always thinks) is not in the list.
        $current = $this->getDisplayReasoning($sessionId);
        $levels = $this->getSupportedReasoningLevels($sessionId);

        $pos = array_search($current, $levels, true);
        if (false === $pos) {
            return $levels[0];
        }

        return $levels[($pos + 1) % \count($levels)];
    }

    /**
     * Does the current session's model support reasoning-level cycling?
     */
    public function supportsThinkingLevelsForSession(string $sessionId): bool
    {
        return $this->resolver->supportsThinkingLevelsForSession($sessionId);
    }

    /**
     * Get the currently active reasoning level for the session.
     */
    public function getCurrentReasoning(string $sessionId): string
    {
        return $this->resolver->getCurrentReasoning($sessionId);
    }

    /**
     * Get the effective reasoning level for display.
     *
     * Clamps to the model's supported levels so that a persisted xhigh
     * becomes high when the active model only supports up to high.
     */
    public function getDisplayReasoning(string $sessionId): string
    {
        return $this->resolver->getDisplayReasoning($sessionId);
    }

    /**
     * Clamp a reasoning level to the model's supported levels.
     *
     * An unsupported level takes the nearest supported one, the next level up
     * first; see {@see ModelResolver::clampReasoningLevel()}.
     */
    public function clampReasoningLevel(string $level, AiModelReference $model): string
    {
        return $this->resolver->clampReasoningLevel($level, $model);
    }

    /**
     * Get the reasoning levels supported by the current session's model.
     *
     * @return list<string>
     */
    public function getSupportedReasoningLevels(string $sessionId): array
    {
        return $this->resolver->getSupportedReasoningLevels($sessionId);
    }

    /**
     * The reasoning levels a client can set the session to: those the runtime keeps for its model, and "off" alone
     * when it does not run with thinking levels ({@see ModelResolver::getSettableReasoningLevels()}). The level the
     * session is shown at is one of them, so a client never sets a level other than the one it shows.
     *
     * @return list<string>
     */
    public function getOfferedReasoningLevels(string $sessionId): array
    {
        return $this->resolver->getSettableReasoningLevels($sessionId);
    }

    // ──────────────────────────────────────────────
    //  Persistence helpers
    // ──────────────────────────────────────────────

    /**
     * Persist the model to the session metadata and, unless the change is the session's alone, to home settings.
     *
     * YAML is written before session metadata so disk state is durable
     * first. User-layer path ignores $cwd; pass empty string.
     */
    private function persistModel(string $modelString, string $providerId, string $modelName, string $sessionId, bool $writeDefaults): void
    {
        if ($writeDefaults) {
            // User-layer path ignores $cwd; pass empty string.
            $this->settingsWriter->set(SettingsLayerEnum::User, '', 'ai.default_model', $modelString);
        }
        $this->sessionMetaStore->updateMetadata($sessionId, [
            'model' => $modelString,
            'model_provider' => $providerId,
            'model_name' => $modelName,
        ]);
    }

    /**
     * Persist the reasoning level to the session metadata and, unless the change is the session's alone, to home settings.
     *
     * Validates against the Hatfield thinking levels before any write.
     * YAML is written before session metadata.
     *
     * @throws \InvalidArgumentException If the level is not a valid reasoning level
     */
    private function persistReasoning(string $level, string $sessionId, bool $writeDefaults): void
    {
        if (null === ThinkingLevelEnum::tryFrom($level)) {
            throw new \InvalidArgumentException(\sprintf('Invalid reasoning level "%s". Valid levels: %s.', $level, implode(', ', ThinkingLevelEnum::values())));
        }

        if ($writeDefaults) {
            // User-layer path ignores $cwd; pass empty string.
            $this->settingsWriter->set(SettingsLayerEnum::User, '', 'ai.default_reasoning', $level);
        }
        $this->sessionMetaStore->updateMetadata($sessionId, [
            'reasoning' => $level,
        ]);
    }

    /**
     * Persist the full favorite models list to home settings.
     *
     * @param list<string> $models List of "provider/modelname" strings
     */
    private function persistFavoriteModels(array $models): void
    {
        // User-layer path ignores $cwd; pass empty string.
        $this->settingsWriter->set(SettingsLayerEnum::User, '', 'ai.favorite_models', $models);
    }

    // ──────────────────────────────────────────────
    //  In-memory sync
    // ──────────────────────────────────────────────

    /**
     * Sync in-memory AppConfig (and rebuild its catalog) after a mutation.
     *
     * AppConfig is built once at process start. When changeModel / changeReasoning /
     * toggleFavorite persist mutations to the home YAML via SettingsOverrideWriter,
     * the in-memory AppConfig (and its HatfieldModelCatalog) still hold the
     * pre-mutation values. This causes a visibility gap: Ctrl+P changes the
     * default, but /new (which reads AppConfig) still sees the old default.
     *
     * This helper replaces AppConfig::$ai with a new AiConfig carrying the
     * updated fields and rebuilds AppConfig::$catalog so that
     * defaultModelReference() and provider/favorites lookups return fresh data.
     *
     * @param string|null       $defaultModel     Set to override the default model
     * @param string|null       $defaultReasoning Set to override the default reasoning
     * @param list<string>|null $favoriteModels   Set to override the favorites list
     */
    private function syncAppConfigAi(
        ?string $defaultModel = null,
        ?string $defaultReasoning = null,
        ?array $favoriteModels = null,
    ): void {
        $ai = $this->appConfig->ai;
        if (null === $ai) {
            return;
        }

        $this->appConfig->ai = new AiConfig(
            defaultModel: $defaultModel ?? $ai->defaultModel,
            defaultReasoning: $defaultReasoning ?? $ai->defaultReasoning,
            providers: $ai->providers,
            favoriteModels: $favoriteModels ?? $ai->favoriteModels,
        );
        $this->appConfig->catalog = new HatfieldModelCatalog($this->appConfig->ai);
    }

    // ──────────────────────────────────────────────
    //  Favorites helpers
    // ──────────────────────────────────────────────

    /**
     * Get the raw favorite model refs (provider/modelname strings).
     *
     * @return list<string>
     */
    private function getFavoriteRawList(): array
    {
        if (null !== $this->favRaw) {
            return $this->favRaw;
        }

        $ai = $this->appConfig->ai;

        return (null !== $ai) ? $ai->favoriteModels : [];
    }
}
