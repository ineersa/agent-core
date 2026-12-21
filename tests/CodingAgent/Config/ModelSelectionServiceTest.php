<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Config;

use Doctrine\ORM\EntityManagerInterface;
use Ineersa\CodingAgent\Config\Ai\AiCatalog;
use Ineersa\CodingAgent\Config\Ai\AiConfig;
use Ineersa\CodingAgent\Config\Ai\AiModelReference;
use Ineersa\CodingAgent\Config\Ai\HatfieldModelCatalog;
use Ineersa\CodingAgent\Config\AppConfig;
use Ineersa\CodingAgent\Config\LoggingConfig;
use Ineersa\CodingAgent\Config\ModelResolver;
use Ineersa\CodingAgent\Config\ModelSelectionService;
use Ineersa\CodingAgent\Config\ReasoningOptionsResolver;
use Ineersa\CodingAgent\Config\SessionsConfig;
use Ineersa\CodingAgent\Config\SettingsOverrideWriter;
use Ineersa\CodingAgent\Config\SettingsPathResolver;
use Ineersa\CodingAgent\Config\TuiConfig;
use Ineersa\CodingAgent\Entity\HatfieldSession;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\PropertyAccess\PropertyAccess;
use Symfony\Component\Yaml\Yaml;

/**
 * Coordinator-level tests for ModelSelectionService.
 *
 * Covers validation, YAML/session persistence, favorites with in-process
 * cache consistency, and AppConfig synchronization.
 *
 * Uses {@see IsolatedKernelTestCase} for per-class kernel boot.
 * Per-method temp directories isolate settings files without
 * requiring a fresh kernel for each test method.
 *
 * Pure resolution logic is tested in ModelResolverTest.
 */
class ModelSelectionServiceTest extends IsolatedKernelTestCase
{
    private string $tempDir;
    private string $homeDir;
    private HatfieldSessionStore $sessionMetaStore;
    private EntityManagerInterface $entityManager;
    /** Session ID from auto-increment entity created in setUp. */
    private string $sessionId;
    private ModelResolver $resolver;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tempDir = TestDirectoryIsolation::createProjectTempDir('hatfield-model-selection', 0o750);
        $this->homeDir = $this->tempDir.'/home';
        mkdir($this->homeDir, 0777, true);
        mkdir($this->homeDir.'/.hatfield', 0777, true);
        mkdir($this->tempDir.'/project/.hatfield/sessions', 0777, true);

        file_put_contents($this->homeDir.'/.hatfield/settings.yaml', "tui:\n    theme: cyberpunk\n");

        $container = static::getContainer();
        $this->entityManager = $container->get('doctrine.orm.default_entity_manager');

        $pathResolver = new SettingsPathResolver($this->tempDir, $this->homeDir);
        $homeWriter = new SettingsOverrideWriter($pathResolver, PropertyAccess::createPropertyAccessor(), new Filesystem());
        $hatfieldSessionStore = new HatfieldSessionStore(
            appConfig: new AppConfig(
                tui: new TuiConfig(theme: 'default'),
                logging: new LoggingConfig(),
                cwd: $this->tempDir.'/project',
            ),
            entityManager: $this->entityManager,
            dispatcher: new EventDispatcher(), lockFactory: new LockFactory(new FlockStore()));
        $this->sessionMetaStore = $hatfieldSessionStore;

