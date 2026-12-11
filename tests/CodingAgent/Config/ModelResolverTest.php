<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Config;

use Doctrine\ORM\EntityManagerInterface;
use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\CodingAgent\Config\Ai\AiCatalog;
use Ineersa\CodingAgent\Config\Ai\AiConfig;
use Ineersa\CodingAgent\Config\Ai\AiModelReference;
use Ineersa\CodingAgent\Config\Ai\HatfieldModelCatalog;
use Ineersa\CodingAgent\Config\AppConfig;
use Ineersa\CodingAgent\Config\LoggingConfig;
use Ineersa\CodingAgent\Config\ModelResolver;
use Ineersa\CodingAgent\Config\ReasoningOptionsResolver;
use Ineersa\CodingAgent\Config\SessionsConfig;
use Ineersa\CodingAgent\Config\TuiConfig;
use Ineersa\CodingAgent\Entity\HatfieldSession;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\Hatfield\ExtensionApi\Agent\ThinkingLevelEnum;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;

/**
 * Pure unit tests for ModelResolver (read-only resolution).
 *
 * Session metadata integration is tested in ModelSelectionServiceTest.
 * These tests pass empty sessionId so the resolver never queries the DB.
 */
class ModelResolverTest extends TestCase
{
    // ──────────────────────────────────────────────
    //  Model resolution priority chain
    // ──────────────────────────────────────────────

    public function testExplicitModelWins(): void
    {
        $resolver = $this->createResolver($this->standardAiData());

        $result = $resolver->resolveInitialModel('deepseek/deepseek-v4-pro', '');

        $this->assertNotNull($result);
        $this->assertSame('deepseek', $result->providerId);
        $this->assertSame('deepseek-v4-pro', $result->modelName);
    }

    public function testDefaultModelWins(): void
    {
        $resolver = $this->createResolver($this->standardAiData());

        $result = $resolver->resolveInitialModel(null, '');

        $this->assertNotNull($result);
        $this->assertSame('deepseek', $result->providerId);
        $this->assertSame('deepseek-v4-pro', $result->modelName);
    }

    public function testFirstAvailableWhenNoDefault(): void
    {
        $aiData = $this->standardAiData();
        unset($aiData['default_model']);
        $resolver = $this->createResolver($aiData);

        $result = $resolver->resolveInitialModel(null, '');

        $this->assertNotNull($result);
        $this->assertSame('deepseek/deepseek-v4-pro', $result->toString());
    }

    public function testUnavailableDefaultFallsBackToFirstAvailableAndWarns(): void
    {
        $aiData = $this->standardAiData();
        // Parseable but listed by no provider: tier 3 skips it, tier 4 wins.
        $aiData['default_model'] = 'deepseek/nonexistent-model';
        $logger = new TestLogger();
        $resolver = $this->createResolver($aiData, $logger);

        $result = $resolver->resolveInitialModel(null, '');

        $this->assertNotNull($result);
        $this->assertSame('deepseek/deepseek-v4-pro', $result->toString());

        $warning = null;
        foreach ($logger->records as $record) {
            if ('model.default_unavailable_fallback' === $record['message']) {
                $warning = $record;
                break;
            }
        }
        $this->assertNotNull($warning, 'Unavailable default must log a fallback warning');
        $this->assertSame('warning', $warning['level']);
        $this->assertSame('deepseek/nonexistent-model', $warning['context']['default_model']);
        $this->assertSame('deepseek/deepseek-v4-pro', $warning['context']['resolved_model']);
    }

    public function testAvailableDefaultDoesNotWarn(): void
    {
        $logger = new TestLogger();
        $resolver = $this->createResolver($this->standardAiData(), $logger);

        $resolver->resolveInitialModel(null, '');

        $warnings = array_filter(
            $logger->records,
            static fn (array $record): bool => 'model.default_unavailable_fallback' === $record['message'],
        );
        $this->assertSame([], $warnings, 'No fallback warning when the configured default is available');
    }

    public function testReturnsNullWhenNoModelsConfigured(): void
    {
        $resolver = $this->createResolver([]);

        $result = $resolver->resolveInitialModel(null, '');

        $this->assertNull($result);
    }

