<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\CLI\Providers;

use Ineersa\CodingAgent\Config\Ai\AiCatalog;
use Ineersa\CodingAgent\Config\AppConfig;
use Ineersa\CodingAgent\Config\SettingsLayerEnum;
use Ineersa\CodingAgent\Config\SettingsOverrideWriter;

/**
 * Headless setup mutations. Owns sparse writes + in-run state;
 * the TUI setup screens drive I/O against it.
 */
final class ProvidersSetupFlow
{
    private const ENV_VAR_PATTERN = '/^[A-Z][A-Z0-9_]*$/';

    /** @var list<string> */
    private const THINKING_LEVEL_KEYS = ['off', 'minimal', 'low', 'medium', 'high', 'xhigh'];

    /** @var array<string, array<string, mixed>> */
    private array $catalog;

    /** @var array<string, bool> true=enabled this run, false=disabled this run */
    private array $enabledThisRun = [];

    /**
     * Custom definitions written this run (edit/prefill source of truth within session).
     *
     * @var array<string, array{
     *     id: string,
     *     baseUrl: string,
     *     completionsPath: string,
     *     apiKey: ?string,
     *     models: array<string, array<string, mixed>>,
     *     thinkingFormat: string
     * }>
     */
    private array $customDefinitionsThisRun = [];

    /** @var array<string, true> ids removed this run (hide from submenu even if still in AppConfig) */
    private array $removedCustomIds = [];

    /** @var list<array{id: string, models: list<string>, authCommand: ?string}> */
    private array $configured = [];

    private bool $wroteSomething = false;

    private ?string $defaultModelThisRun = null;

    public function __construct(
        private readonly AiCatalog $aiCatalog,
        private readonly SettingsOverrideWriter $settingsWriter,
        private readonly AppConfig $appConfig,
        private readonly SettingsLayerEnum $layer,
        private readonly string $cwd,
    ) {
        $this->catalog = $this->loadCatalogProviders();
        $this->seedConfiguredFromAppConfig();
    }

    public static function for(
        AiCatalog $aiCatalog,
        SettingsOverrideWriter $settingsWriter,
        AppConfig $appConfig,
        bool $project = false,
    ): self {
        $layer = $project ? SettingsLayerEnum::Project : SettingsLayerEnum::User;
        $cwd = '' !== $appConfig->cwd ? $appConfig->cwd : ((string) getcwd());
        if ('' === $cwd) {
            $cwd = '.';
        }

        return new self($aiCatalog, $settingsWriter, $appConfig, $layer, $cwd);
    }

    /**
     * Catalog rows for the main picker (customs live under the Other-server submenu).
     *
     * @return list<array{
     *     id: string,
     *     label: string,
     *     need: string,
     *     status: string,
     *     kind: string,
     *     authCommand: ?string,
     *     models: list<string>
     * }>
     */
    public function providerRows(): array
    {
        $rows = [];
        foreach ($this->catalog as $id => $provider) {
            $rows[] = [
                'id' => $id,
                'label' => $this->displayName($id, $provider),
                'need' => $this->needHint($provider),
                'status' => $this->providerStatusLabel($id),
                'kind' => \is_string($provider['kind'] ?? null) ? $provider['kind'] : 'apikey',
                'authCommand' => \is_string($provider['auth_command'] ?? null) && '' !== $provider['auth_command']
                    ? $provider['auth_command']
                    : null,
                'models' => $this->modelIdsFromProvider($id, $provider),
            ];
        }

        return $rows;
    }

    /**
     * Saved custom (non-catalog) providers for the Other-server submenu.
     *
     * @return list<array{id: string, url: string, enabled: bool}>
     */
    public function customProviderRows(): array
    {
        $rows = [];
        foreach ($this->customProviderIds() as $id) {
            $definition = $this->customDefinition($id);
            $rows[] = [
                'id' => $id,
                'url' => $definition['baseUrl'] ?? '',
                'enabled' => $this->isEnabled($id),
            ];
        }

        return $rows;
    }