        $entity = new HatfieldSession();
        $entity->cwd = $this->tempDir.'/project';
        $this->entityManager->persist($entity);
        $this->entityManager->flush();
        $this->sessionId = (string) $entity->id;
    }

    protected function tearDown(): void
    {
        TestDirectoryIsolation::removeDirectory($this->tempDir);
        parent::tearDown(); // clears EM via IsolatedKernelTestCase
    }

    // ──────────────────────────────────────────────
    //  Session metadata resolution (tier 2)
    // ──────────────────────────────────────────────

    public function testSessionMetadataWinsOverDefaultAndFirstAvailable(): void
    {
        $service = $this->buildService($this->standardAiData());
        $this->writeSessionMetadata($this->sessionId, ['model' => 'llama_cpp/flash']);

        $result = $this->resolver->resolveInitialModel(null, $this->sessionId);

        $this->assertNotNull($result);
        $this->assertSame('llama_cpp', $result->providerId);
        $this->assertSame('flash', $result->modelName);
    }

    public function testNewSessionDoesNotReadMetadata(): void
    {
        $service = $this->buildService($this->standardAiData());

        // Empty session ID triggers fallthrough to default/first-available
        $result = $this->resolver->resolveInitialModel(null, '');

        $this->assertNotNull($result);
        $this->assertSame('deepseek/deepseek-v4-pro', $result->toString());
    }

    public function testSessionMetadataWithCorruptModelIgnored(): void
    {
        $service = $this->buildService($this->standardAiData());
        $this->writeSessionMetadata($this->sessionId, ['model' => 'nonexistent/model']);

        $result = $this->resolver->resolveInitialModel(null, $this->sessionId);

        // Falls through to default model
        $this->assertNotNull($result);
        $this->assertSame('deepseek/deepseek-v4-pro', $result->toString());
    }

    public function testSessionReasoningWinsOverDefault(): void
    {
        $service = $this->buildService($this->standardAiData());
        $this->writeSessionMetadata($this->sessionId, ['reasoning' => 'high']);

        $result = $this->resolver->resolveInitialReasoning(null, $this->sessionId);

        $this->assertSame('high', $result);
    }

    public function testGetCurrentModelResolvesFromSessionMetadata(): void
    {
        $service = $this->buildService($this->standardAiData());
        $this->writeSessionMetadata($this->sessionId, ['model' => 'llama_cpp/flash']);

        $result = $this->resolver->getCurrentModel($this->sessionId);

        $this->assertNotNull($result);
        $this->assertSame('llama_cpp/flash', $result->toString());
    }

    public function testGetCurrentReasoningResolvesFromSessionMetadata(): void
    {
        $service = $this->buildService($this->standardAiData());
        $this->writeSessionMetadata($this->sessionId, ['reasoning' => 'high']);

        $result = $this->resolver->getCurrentReasoning($this->sessionId);

        $this->assertSame('high', $result);
    }

    public function testChangeReasoningPreservesSessionMetadata(): void
    {
        $service = $this->buildService($this->standardAiData());
        $this->writeSessionMetadata($this->sessionId, ['model' => 'llama_cpp/flash', 'reasoning' => 'high']);

        $service->changeReasoning('low', $this->sessionId);

        $session = $this->findSessionEntity($this->sessionId);
        $this->assertNotNull($session);
        $this->assertSame('low', $session->reasoning);
        $this->assertSame('llama_cpp/flash', $session->model);
    }

    // ──────────────────────────────────────────────
    //  Favorites
    // ──────────────────────────────────────────────

    public function testGetFavoriteModelsFiltersUnavailable(): void
    {
        $aiData = $this->standardAiData();
        $aiData['favorite_models'] = ['deepseek/deepseek-v4-pro', 'nonexistent/model'];
        $service = $this->buildService($aiData);

        $favs = $service->getFavoriteModels();

        $this->assertCount(1, $favs);
        $this->assertSame('deepseek/deepseek-v4-pro', $favs[0]);
    }

    // ──────────────────────────────────────────────
    //  Model persistence
    // ──────────────────────────────────────────────

    public function testChangeModelPersistsToHomeAndSession(): void
    {
        $service = $this->buildService($this->standardAiData());
        $ref = new AiModelReference('deepseek', 'deepseek-v4-flash');

        $service->changeModel($ref, $this->sessionId);

        $session = $this->findSessionEntity($this->sessionId);
        $this->assertNotNull($session);
        $this->assertSame('deepseek/deepseek-v4-flash', $session->model);
        $this->assertSame('deepseek', $session->modelProvider);
        $this->assertSame('deepseek-v4-flash', $session->modelName);

        $homeContent = file_get_contents($this->homeSettingsPath());
        $this->assertNotFalse($homeContent);
        $this->assertStringContainsString('default_model: deepseek/deepseek-v4-flash', (string) $homeContent);
    }

    public function testChangeModelThrowsOnUnavailableModel(): void
    {
        $service = $this->buildService($this->standardAiData());
        $ref = new AiModelReference('mystery', 'ghost');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('not available');

        $service->changeModel($ref, $this->sessionId);
    }

    // ──────────────────────────────────────────────
    //  Reasoning persistence
    // ──────────────────────────────────────────────

    public function testChangeReasoningPersistsToHomeAndSession(): void
    {
        $service = $this->buildService($this->standardAiData());

        $service->changeReasoning('xhigh', $this->sessionId);

        $session = $this->findSessionEntity($this->sessionId);
        $this->assertNotNull($session);
        $this->assertSame('xhigh', $session->reasoning);

        $homeContent = file_get_contents($this->homeSettingsPath());
        $this->assertNotFalse($homeContent);
        $this->assertStringContainsString('default_reasoning: xhigh', (string) $homeContent);
    }

    public function testChangeReasoningThrowsOnInvalidLevel(): void
    {
        $service = $this->buildService($this->standardAiData());
        $before = file_get_contents($this->homeSettingsPath());

        try {
            $service->changeReasoning('super-genius', $this->sessionId);
            $this->fail('Expected InvalidArgumentException for invalid reasoning level.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('Invalid reasoning level', $e->getMessage());
        }

        $after = file_get_contents($this->homeSettingsPath());
        $this->assertSame($before, $after);
        $session = $this->findSessionEntity($this->sessionId);
        $this->assertNotNull($session);
        $this->assertNull($session->reasoning);
    }

    public function testAModelChangeThatWritesTheSessionOnlyClampsItsEffortAndWritesNoDefault(): void
    {
        [$service, $appConfig] = $this->buildServiceWithConfig($this->standardAiData());
        $settingsBefore = file_get_contents($this->homeSettingsPath());
        $aiBefore = $appConfig->ai;
        $catalogBefore = $appConfig->catalog;

        // An effort the model it changes to does not have: clamped for that session, as the TUI's change does.
        $service->changeReasoning('xhigh', $this->sessionId, writeDefaults: false);
        $service->changeModel(new AiModelReference('deepseek', 'deepseek-v4-flash'), $this->sessionId, writeDefaults: false);

        $session = $this->findSessionEntity($this->sessionId);
        $this->assertNotNull($session);
        $this->assertSame('deepseek/deepseek-v4-flash', $session->model);
        $this->assertSame('off', $session->reasoning);
        // The user's defaults are not written, and the process still holds what it held of them.
        $this->assertSame($settingsBefore, file_get_contents($this->homeSettingsPath()));
        $this->assertSame($aiBefore, $appConfig->ai);
        $this->assertSame($catalogBefore, $appConfig->catalog);
    }

    public function testAnEffortChangeThatWritesTheSessionOnlyWritesNoDefault(): void
    {
        [$service, $appConfig] = $this->buildServiceWithConfig($this->standardAiData());
        $settingsBefore = file_get_contents($this->homeSettingsPath());
        $aiBefore = $appConfig->ai;

        $service->changeReasoning('high', $this->sessionId, writeDefaults: false);

        $this->assertSame('high', $this->findSessionEntity($this->sessionId)?->reasoning);
        $this->assertSame('high', $this->resolver->getCurrentReasoning($this->sessionId));
        $this->assertSame($settingsBefore, file_get_contents($this->homeSettingsPath()));
        $this->assertSame($aiBefore, $appConfig->ai);
    }

    // ──────────────────────────────────────────────
    //  Favorites
    // ──────────────────────────────────────────────

    public function testGetFavoriteModelsReturnsConfiguredFavorites(): void
    {
        $aiData = $this->standardAiData();
        $aiData['favorite_models'] = ['deepseek/deepseek-v4-pro', 'llama_cpp/flash'];
        $service = $this->buildService($aiData);

        $favs = $service->getFavoriteModels();

        $this->assertCount(2, $favs);
    }

    public function testToggleFavoriteAddAndRemoveWithImmediateVisibility(): void
    {
        $aiData = $this->standardAiData();
        $aiData['favorite_models'] = ['deepseek/deepseek-v4-pro'];
        $service = $this->buildService($aiData);

        // Before: one favorite
        $this->assertCount(1, $service->getFavoriteModels());
        $this->assertTrue($service->isFavorite('deepseek/deepseek-v4-pro'));

        // Toggle add
        $service->toggleFavorite(new AiModelReference('llama_cpp', 'flash'));

        // After: two favorites visible immediately
        $this->assertCount(2, $service->getFavoriteModels());
        $this->assertTrue($service->isFavorite('llama_cpp/flash'));

        // Toggle remove
        $service->toggleFavorite(new AiModelReference('deepseek', 'deepseek-v4-pro'));

        // After: one favorite, gone immediately
        $favs = $service->getFavoriteModels();
        $this->assertCount(1, $favs);
        $this->assertFalse($service->isFavorite('deepseek/deepseek-v4-pro'));
    }

    public function testToggleFavoritePersistsFavoriteModelsToHomeYaml(): void
    {
        $aiData = $this->standardAiData();
        $aiData['favorite_models'] = ['deepseek/deepseek-v4-pro'];
        $service = $this->buildService($aiData);

        $service->toggleFavorite(new AiModelReference('llama_cpp', 'flash'));

        $homeContent = file_get_contents($this->homeSettingsPath());
        $this->assertNotFalse($homeContent);
        $parsed = Yaml::parse((string) $homeContent);
        $this->assertIsArray($parsed);
        $this->assertSame(
            ['deepseek/deepseek-v4-pro', 'llama_cpp/flash'],
            $parsed['ai']['favorite_models'] ?? null,
        );
    }

    public function testToggleFavoriteThrowsOnUnavailableModel(): void
    {
        $service = $this->buildService($this->standardAiData());

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('not available');

        $service->toggleFavorite(new AiModelReference('mystery', 'ghost'));
    }

    // ──────────────────────────────────────────────
    //  Ordered models
    // ──────────────────────────────────────────────

    public function testGetOrderedModelsPutsFavoritesFirst(): void
    {
        $aiData = $this->standardAiData();
        $aiData['favorite_models'] = ['llama_cpp/flash'];
        $service = $this->buildService($aiData);

        $ordered = $service->getOrderedModels();

        $this->assertCount(3, $ordered);
        $this->assertSame('llama_cpp', $ordered[0]->providerId);
        $this->assertSame('flash', $ordered[0]->modelName);
    }

    // ──────────────────────────────────────────────
    //  Cycling
    // ──────────────────────────────────────────────

    public function testNextFavoriteModelReturnsNextAndWrapsAfterPersist(): void
    {
        $aiData = $this->standardAiData();
        $aiData['favorite_models'] = ['deepseek/deepseek-v4-pro', 'llama_cpp/flash'];
        $service = $this->buildService($aiData);

        // Current is default (deepseek/deepseek-v4-pro, first favorite) → next is second
        $next = $service->nextFavoriteModel($this->sessionId);
        $this->assertNotNull($next);
        $this->assertSame('llama_cpp', $next->providerId);
        $this->assertSame('flash', $next->modelName);

        // Pure compute does not persist; callers persist via changeModel.
        $service->changeModel($next, $this->sessionId);

        // Current is now second favorite → wrap to first
        $next = $service->nextFavoriteModel($this->sessionId);
        $this->assertNotNull($next);
        $this->assertSame('deepseek', $next->providerId);
        $this->assertSame('deepseek-v4-pro', $next->modelName);
    }

    public function testNextFavoriteModelReturnsNullWhenNoFavorites(): void
    {
        $service = $this->buildService($this->standardAiData());

        $this->assertNull($service->nextFavoriteModel($this->sessionId));
    }

    // ──────────────────────────────────────────────
    //  Reasoning-for-model cycling
    // ──────────────────────────────────────────────

    public function testNextReasoningLevelReturnsNextWithoutPersisting(): void
    {
        $service = $this->buildService($this->standardAiData());

        $before = $this->findSessionEntity($this->sessionId);
        $this->assertNotNull($before);
        $reasoningBefore = $before->reasoning;

        $result = $service->nextReasoningLevel($this->sessionId);
        $this->assertNotNull($result);
        $this->assertSame('high', $result);

        $after = $this->findSessionEntity($this->sessionId);
        $this->assertNotNull($after);
        $this->assertSame($reasoningBefore, $after->reasoning);

        $service->changeReasoning($result, $this->sessionId);
        $persisted = $this->findSessionEntity($this->sessionId);
        $this->assertNotNull($persisted);
        $this->assertSame('high', $persisted->reasoning);
    }

    public function testNextReasoningLevelReturnsNullWhenUnsupported(): void
    {
        $service = $this->buildService($this->standardAiData());
        $service->changeModel(new AiModelReference('llama_cpp', 'flash'), $this->sessionId);

        $result = $service->nextReasoningLevel($this->sessionId);

        $this->assertNull($result);
    }

    public function testChangeModelWithoutSessionStillWritesSettings(): void
    {
        $service = $this->buildService($this->standardAiData());

        $service->changeModel(new AiModelReference('llama_cpp', 'flash'), '');

        // Draft sessions have no row; settings still receive the selection.
        $homeContent = file_get_contents($this->homeSettingsPath());
        $this->assertNotFalse($homeContent);
        $parsed = Yaml::parse((string) $homeContent);
        $this->assertIsArray($parsed);
        $this->assertSame('llama_cpp/flash', $parsed['ai']['default_model'] ?? null);
    }

    // ──────────────────────────────────────────────
    //  Persistence across restart (EDITOR / AI-14)
    // ──────────────────────────────────────────────

    public function testModelChangePersistsToHomeSettingsForRestart(): void
    {
        $aiData = $this->standardAiData();
        $service = $this->buildService($aiData);

        $service->changeModel(new AiModelReference('llama_cpp', 'flash'), $this->sessionId);

        $homeContent = file_get_contents($this->homeDir.'/.hatfield/settings.yaml');
        $this->assertNotFalse($homeContent);
        $this->assertStringContainsString('default_model: llama_cpp/flash', (string) $homeContent);
    }

    // ──────────────────────────────────────────────
    //  In-memory AppConfig sync (SESSION-03)
    // ──────────────────────────────────────────────

    public function testChangeModelUpdatesAppConfigAndCatalogImmediately(): void
    {
        [$service, $appConfig] = $this->buildServiceWithConfig($this->standardAiData());

        $service->changeModel(new AiModelReference('llama_cpp', 'flash'), $this->sessionId);

        $this->assertNotNull($appConfig->ai);
        $this->assertSame('llama_cpp/flash', $appConfig->ai->defaultModel);
        $this->assertNotNull($appConfig->catalog);
        $catalogDefault = $appConfig->catalog->defaultModelReference();
        $this->assertNotNull($catalogDefault);
        $this->assertSame('llama_cpp/flash', $catalogDefault->toString());
    }

    public function testChangeReasoningUpdatesAppConfigImmediately(): void
    {
        [$service, $appConfig] = $this->buildServiceWithConfig($this->standardAiData());

        $service->changeReasoning('xhigh', $this->sessionId);

        $this->assertNotNull($appConfig->ai);
        $this->assertSame('xhigh', $appConfig->ai->defaultReasoning);
        // Model and favorites preserved
        $this->assertSame('deepseek/deepseek-v4-pro', $appConfig->ai->defaultModel);
    }

    public function testToggleFavoriteUpdatesAppConfigAndCatalogImmediately(): void
    {
        [$service, $appConfig] = $this->buildServiceWithConfig($this->standardAiData());

        $service->toggleFavorite(new AiModelReference('llama_cpp', 'flash'));

        $this->assertNotNull($appConfig->ai);
        $this->assertContains('llama_cpp/flash', $appConfig->ai->favoriteModels);
        // Model preserved
        $this->assertSame('deepseek/deepseek-v4-pro', $appConfig->ai->defaultModel);
    }

    public function testNextFavoriteModelPersistedViaChangeModelSyncsAppConfig(): void
    {
        $aiData = $this->standardAiData();
        $aiData['favorite_models'] = ['deepseek/deepseek-v4-pro', 'llama_cpp/flash'];
        [$service, $appConfig] = $this->buildServiceWithConfig($aiData);

        // Cycle from 'deepseek/deepseek-v4-pro' (default) to 'llama_cpp/flash'
        $next = $service->nextFavoriteModel($this->sessionId);
        $this->assertNotNull($next);
        $this->assertSame('llama_cpp/flash', $next->toString());
        $service->changeModel($next, $this->sessionId);

        // AppConfig in-memory must reflect the cycle immediately
        $this->assertNotNull($appConfig->ai);
        $this->assertSame('llama_cpp/flash', $appConfig->ai->defaultModel);

        // Catalog defaultModelReference() must also reflect the change
        $catalogDefault = $appConfig->catalog?->defaultModelReference();
        $this->assertNotNull($catalogDefault);
        $this->assertSame('llama_cpp/flash', $catalogDefault->toString());
    }

    public function testResolveInitialModelSeesUpdatedDefaultAfterChangeModel(): void
    {
        $aiData = $this->standardAiData();
        $aiData['favorite_models'] = ['deepseek/deepseek-v4-pro', 'llama_cpp/flash'];
        $service = $this->buildService($aiData);

        // Before: default model resolves to 'deepseek/deepseek-v4-pro'
        $before = $this->resolver->resolveInitialModel(null, '');
        $this->assertNotNull($before);
        $this->assertSame('deepseek/deepseek-v4-pro', $before->toString());

        // Cycle via Ctrl+P equivalent: compute next, then persist.
        $next = $service->nextFavoriteModel($this->sessionId);
        $this->assertNotNull($next);
        $service->changeModel($next, $this->sessionId);

        // After: default model resolves to the cycled-to model
        $after = $this->resolver->resolveInitialModel(null, '');
        $this->assertNotNull($after);
        $this->assertSame('llama_cpp/flash', $after->toString());
    }

    public function testGetFavoriteModelsReflectsToggleImmediately(): void
    {
        $aiData = $this->standardAiData();
        $aiData['favorite_models'] = ['deepseek/deepseek-v4-pro'];
        [$service, $appConfig] = $this->buildServiceWithConfig($aiData);

        // Initially: 1 favorite
        $this->assertCount(1, $service->getFavoriteModels());

        // Toggle add
        $service->toggleFavorite(new AiModelReference('llama_cpp', 'flash'));

        // getFavoriteModels() reads from AppConfig via getFavoriteRawList()
        // favRaw is set by toggleFavorite but we need to verify AppConfig too
        $this->assertContains('llama_cpp/flash', $service->getFavoriteModels());
        $this->assertNotNull($appConfig->ai);
        $this->assertContains('llama_cpp/flash', $appConfig->ai->favoriteModels);
    }

    // ──────────────────────────────────────────────
    //  Reasoning clamping on model switch
    // ──────────────────────────────────────────────

    /**
     * When switching from a model with xhigh to one with only high,
     * changeModel must clamp the persisted reasoning from xhigh → high.
     */
    public function testChangeModelClampsReasoningWhenNewModelLacksXhigh(): void
    {
        $aiData = [
            'default_model' => 'deepseek/deepseek-v4-pro',
            'default_reasoning' => 'xhigh',
            'providers' => [
                'deepseek' => [
                    'type' => 'generic',
                    'enabled' => true,
                    'base_url' => 'https://api.deepseek.com',
                    'models' => [
                        'deepseek-v4-pro' => [
                            'id' => 'deepseek-v4-pro',
                            'name' => 'DeepSeek V4 Pro',
                            'context_window' => 131072,
                            'max_tokens' => 131072,
                            'input' => ['text'],
                            'reasoning' => true,
                            'thinking_level_map' => [
                                'minimal' => 'minimal',
                                'low' => 'low',
                                'medium' => 'medium',
                                'high' => 'high',
                                'xhigh' => 'max',
                            ],
                        ],
                    ],
                ],
                'zai' => [
                    'type' => 'generic',
                    'enabled' => true,
                    'base_url' => 'https://api.z.ai',
                    'models' => [
                        'glm-5.1' => [
                            'id' => 'glm-5.1',
                            'name' => 'GLM 5.1',
                            'context_window' => 131072,
                            'max_tokens' => 131072,
                            'input' => ['text'],
                            'reasoning' => true,
                            'thinking_level_map' => [
                                'minimal' => 'minimal',
                                'low' => 'low',
                                'medium' => 'medium',
                                'high' => 'high',
                                // No xhigh
                            ],
                        ],
                    ],
                ],
            ],
        ];
        [$service, $appConfig] = $this->buildServiceWithConfig($aiData);

        // Before switch: display returns xhigh (deepseek supports it)
        $this->assertSame('xhigh', $this->resolver->getDisplayReasoning($this->sessionId));

        // Switch to z.ai (only supports up to high)
        $service->changeModel(new AiModelReference('zai', 'glm-5.1'), $this->sessionId);

        // After switch: display must clamp to high
        $this->assertSame('high', $this->resolver->getDisplayReasoning($this->sessionId));

        // Persisted reasoning must also be clamped
        $this->assertSame('high', $this->resolver->getCurrentReasoning($this->sessionId));

        // AppConfig in-memory must reflect the clamp
        $this->assertNotNull($appConfig->ai);
        $this->assertSame('high', $this->resolver->resolveInitialReasoning(null, $this->sessionId));
    }

    public function testBundledMistralOffersOnlySupportedReasoningChoices(): void
    {
        $service = $this->buildService($this->bundledProviderAiData('mistral'));
        $expected = [
            'zai-glm-5-3-flash' => ['off', 'low', 'high', 'max'],
            'deepseek-v4-1-flash-1017' => ['off', 'low', 'high', 'xhigh', 'max'],
            'zai-glm-5-3' => ['off', 'low', 'high', 'max'],
            'mistral-large-4' => ['off', 'low', 'medium', 'high'],
        ];
        foreach ($expected as $id => $levels) {
            $service->changeModel(new AiModelReference('mistral', $id), $this->sessionId);
            $this->assertSame($levels, $this->resolver->getSupportedReasoningLevels($this->sessionId), $id);
            $service->changeReasoning('off', $this->sessionId);
            $this->assertSame('off', $this->resolver->getCurrentReasoning($this->sessionId));
        }
    }

    public function testBundledMistralSwitchFromMaxToLarge4ClampsSessionDisplayAndOptions(): void
    {
        [$service, $appConfig] = $this->buildServiceWithConfig($this->bundledProviderAiData('mistral'));
        $service->changeModel(new AiModelReference('mistral', 'zai-glm-5-3-flash'), $this->sessionId);
        $service->changeReasoning('max', $this->sessionId);
        $this->assertSame('max', $this->resolver->getDisplayReasoning($this->sessionId));

        $large = new AiModelReference('mistral', 'mistral-large-4');
        $service->changeModel($large, $this->sessionId);

        $this->assertSame('high', $this->resolver->getDisplayReasoning($this->sessionId));
        $this->assertSame('high', $this->resolver->getCurrentReasoning($this->sessionId));
        $this->assertSame('high', $this->findSessionEntity($this->sessionId)?->reasoning);
        $this->assertSame('high', $appConfig->ai?->defaultReasoning);
        $this->assertNotNull($appConfig->catalog);
        $options = new ReasoningOptionsResolver($appConfig->catalog);
        $this->assertSame(['reasoning_effort' => 'high'], $options->resolve($large, $this->resolver->getCurrentReasoning($this->sessionId)));
    }

    public function testBundledZaiForcedThinkingModelOffersSupportedLevelsOnlyAndRunsOffAtLow(): void
    {
        [$service, $appConfig] = $this->buildServiceWithConfig($this->bundledProviderAiData('zai'));
        $glm = new AiModelReference('zai', 'glm-5.4');
        $service->changeModel($glm, $this->sessionId);

        $this->assertSame(['low', 'high', 'max'], $this->resolver->getSupportedReasoningLevels($this->sessionId));

        // "off" can still be configured, but display, request options and cycling never use it.
        $service->changeReasoning('off', $this->sessionId);
        $this->assertSame('low', $this->resolver->getDisplayReasoning($this->sessionId));
        $this->assertNotNull($appConfig->catalog);
        $options = new ReasoningOptionsResolver($appConfig->catalog);
        $this->assertSame(
            ['thinking' => ['type' => 'enabled', 'clear_thinking' => false], 'reasoning_effort' => 'low'],
            $options->resolve($glm, $this->resolver->getDisplayReasoning($this->sessionId)),
        );

        $service->changeReasoning('max', $this->sessionId);
        $this->assertSame('low', $service->nextReasoningLevel($this->sessionId));
    }

    public function testNextReasoningLevelContinuesFromTheLevelTheModelRunsAt(): void
    {
        [$service] = $this->buildServiceWithConfig($this->bundledProviderAiData('zai'));
        $service->changeModel(new AiModelReference('zai', 'glm-5.4'), $this->sessionId);

        // glm-5.4 offers neither "off" nor "medium": it runs them at low and high, so
        // cycling continues from those levels instead of restarting at the first one.
        $service->changeReasoning('off', $this->sessionId);
        $this->assertSame('high', $service->nextReasoningLevel($this->sessionId));

        $service->changeReasoning('medium', $this->sessionId);
        $this->assertSame('max', $service->nextReasoningLevel($this->sessionId));
    }

    /** @return array<string, mixed> */
    private function bundledProviderAiData(string $provider): array
    {
        $catalog = new AiCatalog(\dirname(__DIR__, 3).'/config/ai-catalog.yaml', $this->homeDir);
        $aiData = $catalog->loadProviders()['ai'];
        $aiData['providers'][$provider]['enabled'] = true;
        $aiData['default_reasoning'] = 'low';

        return $aiData;
    }

    private function buildService(array $aiData): ModelSelectionService
    {
        $appConfig = $this->makeAppConfig($aiData);
        $pathResolver = new SettingsPathResolver($this->tempDir, $this->homeDir);
        $homeWriter = new SettingsOverrideWriter($pathResolver, PropertyAccess::createPropertyAccessor(), new Filesystem());
        $this->resolver = new ModelResolver($appConfig, $this->sessionMetaStore, new NullLogger());

        return new ModelSelectionService($appConfig, $this->resolver, $homeWriter, $this->sessionMetaStore);
    }

    private function makeAppConfig(array $aiData): AppConfig
    {
        $raw = ['tui' => ['theme' => 'cyberpunk']];
        if ([] !== $aiData) {
            $raw['ai'] = $aiData;
        }

        $ai = AiConfig::optionalFromArray($raw);

        return new AppConfig(
            tui: new TuiConfig(theme: (string) (($raw['tui'] ?? [])['theme'] ?? 'cyberpunk')),
            logging: new LoggingConfig(),
            sessions: new SessionsConfig(),
            ai: $ai,
            raw: $raw,
            catalog: null !== $ai ? new HatfieldModelCatalog($ai) : null,
            cwd: getcwd() ?: '/',
        );
    }

    private function writeSessionMetadata(string $sessionId, array $meta): string
    {
        $id = (int) $sessionId;
        $entity = 0 !== $id
            ? $this->entityManager->find(HatfieldSession::class, $id)
            : null;

        if (null === $entity) {
            $entity = new HatfieldSession();
            $entity->cwd = $this->tempDir.'/project';
            $this->entityManager->persist($entity);
            $this->entityManager->flush();
        }

        if (isset($meta['model']) && \is_string($meta['model'])) {
            $entity->model = $meta['model'];
        }
        if (isset($meta['model_provider']) && \is_string($meta['model_provider'])) {
            $entity->modelProvider = $meta['model_provider'];
        }
        if (isset($meta['model_name']) && \is_string($meta['model_name'])) {
            $entity->modelName = $meta['model_name'];
        }
        if (isset($meta['reasoning']) && \is_string($meta['reasoning'])) {
            $entity->reasoning = $meta['reasoning'];
        }

        $this->entityManager->flush();

        return (string) $entity->id;
    }

    private function findSessionEntity(string $sessionId): ?HatfieldSession
    {
        return $this->sessionMetaStore->findSession($sessionId);
    }

    private function homeSettingsPath(): string
    {
        return $this->homeDir.'/.hatfield/settings.yaml';
    }

    /**
     * Build service AND return the AppConfig so tests can inspect in-memory state.
     *
     * @return array{0: ModelSelectionService, 1: AppConfig}
     */
    private function buildServiceWithConfig(array $aiData): array
    {
        $appConfig = $this->makeAppConfig($aiData);
        $pathResolver = new SettingsPathResolver($this->tempDir, $this->homeDir);
        $homeWriter = new SettingsOverrideWriter($pathResolver, PropertyAccess::createPropertyAccessor(), new Filesystem());
        $this->resolver = new ModelResolver($appConfig, $this->sessionMetaStore, new NullLogger());

        return [
            new ModelSelectionService($appConfig, $this->resolver, $homeWriter, $this->sessionMetaStore),
            $appConfig,
        ];
    }

    private function standardAiData(): array
    {
        return [
            'default_model' => 'deepseek/deepseek-v4-pro',
            'default_reasoning' => 'medium',
            'providers' => [
                'deepseek' => [
                    'type' => 'generic',
                    'enabled' => true,
                    'base_url' => 'https://api.deepseek.com',
                    'completions_path' => '/chat/completions',
                    'models' => [
                        'deepseek-v4-pro' => [
                            'id' => 'deepseek-v4-pro',
                            'name' => 'DeepSeek V4 Pro',
                            'context_window' => 131072,
                            'max_tokens' => 131072,
                            'input' => ['text'],
                            'reasoning' => true,
                            'thinking_level_map' => [
                                'minimal' => 'minimal',
                                'low' => 'low',
                                'medium' => 'medium',
                                'high' => 'high',
                                'xhigh' => 'max',
                            ],
                        ],
                        'deepseek-v4-flash' => [
                            'id' => 'deepseek-v4-flash',
                            'name' => 'DeepSeek V4 Flash',
                            'context_window' => 131072,
                            'max_tokens' => 131072,
                            'input' => ['text'],
                            'reasoning' => false,
                        ],
                    ],
                ],
                'llama_cpp' => [
                    'type' => 'generic',
                    'enabled' => true,
                    'base_url' => 'http://10.0.0.89:8052/v1',
                    'models' => [
                        'flash' => [
                            'id' => 'flash',
                            'name' => 'Flash',
                            'context_window' => 200000,
                            'max_tokens' => 65536,
                            'input' => ['text', 'image'],
                            'reasoning' => false,
                        ],
                    ],
                ],
            ],
        ];
    }
}
