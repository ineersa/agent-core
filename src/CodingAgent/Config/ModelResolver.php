<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Config;

use Ineersa\CodingAgent\Config\Ai\AiModelReference;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\Hatfield\ExtensionApi\Agent\ThinkingLevelEnum;
use Psr\Log\LoggerInterface;

/**
 * Read-only model and reasoning resolution with four-tier priority.
 *
 * Model resolution priority:
 *  1. explicit request (CLI --model, StartRunRequest.model)
 *  2. session metadata (model key in the hatfield_session DB table)
 *  3. Hatfield ai.default_model
 *  4. first available configured model
 *
 * Reasoning mirrors model selection, falling back to medium.
 *
 * This service has no mutation or persistence logic — it only resolves.
 * It holds a HatfieldSessionStore reference for Tier 2 metadata lookup.
 *
 * Purely a CodingAgent config service; does not import AgentCore, Tui,
 * HttpFoundation, or FrameworkBundle.
 */
final class ModelResolver
{
    /** Valid reasoning levels. */
    public function __construct(
        private readonly AppConfig $appConfig,
        private readonly HatfieldSessionStore $sessionMetaStore,
        private readonly LoggerInterface $logger,
    ) {
    }

    // ──────────────────────────────────────────────
    //  Model resolution
    // ──────────────────────────────────────────────

    /**
     * Resolve the initial model for a session.
     *
     * @param string|null $explicitModel Explicit request (e.g. "deepseek/deepseek-v4-pro")
     * @param string      $sessionId     Session ID for metadata lookup (empty for new sessions)
     *
     * @return AiModelReference|null Null only if no models are configured at all
     */
    public function resolveInitialModel(
        ?string $explicitModel = null,
        string $sessionId = '',
    ): ?AiModelReference {
        $catalog = $this->appConfig->catalog;
        if (null === $catalog) {
            return null;
        }

        // 1. Explicit request
        if (null !== $explicitModel) {
            $ref = AiModelReference::tryParse($explicitModel);
            if (null !== $ref && $catalog->isAvailable($ref)) {
                return $ref;
            }
        }

        // 2. Session metadata
        if ('' !== $sessionId) {
            $session = $this->sessionMetaStore->findModelMetadata($sessionId);
            $sessionModel = null !== $session && null !== $session->model ? $session->model : null;
            if (null !== $sessionModel) {
                $ref = AiModelReference::tryParse($sessionModel);
                if (null !== $ref && $catalog->isAvailable($ref)) {
                    return $ref;
                }
            }
        }

        // 3. Hatfield ai.default_model
        $defaultRef = $catalog->defaultModelReference();
        if (null !== $defaultRef && $catalog->isAvailable($defaultRef)) {
            return $defaultRef;
        }

        // 4. First available
        $fallback = $catalog->firstAvailableModel();
        if (null !== $defaultRef && null !== $fallback) {
            // A configured default that cannot be served is a silent model
            // switch the user never asked for. Make the divergence visible
            // so misconfiguration (stale catalog entry, disabled provider,
            // unresolved secret) surfaces in logs instead of quietly
            // routing turns to an unexpected model. A default that was
            // unavailable at startup does not come here: AppConfig replaced
            // it, and the TUI and ACP report its staleDefaultModel.
            $this->logger->warning('model.default_unavailable_fallback', [
                'event_type' => 'model.default_unavailable_fallback',
                'component' => 'model_resolver',
                'default_model' => $defaultRef->toString(),
                'resolved_model' => $fallback->toString(),
                'session_id' => $sessionId,
            ]);
        }

        return $fallback;
    }

    // ──────────────────────────────────────────────
    //  Reasoning resolution
    // ──────────────────────────────────────────────

    /**
     * Resolve the initial reasoning level for a session.
     *
     * @param string|null $explicitReasoning Explicit request (e.g. "high")
     * @param string      $sessionId         Session ID for metadata lookup
     *
     * @return string A reasoning level from {@see LEVELS}
     */
    public function resolveInitialReasoning(
        ?string $explicitReasoning = null,
        string $sessionId = '',
    ): string {
        // 1. Explicit request
        if (null !== $explicitReasoning) {
            return $explicitReasoning;
        }

        // 2. Session metadata
        if ('' !== $sessionId) {
            $session = $this->sessionMetaStore->findModelMetadata($sessionId);
            $sessionReasoning = null !== $session && null !== $session->reasoning ? $session->reasoning : null;
            if (null !== $sessionReasoning) {
                return $sessionReasoning;
            }
        }

        // 3. Hatfield ai.default_reasoning
        $defaultReasoning = $this->appConfig->ai?->defaultReasoning;
        if (null !== $defaultReasoning && '' !== $defaultReasoning) {
            return $defaultReasoning;
        }

        // 4. Fallback
        return 'medium';
    }

    // ──────────────────────────────────────────────
    //  Catalog
    // ──────────────────────────────────────────────

    /**
     * Get all available model references.
     *
     * @return list<AiModelReference>
     */
    public function getAvailableModels(): array
    {
        $catalog = $this->appConfig->catalog;

        return null !== $catalog ? $catalog->allModels() : [];
    }

    /**
     * Get the currently active model for the session.
     */
    public function getCurrentModel(string $sessionId): ?AiModelReference
    {
        return $this->resolveInitialModel(null, $sessionId);
    }

    /**
     * Get the currently active reasoning level for the session.
     */
    public function getCurrentReasoning(string $sessionId): string
    {
        return $this->resolveInitialReasoning(null, $sessionId);
    }