    /**
     * Prefill payload for editing a custom provider, or null if unknown.
     *
     * @return array{
     *     id: string,
     *     baseUrl: string,
     *     completionsPath: string,
     *     apiKey: ?string,
     *     models: array<string, array<string, mixed>>,
     *     thinkingFormat: string
     * }|null
     */
    public function customDefinition(string $id): ?array
    {
        if (isset($this->catalog[$id])) {
            return null;
        }

        // Prefer this-run save so edit-after-add in the same session sees fresh values.
        if (isset($this->customDefinitionsThisRun[$id])) {
            return $this->customDefinitionsThisRun[$id];
        }

        $provider = $this->appConfig->ai?->providers[$id] ?? null;
        if (null === $provider) {
            return null;
        }

        $models = [];
        foreach ($provider->models as $modelId => $model) {
            if (!\is_string($modelId) || '' === $modelId) {
                continue;
            }
            $cost = $model->cost;
            $models[$modelId] = [
                'name' => $model->name ?? $modelId,
                'context_window' => $model->contextWindow ?? 128000,
                'input' => $model->input,
                'tool_calling' => $model->toolCalling,
                'reasoning' => $model->reasoning,
                'thinking_level_map' => $model->thinkingLevelMap,
                'cost' => [
                    'input' => null !== $cost ? $cost->input : 0,
                    'output' => null !== $cost ? $cost->output : 0,
                    'cache_read' => null !== $cost ? $cost->cacheRead : 0,
                    'cache_write' => null !== $cost ? $cost->cacheWrite : 0,
                ],
            ];
        }

        $rawModels = $this->appConfig->raw['ai']['providers'][$id]['models'] ?? null;
        if (\is_array($rawModels) && !array_is_list($rawModels)) {
            $models = $rawModels;
        }
        $compatibility = $provider->compatibility;

        return [
            'id' => $id,
            'baseUrl' => $provider->baseUrl,
            'completionsPath' => $provider->completionsPath ?? '/v1/chat/completions',
            'apiKey' => $provider->apiKey,
            'models' => $models,
            'thinkingFormat' => null !== $compatibility && null !== $compatibility->thinkingFormat
                ? $compatibility->thinkingFormat
                : '',
        ];
    }

    public function isEnabled(string $id): bool
    {
        if (\array_key_exists($id, $this->enabledThisRun)) {
            return $this->enabledThisRun[$id];
        }

        $provider = $this->appConfig->ai?->providers[$id] ?? null;

        return null !== $provider && $provider->enabled;
    }

    public function enableOauth(string $id): void
    {
        $provider = $this->requireCatalogProvider($id);
        $authCommand = \is_string($provider['auth_command'] ?? null) && '' !== $provider['auth_command']
            ? $provider['auth_command']
            : null;

        $this->settingsWriter->set($this->layer, $this->cwd, 'ai.providers.'.$id.'.enabled', true);
        $this->markEnabled($id, $this->modelIdsFromProvider($id, $provider), $authCommand);
    }

    public function updateProviderField(string $id, string $field, mixed $value): void
    {
        $this->updateProviderFields($id, [$field => $value]);
    }

    /** @param array<string, mixed> $fields */
    public function updateProviderFields(string $id, array $fields): void
    {
        $values = [];
        $definition = $this->customDefinition($id);
        foreach ($fields as $field => $value) {
            $values['ai.providers.'.$id.'.'.$field] = $value;
            if (null !== $definition) {
                $key = match ($field) {
                    'base_url' => 'baseUrl',
                    'completions_path' => 'completionsPath',
                    'api_key' => 'apiKey',
                    'compatibility.thinking_format' => 'thinkingFormat',
                    'models' => 'models',
                    default => throw new \LogicException('Unsupported provider field.'),
                };
                $definition[$key] = $value;
            }
        }
        if ([] === $values) {
            return;
        }
        $this->settingsWriter->setMany($this->layer, $this->cwd, $values);
        $this->wroteSomething = true;
        if (null !== $definition) {
            $this->customDefinitionsThisRun[$id] = $definition;
            foreach ($this->configured as &$row) {
                if ($row['id'] === $id) {
                    $row['models'] = array_keys($definition['models']);
                }
            }
        }
    }