    public function testExplicitUnavailableFallsToDefault(): void
    {
        $resolver = $this->createResolver($this->standardAiData());

        $result = $resolver->resolveInitialModel('unknown/model', '');

        $this->assertNotNull($result);
        $this->assertSame('deepseek', $result->providerId);
        $this->assertSame('deepseek-v4-pro', $result->modelName);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testUnavailableSessionModelFallsToDefaultLikeRuntime(): void
    {
        // Session metadata may still hold a model that is no longer available.
        // Resolution must fall through the same availability tiers as runtime,
        // not display the unavailable stored value.
        $session = new HatfieldSession();
        $session->id = 42;
        $session->model = 'deepseek/nonexistent-model';
        $session->reasoning = 'medium';

        $resolver = $this->createResolver(
            $this->standardAiData(),
            sessionMetaStore: $this->createSessionMetaStoreWithFind($session),
        );

        $result = $resolver->resolveInitialModel(null, '42');

        $this->assertNotNull($result);
        $this->assertSame('deepseek/deepseek-v4-pro', $result->toString());
    }

    // ──────────────────────────────────────────────
    //  Reasoning resolution
    // ──────────────────────────────────────────────

    public function testExplicitReasoningWins(): void
    {
        $resolver = $this->createResolver($this->standardAiData());

        $result = $resolver->resolveInitialReasoning('xhigh', '');

        $this->assertSame('xhigh', $result);
    }

    public function testDefaultReasoningUsed(): void
    {
        $resolver = $this->createResolver($this->standardAiData());

        $result = $resolver->resolveInitialReasoning(null, '');

        $this->assertSame('medium', $result);
    }

    public function testReasoningFallsBackToMedium(): void
    {
        $aiData = $this->standardAiData();
        unset($aiData['default_reasoning']);
        $resolver = $this->createResolver($aiData);

        $result = $resolver->resolveInitialReasoning(null, '');

        $this->assertSame('medium', $result);
    }

    // ──────────────────────────────────────────────
    //  Catalog helpers
    // ──────────────────────────────────────────────

    public function testGetAvailableModelsReturnsAll(): void
    {
        $resolver = $this->createResolver($this->standardAiData());

        $models = $resolver->getAvailableModels();

        $this->assertCount(3, $models);
    }

    public function testGetCurrentModelDelegatesToResolve(): void
    {
        $resolver = $this->createResolver($this->standardAiData());

        $result = $resolver->getCurrentModel('');

        $this->assertNotNull($result);
        $this->assertSame('deepseek/deepseek-v4-pro', $result->toString());
    }

    // ──────────────────────────────────────────────
    //  Thinking levels
    // ──────────────────────────────────────────────

    public function testSupportsThinkingLevelsReturnsTrueForReasoningModel(): void
    {
        $resolver = $this->createResolver($this->standardAiData());

        $this->assertTrue($resolver->supportsThinkingLevelsForSession(''));
    }

    public function testSupportsThinkingLevelsReturnsFalseForNonReasoningModel(): void
    {
        $aiData = $this->standardAiData();
        $aiData['default_model'] = 'llama_cpp/flash';
        $resolver = $this->createResolver($aiData);

        $this->assertFalse($resolver->supportsThinkingLevelsForSession(''));
    }

    // ──────────────────────────────────────────────
    //  Supported reasoning levels
    // ──────────────────────────────────────────────

    public function testGetSupportedReasoningLevelsReturnsModelLevels(): void
    {
        $resolver = $this->createResolver($this->standardAiData());

        $levels = $resolver->getSupportedReasoningLevels('');

        $this->assertContains('off', $levels);
        $this->assertContains('minimal', $levels);
        $this->assertContains('high', $levels);
        $this->assertSame('off', $levels[0]);
    }

    public function testGetSupportedReasoningLevelsDoesNotExposeXhighForZaiStyleModel(): void
    {
        $aiData = [
            'providers' => [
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
                                // No xhigh entry — model does not support it
                            ],
                        ],
                    ],
                ],
            ],
        ];
        $resolver = $this->createResolver($aiData);

        $levels = $resolver->getSupportedReasoningLevels('');

        $this->assertContains('off', $levels);
        $this->assertContains('minimal', $levels);
        $this->assertContains('medium', $levels);
        $this->assertContains('high', $levels);
        $this->assertNotContains('xhigh', $levels);
    }

    public function testSupportsThinkingLevelsReturnsFalseWhenProviderDisabled(): void
    {
        $aiData = [
            'default_model' => 'zai/glm-5.1',
            'providers' => [
                'zai' => [
                    'type' => 'generic',
                    'enabled' => true,
                    'supports_thinking_levels' => false,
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
                            ],
                        ],
                    ],
                ],
            ],
        ];
        $resolver = $this->createResolver($aiData);

        $this->assertFalse($resolver->supportsThinkingLevelsForSession(''));
    }

    public function testGetDisplayReasoningReturnsOffWhenProviderThinkingLevelsDisabled(): void
    {
        $aiData = [
            'default_model' => 'zai/glm-5.1',
            'default_reasoning' => 'high',
            'providers' => [
                'zai' => [
                    'type' => 'generic',
                    'enabled' => true,
                    'supports_thinking_levels' => false,
                    'base_url' => 'https://api.z.ai',
                    'models' => [
                        'glm-5.1' => [
                            'id' => 'glm-5.1',
                            'name' => 'GLM 5.1',
                            'context_window' => 131072,
                            'max_tokens' => 131072,
                            'input' => ['text'],
                            'reasoning' => true,
                        ],
                    ],
                ],
            ],
        ];
        $resolver = $this->createResolver($aiData);

        $this->assertSame('off', $resolver->getDisplayReasoning(''));
    }

    public function testGetSupportedReasoningLevelsReturnsOnlyOffForNonReasoningModel(): void
    {
        $aiData = $this->standardAiData();
        $aiData['default_model'] = 'llama_cpp/flash';
        $resolver = $this->createResolver($aiData);

        $levels = $resolver->getSupportedReasoningLevels('');

        $this->assertSame(['off'], $levels);
    }

    public function testGetSupportedReasoningLevelsReturnsGlobalLevelsWhenNoModel(): void
    {
        $resolver = $this->createResolver([]);

        $levels = $resolver->getSupportedReasoningLevels('');

        $this->assertSame(ThinkingLevelEnum::values(), $levels);
    }

    // ──────────────────────────────────────────────
    //  Display reasoning
    // ──────────────────────────────────────────────

    public function testGetDisplayReasoningReturnsCurrentForThinkingModel(): void
    {
        $resolver = $this->createResolver($this->standardAiData());

        $this->assertSame('medium', $resolver->getDisplayReasoning(''));
    }

    public function testGetDisplayReasoningReturnsOffForNonThinkingModel(): void
    {
        $aiData = $this->standardAiData();
        $aiData['default_model'] = 'llama_cpp/flash';
        $resolver = $this->createResolver($aiData);

        $this->assertSame('off', $resolver->getDisplayReasoning(''));
    }

    public function testGetDisplayReasoningReturnsOffWhenNoCatalog(): void
    {
        $resolver = $this->createResolver([]);

        $this->assertSame('off', $resolver->getDisplayReasoning(''));
    }

    public function testGetDisplayReasoningReturnsOffForUnknownModel(): void
    {
        // AI config with only a non-existent default model and no providers
        // so no model can be resolved — display reasoning falls back to 'off'.
        $resolver = $this->createResolver(['default_model' => 'unknown/model']);

        $this->assertSame('off', $resolver->getDisplayReasoning(''));
    }

    // ──────────────────────────────────────────────
    //  Clamp reasoning level
    // ──────────────────────────────────────────────

    public function testClampReasoningLevelReturnsLevelWhenSupported(): void
    {
        $resolver = $this->createResolver($this->standardAiData());
        $model = new AiModelReference('deepseek', 'deepseek-v4-pro');

        $this->assertSame('xhigh', $resolver->clampReasoningLevel('xhigh', $model));
        $this->assertSame('off', $resolver->clampReasoningLevel('off', $model));
    }

    public function testClampReasoningLevelFallsToTheNearestLevelBelowWhenNoneIsHigher(): void
    {
        // Build a z.ai-style model that supports high but not xhigh
        $aiData = [
            'providers' => [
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
                                // No xhigh entry — model does not support it
                            ],
                        ],
                    ],
                ],
            ],
        ];
        $resolver = $this->createResolver($aiData);
        $model = new AiModelReference('zai', 'glm-5.1');

        // xhigh is not in the map and no level sits above it: take the nearest one below.
        $this->assertSame('high', $resolver->clampReasoningLevel('xhigh', $model));
        // off is always preserved
        $this->assertSame('off', $resolver->clampReasoningLevel('off', $model));
        // supported levels are preserved
        $this->assertSame('low', $resolver->clampReasoningLevel('low', $model));
    }

    public function testClampReasoningLevelReturnsLevelWhenNoMap(): void
    {
        $resolver = $this->createResolver($this->standardAiData());
        $model = new AiModelReference('llama_cpp', 'flash');

        // llama_cpp/flash has no thinking_level_map — level passes through
        $this->assertSame('xhigh', $resolver->clampReasoningLevel('xhigh', $model));
    }

    public function testClampReasoningLevelReturnsLevelWhenNoCatalog(): void
    {
        $resolver = $this->createResolver([]);
        $model = new AiModelReference('unknown', 'unknown');

        $this->assertSame('xhigh', $resolver->clampReasoningLevel('xhigh', $model));
    }

    public function testGetDisplayReasoningClampsXhighToHighForZaiStyleModel(): void
    {
        // Setup: z.ai is default.  default_reasoning is xhigh but
        // the z.ai model's thinking_level_map only goes up to high.
        // getDisplayReasoning must clamp xhigh → high.
        $aiData = [
            'default_model' => 'zai/glm-5.1',
            'default_reasoning' => 'xhigh',
            'providers' => [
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
                                // No xhigh entry
                            ],
                        ],
                    ],
                ],
            ],
        ];
        $resolver = $this->createResolver($aiData);

        // default_reasoning is xhigh, model only supports up to high → clamp
        $this->assertSame('high', $resolver->getDisplayReasoning(''));
    }

    public function testGetSupportedReasoningLevelsIncludesMaxWhenModelMapHasMax(): void
    {
        $aiData = [
            'default_model' => 'openai-codex/gpt-5.6-luna',
            'providers' => [
                'openai-codex' => [
                    'type' => 'chatgpt',
                    'enabled' => true,
                    'base_url' => 'https://chatgpt.com/backend-api',
                    'models' => [
                        'gpt-5.6-luna' => [
                            'id' => 'gpt-5.6-luna',
                            'name' => 'GPT-5.6 Luna',
                            'context_window' => 272000,
                            'max_tokens' => 128000,
                            'input' => ['text', 'image'],
                            'reasoning' => true,
                            'thinking_level_map' => [
                                'minimal' => 'low',
                                'low' => 'low',
                                'medium' => 'medium',
                                'high' => 'high',
                                'xhigh' => 'xhigh',
                                'max' => 'max',
                            ],
                        ],
                    ],
                ],
            ],
        ];
        $resolver = $this->createResolver($aiData);

        $levels = $resolver->getSupportedReasoningLevels('');

        $this->assertContains('max', $levels);
        $this->assertContains('xhigh', $levels);
    }

    public function testClampReasoningLevelReturnsMaxWhenInMap(): void
    {
        $aiData = [
            'providers' => [
                'openai-codex' => [
                    'type' => 'chatgpt',
                    'enabled' => true,
                    'base_url' => 'https://chatgpt.com/backend-api',
                    'models' => [
                        'gpt-5.6-luna' => [
                            'id' => 'gpt-5.6-luna',
                            'reasoning' => true,
                            'thinking_level_map' => [
                                'high' => 'high',
                                'xhigh' => 'xhigh',
                                'max' => 'max',
                            ],
                        ],
                    ],
                ],
            ],
        ];
        $resolver = $this->createResolver($aiData);
        $model = new AiModelReference('openai-codex', 'gpt-5.6-luna');

        $this->assertSame('max', $resolver->clampReasoningLevel('max', $model));
        // unsupported level clamps to highest map key (max)
        $this->assertSame('max', $resolver->clampReasoningLevel('bogus', $model));
    }

    public function testClampReasoningLevelUsesNearestSupportedLevel(): void
    {
        $aiData = [
            'providers' => [
                'openai-codex' => [
                    'type' => 'chatgpt',
                    'enabled' => true,
                    'models' => [
                        // Declared out of level order on purpose: proximity follows the level order.
                        'high-first' => ['id' => 'high-first', 'reasoning' => true, 'thinking_level_map' => ['high' => 'high', 'minimal' => 'minimal', 'low' => 'low']],
                        'caps-at-medium' => ['id' => 'caps-at-medium', 'reasoning' => true, 'thinking_level_map' => ['minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium']],
                        'with-off' => ['id' => 'with-off', 'reasoning' => true, 'thinking_level_map' => ['off' => 'none', 'low' => 'low', 'high' => 'high']],
                        'null-minimal' => ['id' => 'null-minimal', 'reasoning' => true, 'thinking_level_map' => ['minimal' => null, 'low' => 'low', 'high' => 'high']],
                    ],
                ],
            ],
        ];
        $resolver = $this->createResolver($aiData);
        $clamp = static fn (string $model, string $level): string => $resolver->clampReasoningLevel($level, new AiModelReference('openai-codex', $model));

        // An unsupported level takes the next level up.
        $this->assertSame('high', $clamp('high-first', 'medium'));
        $this->assertSame('low', $clamp('with-off', 'minimal'));
        // Without a higher level it takes the nearest one below.
        $this->assertSame('high', $clamp('high-first', 'xhigh'));
        $this->assertSame('high', $clamp('high-first', 'max'));
        $this->assertSame('medium', $clamp('caps-at-medium', 'high'));
        $this->assertSame('medium', $clamp('caps-at-medium', 'max'));
        // Supported levels and "off" are returned unchanged.
        $this->assertSame('minimal', $clamp('high-first', 'minimal'));
        $this->assertSame('low', $clamp('high-first', 'low'));
        $this->assertSame('off', $clamp('with-off', 'off'));
        // A key mapped to null stays selected: it sends no option and leaves the effort to the provider.
        $this->assertSame('minimal', $clamp('null-minimal', 'minimal'));
        $this->assertSame('high', $clamp('null-minimal', 'medium'));
    }

    public function testForcedThinkingModelRunsOffAtItsLowestLevelAndOffersNoOff(): void
    {
        $resolver = $this->createResolver($this->forcedThinkingZaiAiData());
        $model = new AiModelReference('zai', 'glm-5.4');

        $this->assertSame('low', $resolver->clampReasoningLevel('off', $model));
        $this->assertSame('low', $resolver->clampReasoningLevel('minimal', $model));
        $this->assertSame('high', $resolver->clampReasoningLevel('medium', $model));
        $this->assertSame('max', $resolver->clampReasoningLevel('xhigh', $model));
        $this->assertSame(['low', 'high', 'max'], $resolver->getSupportedReasoningLevels(''));
        // default_reasoning is "off": the footer shows the level that is really sent.
        $this->assertSame('low', $resolver->getDisplayReasoning(''));
    }

    public function testForcedThinkingFlagOnTheProviderAppliesToItsModels(): void
    {
        $resolver = $this->createResolver($this->forcedThinkingZaiAiData(
            flagOnProvider: true,
            thinkingLevelMap: ['off' => null, 'minimal' => null, 'low' => 'low', 'high' => 'high'],
        ));
        $model = new AiModelReference('zai', 'glm-5.4');

        // "off" lands on the lowest level that sends an option; keys mapped to null cannot stand in.
        $this->assertSame('low', $resolver->clampReasoningLevel('off', $model));
        $this->assertSame(['low', 'high'], $resolver->getSupportedReasoningLevels(''));
    }

    public function testForcedThinkingLevelsAreLevelKeysInLevelOrder(): void
    {
        // Keys differ from their values and are declared out of level order on purpose.
        $aiData = $this->forcedThinkingZaiAiData(
            thinkingLevelMap: ['high' => 'high', 'medium' => 'low'],
        );
        $resolver = $this->createResolver($aiData);
        $model = new AiModelReference('zai', 'glm-5.4');

        $this->assertSame(['medium', 'high'], $resolver->getSupportedReasoningLevels(''));
        $this->assertSame('medium', $resolver->clampReasoningLevel('off', $model));
        $this->assertSame('medium', $resolver->clampReasoningLevel('minimal', $model));
        $this->assertSame('medium', $resolver->clampReasoningLevel('low', $model));
        // The resolver's own "off" path takes the lowest level key and sends the value it maps to,
        // not the first value declared in the map ("low" is a value here, not a level the model offers).
        $this->assertSame(
            ['thinking' => ['type' => 'enabled', 'clear_thinking' => false], 'reasoning_effort' => 'low'],
            (new ReasoningOptionsResolver(new HatfieldModelCatalog(AiConfig::fromArray($aiData))))->resolve($model, 'off'),
        );
    }

    public function testForcedThinkingModelWithoutExplicitLevelsKeepsOff(): void
    {
        $resolver = $this->createResolver($this->forcedThinkingZaiAiData(thinkingLevelMap: ['off' => null]));
        $model = new AiModelReference('zai', 'glm-5.4');

        $this->assertSame('off', $resolver->clampReasoningLevel('off', $model));
        // Cycling stays defined for a forced-thinking model that declares no level.
        $this->assertSame(['off'], $resolver->getSupportedReasoningLevels(''));
    }

    public static function bundledZaiGlmLevels(): iterable
    {
        $thinking = ['thinking' => ['type' => 'enabled', 'clear_thinking' => false]];
        $expected = [
            'off' => 'low',
            'minimal' => 'low',
            'low' => 'low',
            'medium' => 'high',
            'high' => 'high',
            'xhigh' => 'max',
            'max' => 'max',
        ];
        foreach (['glm-5.3', 'glm-5.3-flash', 'glm-5.4'] as $model) {
            foreach ($expected as $requested => $effective) {
                yield "$model $requested" => [$model, $requested, $effective, $thinking + ['reasoning_effort' => $effective]];
            }
        }
    }

    #[DataProvider('bundledZaiGlmLevels')]
    public function testBundledZaiGlmLevelsRunWithThinkingEnabledAtASupportedEffort(string $model, string $requested, string $effective, array $expected): void
    {
        $aiData = $this->bundledAiData();
        $resolver = $this->createResolver($aiData);
        $ref = new AiModelReference('zai', $model);

        $clamped = $resolver->clampReasoningLevel($requested, $ref);

        $this->assertSame($effective, $clamped);
        $this->assertSame($expected, (new ReasoningOptionsResolver(new HatfieldModelCatalog(AiConfig::fromArray($aiData))))->resolve($ref, $clamped));
    }

    /**
     * Locks the effective level and provider options for every bundled model and level.
     * An unsupported level takes the nearest supported one; a level mapped to null
     * keeps sending no option, so the provider default applies.
     */
    public function testBundledModelsClampEveryLevelToKnownOptions(): void
    {
        $aiData = $this->bundledAiData();
        $resolver = $this->createResolver($aiData);
        $catalog = new HatfieldModelCatalog(AiConfig::fromArray($aiData));
        $options = new ReasoningOptionsResolver($catalog);
        $table = $this->bundledReasoningTable();

        $this->assertSame(
            array_keys($table),
            array_map(static fn (AiModelReference $ref): string => $ref->toString(), $catalog->allModels()),
            'Every bundled model is listed, in catalog order.',
        );

        foreach ($table as $model => [$effectiveLevels, $expectedOptions]) {
            $ref = AiModelReference::tryParse($model);
            $this->assertNotNull($ref);
            foreach (ThinkingLevelEnum::values() as $index => $level) {
                $effective = $resolver->clampReasoningLevel($level, $ref);
                $this->assertSame(explode(' ', $effectiveLevels)[$index], $effective, "$model: $level clamps to");
                $this->assertSame($expectedOptions[$index], $options->resolve($ref, $effective), "$model: $level options");
            }
        }
    }

    // ──────────────────────────────────────────────
    //  Helpers
    // ──────────────────────────────────────────────

    /**
     * z.ai GLM 5.4 as shipped, optionally with the flag moved to the provider or another level map.
     *
     * @param array<string, string|null> $thinkingLevelMap
     */
    private function forcedThinkingZaiAiData(bool $flagOnProvider = false, array $thinkingLevelMap = ['low' => 'low', 'high' => 'high', 'max' => 'max']): array
    {
        $model = [
            'id' => 'glm-5.4',
            'reasoning' => true,
            'thinking_level_map' => $thinkingLevelMap,
            'compatibility' => ['supports_reasoning_effort' => true, 'zai_tool_stream' => true],
        ];
        $provider = [
            'type' => 'generic',
            'enabled' => true,
            'base_url' => 'https://api.z.ai/api/coding/paas/v4',
            'compatibility' => ['supports_reasoning_effort' => false, 'thinking_format' => 'zai'],
            'models' => ['glm-5.4' => $model],
        ];
        if ($flagOnProvider) {
            $provider['compatibility']['forced_thinking'] = true;
        } else {
            $provider['models']['glm-5.4']['compatibility']['forced_thinking'] = true;
        }

        return [
            'default_model' => 'zai/glm-5.4',
            'default_reasoning' => 'off',
            'providers' => ['zai' => $provider],
        ];
    }

    /**
     * Every bundled model with every provider enabled.
     *
     * @return array<string, mixed>
     */
    private function bundledAiData(): array
    {
        $home = TestDirectoryIsolation::createProjectTempDir('bundled-reasoning-catalog');
        try {
            $settings = (new AiCatalog(\dirname(__DIR__, 3).'/config/ai-catalog.yaml', $home))->loadProviders()['ai'];
        } finally {
            TestDirectoryIsolation::removeDirectory($home);
        }
        foreach ($settings['providers'] as &$provider) {
            $provider['enabled'] = true;
        }

        return $settings;
    }

    /**
     * Expected result for every bundled model, one row per model, in level order
     * (off, minimal, low, medium, high, xhigh, max): the level that is really
     * requested, then the provider options sent for it.
     *
     * @return array<string, array{string, list<array<string, mixed>>}>
     */
    private function bundledReasoningTable(): array
    {
        $effort = static fn (string $value): array => ['reasoning_effort' => $value];
        $codex = static fn (string $value): array => ['reasoning' => ['effort' => $value, 'summary' => 'auto']];
        $zai = static fn (string $value): array => ['thinking' => ['type' => 'enabled', 'clear_thinking' => false], 'reasoning_effort' => $value];
        $deepseek = static fn (string $value): array => ['thinking' => ['type' => 'enabled'], 'reasoning_effort' => $value];
        $disabled = ['thinking' => ['type' => 'disabled']];

        return [
            'mistral/zai-glm-5-3-flash' => ['off low low high high max max', [[], $effort('low'), $effort('low'), $effort('high'), $effort('high'), $effort('max'), $effort('max')]],
            'mistral/deepseek-v4-1-flash-1017' => ['off low low high high xhigh max', [$effort('none'), $effort('low'), $effort('low'), $effort('high'), $effort('high'), $effort('xhigh'), $effort('max')]],
            'mistral/zai-glm-5-3' => ['off low low high high max max', [[], $effort('low'), $effort('low'), $effort('high'), $effort('high'), $effort('max'), $effort('max')]],
            'mistral/mistral-large-4' => ['off low low medium high high high', [[], $effort('low'), $effort('low'), $effort('medium'), $effort('high'), $effort('high'), $effort('high')]],
            'deepseek/deepseek-flash' => ['off minimal low medium high xhigh xhigh', [$disabled, $deepseek('high'), $deepseek('high'), $deepseek('high'), $deepseek('high'), $deepseek('max'), $deepseek('max')]],
            'opencode-go/deepseek-v4.1-flash' => ['off low low high high max max', [$disabled, $deepseek('low'), $deepseek('low'), $deepseek('high'), $deepseek('high'), $deepseek('max'), $deepseek('max')]],
            'opencode-go/muse-spark-1.3-contributor' => ['off minimal low medium high xhigh xhigh', [[], $codex('minimal'), $codex('low'), $codex('medium'), $codex('high'), $codex('xhigh'), $codex('xhigh')]],
            'opencode-go/space-bunny-free' => ['off low low medium high xhigh max', [[], $effort('low'), $effort('low'), $effort('medium'), $effort('high'), $effort('xhigh'), $effort('max')]],
            'opencode-go/longcat-2.5-preview-free' => ['off minimal low medium high xhigh max', [[], [], [], [], [], [], []]],
            'zai/glm-5.3' => ['low low low high high max max', [$zai('low'), $zai('low'), $zai('low'), $zai('high'), $zai('high'), $zai('max'), $zai('max')]],
            'zai/glm-5.3-flash' => ['low low low high high max max', [$zai('low'), $zai('low'), $zai('low'), $zai('high'), $zai('high'), $zai('max'), $zai('max')]],
            'zai/glm-5.4' => ['low low low high high max max', [$zai('low'), $zai('low'), $zai('low'), $zai('high'), $zai('high'), $zai('max'), $zai('max')]],
            'openai-codex/gpt-6.3-astra' => ['low low low medium high xhigh max', [$codex('low'), $codex('low'), $codex('low'), $codex('medium'), $codex('high'), $codex('xhigh'), $codex('max')]],
            'openai-codex/gpt-6.2-astra' => ['off minimal low medium high xhigh max', [[], [], $codex('low'), $codex('medium'), $codex('high'), $codex('xhigh'), $codex('max')]],
            'openai-codex/gpt-6.2-sol' => ['off minimal low medium high xhigh max', [[], [], $codex('low'), $codex('medium'), $codex('high'), $codex('xhigh'), $codex('max')]],
            'openai-codex/gpt-6.1-sol' => ['off minimal low medium high xhigh max', [[], [], $codex('low'), $codex('medium'), $codex('high'), $codex('xhigh'), $codex('max')]],
            'openai-codex/gpt-6-astra' => ['off minimal low medium high xhigh max', [[], [], $codex('low'), $codex('medium'), $codex('high'), $codex('xhigh'), $codex('max')]],
            'openai-codex/gpt-6-sol' => ['off minimal low medium high xhigh max', [[], $codex('low'), $codex('low'), $codex('medium'), $codex('high'), $codex('xhigh'), $codex('max')]],
            'openai-codex/gpt-6-luna' => ['off minimal low medium high xhigh max', [[], $codex('low'), $codex('low'), $codex('medium'), $codex('high'), $codex('xhigh'), $codex('max')]],
            'openai-codex/gpt-5.6-luna' => ['off minimal low medium high xhigh max', [[], $codex('low'), $codex('low'), $codex('medium'), $codex('high'), $codex('xhigh'), $codex('max')]],
            'openai-codex/gpt-5.6-sol' => ['off minimal low medium high xhigh max', [[], $codex('low'), $codex('low'), $codex('medium'), $codex('high'), $codex('xhigh'), $codex('max')]],
            'openai-codex/gpt-5.6-terra' => ['off minimal low medium high xhigh max', [[], $codex('low'), $codex('low'), $codex('medium'), $codex('high'), $codex('xhigh'), $codex('max')]],
            'openai-codex/gpt-5.3-codex-spark' => ['off minimal xhigh xhigh xhigh xhigh xhigh', [[], $codex('low'), $codex('xhigh'), $codex('xhigh'), $codex('xhigh'), $codex('xhigh'), $codex('xhigh')]],
            'grok-cli/grok-composer-2.5-fast' => ['off minimal low medium high xhigh xhigh', [[], [], [], [], [], [], []]],
            'grok-cli/grok-4.6' => ['off minimal low medium high xhigh max', [[], [], [], [], [], [], []]],
        ];
    }

    private function createResolver(
        array $aiData,
        ?TestLogger $logger = null,
        ?HatfieldSessionStore $sessionMetaStore = null,
    ): ModelResolver {
        $appConfig = $this->makeAppConfig($aiData);

        return new ModelResolver(
            $appConfig,
            $sessionMetaStore ?? $this->createSessionMetaStore(),
            $logger ?? new TestLogger(),
        );
    }

    private function createSessionMetaStore(): HatfieldSessionStore
    {
        // HatfieldSessionStore is final — cannot be mocked.
        return (new \ReflectionClass(HatfieldSessionStore::class))
            ->newInstanceWithoutConstructor();
    }

    private function createSessionMetaStoreWithFind(HatfieldSession $session): HatfieldSessionStore
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('find')->willReturnCallback(
            static function (string $class, mixed $id) use ($session): ?HatfieldSession {
                return (string) $session->id === (string) $id ? $session : null;
            },
        );
        $em->method('refresh')->willReturnCallback(static function (object $entity): void {
            // Entity fields are already set for this unit fixture.
        });

        return new HatfieldSessionStore(
            appConfig: $this->makeAppConfig($this->standardAiData()),
            entityManager: $em,
            dispatcher: new EventDispatcher(), lockFactory: new LockFactory(new FlockStore()));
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
            cwd: '/tmp',
        );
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