    /**
     * Get the effective reasoning level for display (footer color, UI indicator).
     *
     * Returns 'off' when the current model does not support thinking levels;
     * otherwise returns the current reasoning clamped to the model's supported
     * levels (e.g. xhigh → high when the model only supports up to high).
     */
    public function getDisplayReasoning(string $sessionId): string
    {
        return $this->effectiveDisplayReasoning($this->getCurrentReasoning($sessionId), $this->getCurrentModel($sessionId));
    }

    public function effectiveDisplayReasoning(string $level, ?AiModelReference $model): string
    {
        return null !== $model && $this->appConfig->catalog?->supportsThinkingLevels($model)
            ? $this->clampReasoningLevel($level, $model)
            : 'off';
    }

    /**
     * Does the current session's model support reasoning-level cycling?
     */
    public function supportsThinkingLevelsForSession(string $sessionId): bool
    {
        $catalog = $this->appConfig->catalog;
        if (null === $catalog) {
            return false;
        }

        $model = $this->getCurrentModel($sessionId);

        return null !== $model && $catalog->supportsThinkingLevels($model);
    }

    /**
     * Get the reasoning levels supported by the current session's model.
     *
     * Returns the keys from the model's thinking_level_map plus 'off' as
     * the first entry. Falls back to the global {@see LEVELS} constant
     * when no model is resolved.
     *
     * When the model has a thinking_level_map, only keys present in the map
     * are returned (e.g. a model that omits xhigh never exposes it while
     * cycling).
     * This prevents the UI from offering levels the model cannot honour.
     * A forced-thinking model never offers 'off' and offers only levels that
     * request an explicit effort. If it declares none, 'off' stays so cycling
     * remains defined; that request then sends no thinking option.
     *
     * @return list<string>
     */
    public function getSupportedReasoningLevels(string $sessionId): array
    {
        $catalog = $this->appConfig->catalog;
        if (null === $catalog) {
            return ThinkingLevelEnum::values();
        }

        $model = $this->getCurrentModel($sessionId);
        if (null === $model) {
            return ThinkingLevelEnum::values();
        }

        $def = $catalog->getModel($model);
        if (null === $def || [] === $def->thinkingLevelMap) {
            return ['off'];
        }

        if ($catalog->hasForcedThinking($model)) {
            // The model cannot stop thinking: offer only levels that request an
            // effort. Keep "off" when it declares none so cycling stays defined.
            $levels = $def->explicitThinkingLevels();

            return [] !== $levels ? $levels : ['off'];
        }

        $levels = array_keys($def->thinkingLevelMap);
        if (!\in_array('off', $levels, true)) {
            array_unshift($levels, 'off');
        }

        return $levels;
    }

    /**
     * The reasoning levels a session can be set to on its model: those the runtime's clamp leaves as they are
     * ({@see clampReasoningLevel()}, which every model request passes the stored level through), so the level set
     * is the level the model request is given, and the level shown ({@see getDisplayReasoning()}, the stored one as
     * that clamp leaves it) is always one of them. For a model with a thinking level map these are its keys, one
     * mapped to null included, whose request sends no reasoning option and leaves the effort to the provider. A
     * model without a map keeps every level. A model that does not run with thinking levels has "off" alone.
     *
     * @return list<string>
     */
    public function getSettableReasoningLevels(string $sessionId): array
    {
        $model = $this->getCurrentModel($sessionId);
        if (null === $model || !$this->supportsThinkingLevelsForSession($sessionId)) {
            return ['off'];
        }

        return array_values(array_filter(
            ThinkingLevelEnum::values(),
            fn (string $level): bool => $level === $this->clampReasoningLevel($level, $model),
        ));
    }

    // ──────────────────────────────────────────────
    //  Cycling helpers
    // ──────────────────────────────────────────────

    /**
     * Clamp a reasoning level to the model's supported levels.
     *
     * A level the model's thinking_level_map covers is returned unchanged. A key
     * mapped to null counts as covered: it sends no option and leaves the effort
     * to the provider default. Any other level takes the nearest supported one in
     * level order, the next level up first, else the nearest one below. Example:
     *
     * medium on a low/high/max model → high; xhigh on a minimal..high model → high.
     *
     * "off" is returned as-is unless the model always thinks, in which case it
     * runs at the lowest level instead. An unknown level name takes the highest
     * key in the map.
     */
    public function clampReasoningLevel(string $level, AiModelReference $model): string
    {
        $catalog = $this->appConfig->catalog;
        if (null === $catalog) {
            return $level;
        }

        $def = $catalog->getModel($model);
        if (null === $def || [] === $def->thinkingLevelMap) {
            return $level;
        }

        if ('off' === $level) {
            if (!$catalog->hasForcedThinking($model)) {
                return 'off';
            }

            return $def->explicitThinkingLevels()[0] ?? 'off';
        }

        if (\array_key_exists($level, $def->thinkingLevelMap)) {
            return $level;
        }

        $mapKeys = array_keys($def->thinkingLevelMap);
        $requested = array_search($level, ThinkingLevelEnum::values(), true);
        if (false === $requested) {
            return end($mapKeys);
        }

        // Not supported — nearest supported level in level order, the next one up first.
        $nearestUp = null;
        $nearestDown = null;
        foreach (ThinkingLevelEnum::cases() as $position => $case) {
            if ('off' === $case->value || !\array_key_exists($case->value, $def->thinkingLevelMap)) {
                continue;
            }
            if ($position > $requested) {
                $nearestUp ??= $case->value;
            } elseif ($position < $requested) {
                $nearestDown = $case->value;
            }
        }

        return $nearestUp ?? $nearestDown ?? end($mapKeys);
    }
}