    public function enableApiKey(string $id, string $apiKey): void
    {
        $provider = $this->requireCatalogProvider($id);
        $this->settingsWriter->setMany($this->layer, $this->cwd, [
            'ai.providers.'.$id.'.enabled' => true,
            'ai.providers.'.$id.'.api_key' => $apiKey,
        ]);
        $this->markEnabled($id, $this->modelIdsFromProvider($id, $provider), null);
    }

    /** Re-enable a saved custom provider without changing its other settings. */
    public function enableCustom(string $id): void
    {
        if (isset($this->catalog[$id])) {
            throw new \InvalidArgumentException(\sprintf('"%s" is a built-in provider.', $id));
        }
        $definition = $this->customDefinition($id);
        if (null === $definition) {
            throw new \InvalidArgumentException(\sprintf('Unknown custom provider "%s".', $id));
        }

        $this->settingsWriter->set($this->layer, $this->cwd, 'ai.providers.'.$id.'.enabled', true);
        $this->markEnabled($id, array_keys($definition['models']), null);
    }

    public function disable(string $id): void
    {
        $this->settingsWriter->set($this->layer, $this->cwd, 'ai.providers.'.$id.'.enabled', false);
        $this->enabledThisRun[$id] = false;
        $this->wroteSomething = true;
        $this->configured = array_values(array_filter(
            $this->configured,
            static fn (array $row): bool => $row['id'] !== $id,
        ));
    }

    /** Delete ai.providers.<id> from the active settings layer. */
    public function removeCustom(string $id): void
    {
        if (isset($this->catalog[$id])) {
            throw new \InvalidArgumentException(\sprintf('"%s" is a built-in provider — disable it instead.', $id));
        }

        $this->settingsWriter->remove($this->layer, $this->cwd, 'ai.providers.'.$id);
        unset($this->enabledThisRun[$id], $this->customDefinitionsThisRun[$id]);
        $this->removedCustomIds[$id] = true;
        $this->wroteSomething = true;
        $this->configured = array_values(array_filter(
            $this->configured,
            static fn (array $row): bool => $row['id'] !== $id,
        ));
    }

    /**
     * @throws \InvalidArgumentException when id is invalid or collides with catalog
     */
    public function validateCustomId(string $id): void
    {
        $id = strtolower(trim($id));
        if (1 !== preg_match('/^[a-z][a-z0-9_-]*$/', $id)) {
            throw new \InvalidArgumentException('Provider id must match ^[a-z][a-z0-9_-]*$.');
        }
        if (isset($this->catalog[$id])) {
            throw new \InvalidArgumentException(\sprintf('"%s" is built into Hatfield — choose it from the list above instead.', $id));
        }
    }

    /**
     * Persist a full custom provider definition (models included).
     *
     * @param array<string, array<string, mixed>> $models
     *
     * @throws \InvalidArgumentException when id is invalid or collides with catalog
     */
    public function saveCustom(
        string $id,
        string $baseUrl,
        string $completionsPath,
        ?string $apiKey,
        array $models,
        string $thinkingFormat,
    ): void {
        // ponytail: hand-edited ids that fail the regex make Edit loop at the last step; escape is Remove + re-add.
        $this->validateCustomId($id);
        $id = strtolower(trim($id));
        $baseUrl = rtrim(trim($baseUrl), '/');
        if ('' === $baseUrl) {
            throw new \InvalidArgumentException('Server URL is required.');
        }
        $completionsPath = trim($completionsPath);
        if ('' === $completionsPath) {
            $completionsPath = '/v1/chat/completions';
        }
        if (!str_starts_with($completionsPath, '/')) {
            $completionsPath = '/'.$completionsPath;
        }
        if ([] === $models) {
            throw new \InvalidArgumentException('Add at least one model.');
        }

        $payload = [
            'id' => $id,
            'baseUrl' => $baseUrl,
            'completionsPath' => $completionsPath,
            'apiKey' => null !== $apiKey && '' !== $apiKey ? $apiKey : null,
            'models' => $models,
            'thinkingFormat' => trim($thinkingFormat),
        ];
        $this->writeCustomDefinition($payload, enabled: true);
        $this->markEnabled($id, array_keys($models), null);
    }

