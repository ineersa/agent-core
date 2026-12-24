<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Config;

use Ineersa\CodingAgent\Config\Ai\AiConfig;
use Ineersa\CodingAgent\Config\Ai\AiModelReference;
use Ineersa\CodingAgent\Config\Ai\HatfieldModelCatalog;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;

/**
 * Resolved Hatfield application configuration.
 *
 * Contains all settings loaded from defaults, home, and project YAML.
 * All properties are populated by the production DI factory
 * {@see fromContainer} which calls {@see AppConfigLoader} and then
 * hydrates known sections through Symfony Serializer denormalization.
 *
 * Sections:
 *  - tui        TuiConfig (theme, theme_paths)
 *  - logging    LoggingConfig (path, level, max_files)
 *  - sessions   SessionsConfig (path)
 *  - extensions ExtensionsConfig (enabled list)
 *  - tools      ToolsConfig (execution, output_cap, background_process, image, …)
 *  - ai         AiConfig (provider and model configuration)
 *  - prompts    PromptsConfig (custom system/user prompt overrides)
 *  - compaction CompactionConfig (auto_enabled, compact_after_tokens, keep_recent_tokens, model, thinking_level, provider_overrides, model_overrides)
 *  - context_budget_reminders ContextBudgetReminderConfig (early_input_tokens, urgent_remaining_tokens, disable_for_main, disable_for_subagents)
 *  - agents     AgentsConfig (enabled, paths)
 *
 * The raw array is kept for forward compatibility with config keys
 * that do not yet have a typed DTO. Production consumers must use
 * typed DTOs for known sections; raw must not be used for sections
 * that have a corresponding DTO type.
 */
final class AppConfig
{
    public function __construct(
        public TuiConfig $tui,
        public LoggingConfig $logging,
        public SessionsConfig $sessions = new SessionsConfig(),
        public ExtensionsConfig $extensions = new ExtensionsConfig(),
        public ToolsConfig $tools = new ToolsConfig(),
        public ?AiConfig $ai = null,
        public PromptsConfig $prompts = new PromptsConfig(),
        public CompactionConfig $compaction = new CompactionConfig(),
        public ContextBudgetReminderConfig $contextBudgetReminders = new ContextBudgetReminderConfig(),
        public AgentsConfig $agents = new AgentsConfig(),
        /** @var array<string, mixed> Raw merged data for forward compatibility */
        public array $raw = [],
        public ?HatfieldModelCatalog $catalog = null,
        /**
         * Canonical runtime working directory injected from %app.cwd%,
         * never from ambient getcwd(). Set during DI factory construction.
         */
        public string $cwd = '',
        /**
         * Configured ai.default_model that was unavailable at boot.
         * When set, {@see $ai} already carries the first-available fallback.
         * Null when the configured default was missing, empty, or available.
         */
        public ?string $staleDefaultModel = null,
        public FileMentionsConfig $fileMentions = new FileMentionsConfig(),
    ) {
    }

    /**
     * Production DI factory — loads and hydrates from Hatfield config layers
     * using Symfony Serializer denormalization for known sections.
     *
     * The canonical runtime cwd is injected from the container parameter
     * %app.cwd% (which is resolved from HATFIELD_CWD or kernel.project_dir),
     * not from ambient getcwd(). This ensures the cwd is consistent across
     * all services regardless of when they are constructed.
     *
     * Used by the Symfony container via services.yaml factory definition.
     */
    public static function fromContainer(
        AppConfigLoader $loader,
        AppResourceLocator $resources,
        DenormalizerInterface $denormalizer,
        string $cwd,
    ): self {
        $data = $loader->load($resources->getDefaultsPath(), $cwd)->effective;

        return self::fromSettingsData($data, $denormalizer, $cwd);
    }