    public function setDefaultModel(string $ref): void
    {
        $this->settingsWriter->set($this->layer, $this->cwd, 'ai.default_model', $ref);
        $this->defaultModelThisRun = $ref;
        $this->wroteSomething = true;
    }

    /** Current ai.default_model, including any value set earlier this run. */
    public function currentDefaultModel(): ?string
    {
        if (null !== $this->defaultModelThisRun && '' !== $this->defaultModelThisRun) {
            return $this->defaultModelThisRun;
        }

        $current = $this->appConfig->ai?->defaultModel;

        return null !== $current && '' !== $current ? $current : null;
    }

    /**
     * @return list<string> auth command names still pending (e.g. auth:grok)
     */
    public function pendingAuthCommands(): array
    {
        $pending = [];
        foreach ($this->configured as $row) {
            if (null !== $row['authCommand'] && '' !== $row['authCommand']) {
                $pending[] = $row['authCommand'];
            }
        }

        return array_values(array_unique($pending));
    }

    /**
     * @return list<string> provider/model refs configured this run or seeded from settings
     */
    public function configuredModelRefs(): array
    {
        $refs = [];
        foreach ($this->configured as $row) {
            foreach ($row['models'] as $modelId) {
                $refs[] = $row['id'].'/'.$modelId;
            }
        }

        return $refs;
    }

    public function settingsPath(): string
    {
        return SettingsLayerEnum::Project === $this->layer
            ? rtrim($this->cwd, '/').'/.hatfield/settings.yaml'
            : \dirname($this->aiCatalog->userCatalogPath()).'/settings.yaml';
    }

    public function wroteSomething(): bool
    {
        return $this->wroteSomething;
    }

    public function defaultModelWarningFor(string $providerId): ?string
    {
        $defaultModel = $this->currentDefaultModel();
        if (null === $defaultModel) {
            return null;
        }

        if (!str_starts_with($defaultModel, $providerId.'/')) {
            return null;
        }

        return \sprintf(
            'Your default model "%s" is now unavailable. Run setup again to pick another.',
            $defaultModel,
        );
    }

    /**
     * Format an env-var API key as env:NAME.
     *
     * @throws \InvalidArgumentException when name does not match ^[A-Z][A-Z0-9_]*$
     */
    public function formatEnvApiKey(string $envName): string
    {
        $envName = trim($envName);
        if (1 !== preg_match(self::ENV_VAR_PATTERN, $envName)) {
            throw new \InvalidArgumentException('Env var must match ^[A-Z][A-Z0-9_]*$.');
        }

        return 'env:'.$envName;
    }

    /**
     * Identity thinking_level_map for custom providers that support reasoning.
     *
     * @return array<string, string>
     */
    public function defaultThinkingLevelMap(): array
    {
        $map = [];
        // ponytail: identity map for custom providers; override in settings when the backend uses different effort labels
        foreach (self::THINKING_LEVEL_KEYS as $level) {
            $map[$level] = 'off' === $level ? 'none' : $level;
        }

        return $map;
    }