    /** @param array<string, mixed> $data */
    public static function fromSettingsData(array $data, DenormalizerInterface $denormalizer, string $cwd): self
    {
        [$ai, $catalog, $staleDefaultModel] = self::resolveAiDefaultModel($data);

        return new self(
            tui: $denormalizer->denormalize(
                (array) ($data['tui'] ?? []),
                TuiConfig::class,
            ),
            logging: $denormalizer->denormalize(
                (array) ($data['logging'] ?? []),
                LoggingConfig::class,
            ),
            fileMentions: $denormalizer->denormalize(
                (array) ($data['file_mentions'] ?? []),
                FileMentionsConfig::class,
            ),
            sessions: $denormalizer->denormalize(
                (array) ($data['sessions'] ?? []),
                SessionsConfig::class,
            ),
            extensions: $denormalizer->denormalize(
                (array) ($data['extensions'] ?? []),
                ExtensionsConfig::class,
            ),
            tools: $denormalizer->denormalize(
                self::toolSettings((array) ($data['tools'] ?? []), $cwd),
                ToolsConfig::class,
            ),
            ai: $ai,
            prompts: \array_key_exists('prompts', $data)
                ? PromptsConfig::fromRaw($data['prompts'])
                : new PromptsConfig(),
            compaction: $denormalizer->denormalize(
                (array) ($data['compaction'] ?? []),
                CompactionConfig::class,
            ),
            contextBudgetReminders: $denormalizer->denormalize(
                (array) ($data['context_budget_reminders'] ?? []),
                ContextBudgetReminderConfig::class,
            ),
            agents: \array_key_exists('agents', $data)
                ? AgentsConfig::fromRaw($data['agents'])
                : new AgentsConfig(),
            raw: $data,
            catalog: $catalog,
            cwd: $cwd,
            staleDefaultModel: $staleDefaultModel,
        );
    }

    /** The context window of a model in tokens, or 0 when it is unknown. */
    public function contextWindow(AiModelReference $model): int
    {
        return $this->catalog?->getModel($model)->contextWindow ?? 0;
    }

    /**
     * @param array<string, mixed> $tools
     *
     * @return array<string, mixed>
     */
    private static function toolSettings(array $tools, string $cwd): array
    {
        // Only operator settings cross the serializer boundary; storage roots
        // are derived from the same cwd used to resolve all application paths.
        return array_intersect_key($tools, ['surface' => true]) + [
            'output_cap' => array_intersect_key((array) ($tools['output_cap'] ?? []), array_flip(['default_cap', 'doc_cap']))
                + ['path' => $cwd.'/'.OutputCapConfig::STORAGE_PATH],
            'background_process' => array_intersect_key((array) ($tools['background_process'] ?? []), ['log_tail_chars' => true])
                + ['path' => $cwd.'/'.BackgroundProcessConfig::STORAGE_PATH],
            'image' => array_intersect_key((array) ($tools['image'] ?? []), array_flip(['max_bytes', 'max_width', 'max_height'])),
            'bash' => array_intersect_key((array) ($tools['bash'] ?? []), array_flip(['default_timeout_seconds', 'max_timeout_seconds', 'log_tail_chars'])),
        ];
    }

    /**
     * Parse ai config, reject malformed default_model format, and fall back
     * to the first available model when the configured default is unavailable.
     *
     * Does not mutate $data — AppConfig::$raw must stay faithful to disk so
     * SettingsShowCommandHandler's restart-required check stays accurate.
     * Builds the effective AiConfig/catalog from a copy. Returns the stale
     * configured ref for the TUI startup warning; null when no fallback ran.
     *
     * Zero-provider boots no longer throw here — AgentCommand's enabled-provider
     * gate owns that failure with the setup hint.
     *
     * @param array<string, mixed> $data
     *
     * @return array{0: ?AiConfig, 1: ?HatfieldModelCatalog, 2: ?string}
     */
    private static function resolveAiDefaultModel(array $data): array
    {
        $ai = AiConfig::optionalFromArray($data);
        if (null === $ai) {
            return [null, null, null];
        }

        $catalog = new HatfieldModelCatalog($ai);
        $defaultModel = $ai->defaultModel;
        if (null === $defaultModel || '' === $defaultModel) {
            return [$ai, $catalog, null];
        }

        $ref = AiModelReference::tryParse($defaultModel);
        if (null === $ref) {
            throw new \RuntimeException(\sprintf('Configured ai.default_model "%s" is invalid. Expected format: provider/model.', $defaultModel));
        }

        if ($catalog->isAvailable($ref)) {
            return [$ai, $catalog, null];
        }

        $fallback = $catalog->firstAvailableModel();
        if (null === $fallback) {
            // Keep the configured (unavailable) default; AgentCommand gate fires.
            return [$ai, $catalog, $defaultModel];
        }

        // optionalFromArray already proved $data['ai'] is an array.
        $ai = AiConfig::fromArray(['default_model' => $fallback->toString()] + $data['ai']);
        $catalog = new HatfieldModelCatalog($ai);

        return [$ai, $catalog, $defaultModel];
    }
}