    /**
     * @param array{
     *     id: string,
     *     baseUrl: string,
     *     completionsPath: string,
     *     apiKey: ?string,
     *     models: array<string, array<string, mixed>>,
     *     thinkingFormat: string
     * } $payload
     */
    private function writeCustomDefinition(array $payload, bool $enabled): void
    {
        $id = $payload['id'];
        $definition = [
            'type' => 'generic',
            'enabled' => $enabled,
            'base_url' => $payload['baseUrl'],
            'completions_path' => $payload['completionsPath'],
            'supports_completions' => true,
            'supports_embeddings' => false,
            'models' => $payload['models'],
        ];
        if (null !== $payload['apiKey'] && '' !== $payload['apiKey']) {
            $definition['api_key'] = $payload['apiKey'];
        }

        if ('' !== $payload['thinkingFormat']) {
            $definition['compatibility'] = ['thinking_format' => $payload['thinkingFormat']];
        }

        $this->settingsWriter->set($this->layer, $this->cwd, 'ai.providers.'.$id, $definition);
        unset($this->removedCustomIds[$id]);
        $this->customDefinitionsThisRun[$id] = $payload;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function loadCatalogProviders(): array
    {
        $this->aiCatalog->ensureUserCatalog();
        $raw = $this->aiCatalog->readUserCatalog() ?? $this->aiCatalog->readBundledCatalog();
        if (null === $raw) {
            return [];
        }

        $providers = $raw['providers'] ?? null;
        if (!\is_array($providers)) {
            return [];
        }

        $out = [];
        foreach ($providers as $id => $provider) {
            if (\is_string($id) && '' !== $id && \is_array($provider)) {
                $out[$id] = $provider;
            }
        }

        return $out;
    }

    /**
     * @return list<string>
     */
    private function customProviderIds(): array
    {
        $ids = [];

        foreach (array_keys($this->customDefinitionsThisRun) as $id) {
            if (!isset($this->removedCustomIds[$id]) && !isset($this->catalog[$id])) {
                $ids[$id] = true;
            }
        }

        $configuredProviders = $this->appConfig->ai?->providers;
        if (\is_array($configuredProviders)) {
            foreach ($configuredProviders as $id => $_) {
                if (!isset($this->catalog[$id]) && !isset($this->removedCustomIds[$id])) {
                    $ids[$id] = true;
                }
            }
        }

        $list = array_keys($ids);
        sort($list);

        return $list;
    }

    private function providerStatusLabel(string $id): string
    {
        return $this->isEnabled($id) ? '✓ enabled' : 'not set up';
    }

    /**
     * @param array<string, mixed> $provider
     */
    private function displayName(string $id, array $provider): string
    {
        $label = $provider['label'] ?? null;

        return \is_string($label) && '' !== $label ? $label : $id;
    }

    /**
     * @param array<string, mixed> $provider
     */
    private function needHint(array $provider): string
    {
        $kind = \is_string($provider['kind'] ?? null) ? $provider['kind'] : '';

        return match ($kind) {
            'oauth' => match ($provider['auth_command'] ?? null) {
                'auth:chatgpt' => 'log in with your ChatGPT account',
                'auth:grok' => 'log in with your xAI account',
                default => 'log in with your account',
            },
            'apikey' => 'needs an API key',
            default => 'needs setup',
        };
    }

    /**
     * Seed $configured from AppConfig so "Set default model" and disable warnings
     * work when the user opens setup with providers already enabled in settings.
     * authCommand stays null — pendingAuthCommands() must remain this-run-only.
     */
    private function seedConfiguredFromAppConfig(): void
    {
        $providers = $this->appConfig->ai?->providers;
        if (!\is_array($providers)) {
            return;
        }

        foreach ($providers as $id => $provider) {
            if (!\is_string($id) || '' === $id || !$provider->enabled || [] === $provider->models) {
                continue;
            }

            $this->configured[] = [
                'id' => $id,
                'models' => array_keys($provider->models),
                'authCommand' => null,
            ];
        }
    }

    /**
     * @param array<string, mixed> $provider
     *
     * @return list<string>
     */
    private function modelIdsFromProvider(string $id, array $provider): array
    {
        $effective = $this->appConfig->ai?->providers[$id] ?? null;
        $models = null !== $effective ? $effective->models : ($provider['models'] ?? null);
        if (!\is_array($models)) {
            return [];
        }

        $ids = [];
        foreach ($models as $modelId => $_) {
            if (\is_string($modelId) && '' !== $modelId) {
                $ids[] = $modelId;
            }
        }

        return $ids;
    }

    /**
     * @return array<string, mixed>
     */
    private function requireCatalogProvider(string $id): array
    {
        $provider = $this->catalog[$id] ?? null;
        if (!\is_array($provider)) {
            throw new \InvalidArgumentException(\sprintf('Unknown provider "%s".', $id));
        }

        return $provider;
    }

    /**
     * @param list<string> $models
     */
    private function markEnabled(string $id, array $models, ?string $authCommand): void
    {
        $this->enabledThisRun[$id] = true;
        $this->wroteSomething = true;
        $this->configured = array_values(array_filter(
            $this->configured,
            static fn (array $row): bool => $row['id'] !== $id,
        ));
        $this->configured[] = [
            'id' => $id,
            'models' => $models,
            'authCommand' => $authCommand,
        ];
    }
}
