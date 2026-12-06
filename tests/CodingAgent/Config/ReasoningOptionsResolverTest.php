<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Config;

use Ineersa\CodingAgent\Config\Ai\AiCatalog;
use Ineersa\CodingAgent\Config\Ai\AiCompatibility;
use Ineersa\CodingAgent\Config\Ai\AiConfig;
use Ineersa\CodingAgent\Config\Ai\AiModelDefinition;
use Ineersa\CodingAgent\Config\Ai\AiModelReference;
use Ineersa\CodingAgent\Config\Ai\AiProviderConfig;
use Ineersa\CodingAgent\Config\Ai\HatfieldModelCatalog;
use Ineersa\CodingAgent\Config\ReasoningOptionsResolver;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use PHPUnit\Framework\TestCase;

class ReasoningOptionsResolverTest extends TestCase
{
    public function testBundledMistralUsesOnlyModelSupportedEfforts(): void
    {
        $home = TestDirectoryIsolation::createProjectTempDir('mistral-reasoning-catalog');
        try {
            $catalog = new AiCatalog(\dirname(__DIR__, 3).'/config/ai-catalog.yaml', $home);
            $settings = $catalog->loadProviders()['ai'];
            $settings['providers']['mistral']['enabled'] = true;
            $resolver = new ReasoningOptionsResolver(new HatfieldModelCatalog(AiConfig::fromArray($settings)));
            foreach (['zai-glm-5-3', 'zai-glm-5-3-flash'] as $id) {
                $ref = $this->modelRef('mistral', $id);
                $this->assertSame([], $resolver->resolve($ref, 'off'));
                $this->assertSame([], $resolver->resolve($ref, 'medium'));
                $this->assertSame(['reasoning_effort' => 'max'], $resolver->resolve($ref, 'max'));
            }
            $deepseek = $this->modelRef('mistral', 'deepseek-v4-1-flash-1017');
            $this->assertSame(['reasoning_effort' => 'none'], $resolver->resolve($deepseek, 'off'));
            $this->assertSame(['reasoning_effort' => 'xhigh'], $resolver->resolve($deepseek, 'xhigh'));
            $large = $this->modelRef('mistral', 'mistral-large-4');
            $this->assertSame([], $resolver->resolve($large, 'off'));
            $this->assertSame([], $resolver->resolve($large, 'max'));
            $this->assertSame(['reasoning_effort' => 'medium'], $resolver->resolve($large, 'medium'));
            foreach (array_keys($settings['providers']['mistral']['models']) as $id) {
                $ref = $this->modelRef('mistral', $id);
                $this->assertSame(['reasoning_effort' => 'low'], $resolver->resolve($ref, 'low'));
                $this->assertSame(['reasoning_effort' => 'high'], $resolver->resolve($ref, 'high'));
                $this->assertSame([], $resolver->resolve($ref, 'minimal'));
            }
        } finally {
            TestDirectoryIsolation::removeDirectory($home);
        }
    }

    public function testBundledOpenCodeGoMapsOnlyAdvertisedEffortLevels(): void
    {
        $home = TestDirectoryIsolation::createProjectTempDir('go-reasoning-catalog');
        try {
            $catalog = new AiCatalog(\dirname(__DIR__, 3).'/config/ai-catalog.yaml', $home);
            $settings = $catalog->loadProviders()['ai'];
            $settings['providers']['opencode-go']['enabled'] = true;
            $resolver = new ReasoningOptionsResolver(new HatfieldModelCatalog(AiConfig::fromArray($settings)));

            $this->assertSame(['thinking' => ['type' => 'enabled'], 'reasoning_effort' => 'low'], $resolver->resolve($this->modelRef('opencode-go', 'deepseek-v4.1-flash'), 'low'));
            $this->assertSame(['thinking' => ['type' => 'disabled']], $resolver->resolve($this->modelRef('opencode-go', 'deepseek-v4.1-flash'), 'off'));
            $this->assertSame([], $resolver->resolve($this->modelRef('opencode-go', 'deepseek-v4.1-flash'), 'medium'));
            $this->assertSame(['thinking' => ['type' => 'enabled'], 'reasoning_effort' => 'max'], $resolver->resolve($this->modelRef('opencode-go', 'deepseek-v4.1-flash'), 'max'));
            $this->assertSame(['reasoning' => ['effort' => 'high', 'summary' => 'auto']], $resolver->resolve($this->modelRef('opencode-go', 'muse-spark-1.3-contributor'), 'high'));
            $this->assertSame(['reasoning_effort' => 'xhigh'], $resolver->resolve($this->modelRef('opencode-go', 'space-bunny-free'), 'xhigh'));
            $this->assertSame([], $resolver->resolve($this->modelRef('opencode-go', 'longcat-2.5-preview-free'), 'high'));
        } finally {
            TestDirectoryIsolation::removeDirectory($home);
        }
    }

    public function testBundledGpt61SolUsesSupportedCodexEfforts(): void
    {
        $home = TestDirectoryIsolation::createProjectTempDir('codex-reasoning-catalog');
        try {
            $catalog = new AiCatalog(\dirname(__DIR__, 3).'/config/ai-catalog.yaml', $home);
            $settings = $catalog->loadProviders()['ai'];
            $settings['providers']['openai-codex']['enabled'] = true;
            $resolver = new ReasoningOptionsResolver(new HatfieldModelCatalog(AiConfig::fromArray($settings)));
            $model = $this->modelRef('openai-codex', 'gpt-6.1-sol');

            $this->assertSame([], $resolver->resolve($model, 'off'));
            $this->assertSame([], $resolver->resolve($model, 'minimal'));
            $this->assertSame(['reasoning' => ['effort' => 'low', 'summary' => 'auto']], $resolver->resolve($model, 'low'));
            $this->assertSame(['reasoning' => ['effort' => 'max', 'summary' => 'auto']], $resolver->resolve($model, 'max'));
        } finally {
            TestDirectoryIsolation::removeDirectory($home);
        }
    }

    // ── Off / invalid levels ──────────────────────────────────────────────

    public function testOffLevelReturnsEmpty(): void
    {
        $provider = $this->provider('test', $this->model([
            'reasoning' => true,
            'thinkingLevelMap' => ['medium' => 'medium'],
        ]));

        $resolver = $this->resolverForProviders(['test' => $provider]);
        $result = $resolver->resolve($this->modelRef('test', 'test-model'), 'off');

        $this->assertSame([], $result);
    }

    public function testUnknownLevelReturnsEmpty(): void
    {
        $provider = $this->provider('test', $this->model([
            'reasoning' => true,
            'thinkingLevelMap' => ['medium' => 'medium'],
        ]));

        $resolver = $this->resolverForProviders(['test' => $provider]);
        $result = $resolver->resolve($this->modelRef('test', 'test-model'), 'super-extreme');

        $this->assertSame([], $result);
    }

    // ── Non-reasoning models ──────────────────────────────────────────────

    public function testNonReasoningModelReturnsEmpty(): void
    {
        $provider = $this->provider('llama_cpp', $this->model([
            'id' => 'flash',
            'reasoning' => false,
            'thinkingLevelMap' => [],
        ]));

        $resolver = $this->resolverForProviders(['llama_cpp' => $provider]);
        $result = $resolver->resolve($this->modelRef('llama_cpp', 'flash'), 'high');

        $this->assertSame([], $result);
    }

    public function testNonNullReasoningModelReturnsOptions(): void
    {
        $provider = $this->provider('deepseek', $this->model([
            'id' => 'deepseek-v4-pro',
            'reasoning' => true,
            'thinkingLevelMap' => [
                'minimal' => 'high',
                'low' => 'high',
                'medium' => 'high',
                'high' => 'high',
                'xhigh' => 'max',
            ],
        ]));

        $resolver = $this->resolverForProviders(['deepseek' => $provider]);
        $result = $resolver->resolve($this->modelRef('deepseek', 'deepseek-v4-pro'), 'medium');

        $this->assertSame(['reasoning_effort' => 'high'], $result);
    }

    // ── Missing / empty / null map ────────────────────────────────────────

    public function testEmptyThinkingLevelMapReturnsEmpty(): void
    {
        $provider = $this->provider('test', $this->model([
            'reasoning' => true,
            'thinkingLevelMap' => [],
        ]));

        $resolver = $this->resolverForProviders(['test' => $provider]);
        $result = $resolver->resolve($this->modelRef('test', 'test-model'), 'high');

        $this->assertSame([], $result);
    }

    public function testLevelNotInMapReturnsEmpty(): void
    {
        $provider = $this->provider('test', $this->model([
            'reasoning' => true,
            'thinkingLevelMap' => ['low' => 'low'],
        ]));

        $resolver = $this->resolverForProviders(['test' => $provider]);
        $result = $resolver->resolve($this->modelRef('test', 'test-model'), 'high');

        $this->assertSame([], $result);
    }

    public function testNullMapValueReturnsEmpty(): void
    {
        $provider = $this->provider('test', $this->model([
            'reasoning' => true,
            'thinkingLevelMap' => ['medium' => null],
        ]));

        $resolver = $this->resolverForProviders(['test' => $provider]);
        $result = $resolver->resolve($this->modelRef('test', 'test-model'), 'medium');

        $this->assertSame([], $result);
    }

    // ── Missing model ─────────────────────────────────────────────────────

    public function testUnknownModelReturnsEmpty(): void
    {
        $resolver = $this->resolverForProviders([]);
        $result = $resolver->resolve(new AiModelReference('nobody', 'nothing'), 'high');

        $this->assertSame([], $result);
    }

    public function testDisabledProviderReturnsEmpty(): void
    {
        $provider = new AiProviderConfig(
            id: 'deepseek',
            enabled: false,
            baseUrl: 'https://api.deepseek.com',
            models: [
                'deepseek-v4-pro' => $this->model([
                    'id' => 'deepseek-v4-pro',
                    'reasoning' => true,
                    'thinkingLevelMap' => ['medium' => 'high'],
                ]),
            ],
        );

        $resolver = $this->resolverForProviders(['deepseek' => $provider]);
        $result = $resolver->resolve($this->modelRef('deepseek', 'deepseek-v4-pro'), 'medium');

        $this->assertSame([], $result);
    }

    // ── Default OpenAI-style: reasoning_effort ────────────────────────────

    public function testOpenAiCompatibleEmitsReasoningEffort(): void
    {
        $provider = $this->provider('deepseek', $this->model([
            'id' => 'deepseek-v4-pro',
            'reasoning' => true,
            'thinkingLevelMap' => [
                'minimal' => 'high',
                'low' => 'high',
                'medium' => 'high',
                'high' => 'high',
                'xhigh' => 'max',
            ],
        ]));

        $resolver = $this->resolverForProviders(['deepseek' => $provider]);

        $this->assertSame(['reasoning_effort' => 'high'], $resolver->resolve($this->modelRef('deepseek', 'deepseek-v4-pro'), 'minimal'));
        $this->assertSame(['reasoning_effort' => 'high'], $resolver->resolve($this->modelRef('deepseek', 'deepseek-v4-pro'), 'low'));
        $this->assertSame(['reasoning_effort' => 'high'], $resolver->resolve($this->modelRef('deepseek', 'deepseek-v4-pro'), 'medium'));
        $this->assertSame(['reasoning_effort' => 'high'], $resolver->resolve($this->modelRef('deepseek', 'deepseek-v4-pro'), 'high'));
        $this->assertSame(['reasoning_effort' => 'max'], $resolver->resolve($this->modelRef('deepseek', 'deepseek-v4-pro'), 'xhigh'));
    }

    // ── z.ai: thinking.type + clear_thinking ───────────────────────────────

    public function testZaiEmitsThinkingTypeForAllNonOffLevels(): void
    {
        $provider = $this->provider(
            'zai',
            $this->model([
                'id' => 'glm-5.1',
                'reasoning' => true,
                'thinkingLevelMap' => [
                    'minimal' => 'enabled',
                    'low' => 'enabled',
                    'medium' => 'enabled',
                    'high' => 'enabled',
                    'xhigh' => 'enabled',
                ],
            ]),
            new AiCompatibility(
                supportsReasoningEffort: false,
                supportsReasoningEffortExplicit: true,
                thinkingFormat: 'zai',
            ),
        );

        $resolver = $this->resolverForProviders(['zai' => $provider]);

        $expected = ['thinking' => ['type' => 'enabled', 'clear_thinking' => false]];

        $this->assertSame($expected, $resolver->resolve($this->modelRef('zai', 'glm-5.1'), 'minimal'));
        $this->assertSame($expected, $resolver->resolve($this->modelRef('zai', 'glm-5.1'), 'low'));
        $this->assertSame($expected, $resolver->resolve($this->modelRef('zai', 'glm-5.1'), 'medium'));
        $this->assertSame($expected, $resolver->resolve($this->modelRef('zai', 'glm-5.1'), 'high'));
        $this->assertSame($expected, $resolver->resolve($this->modelRef('zai', 'glm-5.1'), 'xhigh'));
    }

    public function testZaiOffLevelEmitsThinkingDisabled(): void
    {
        $provider = $this->provider(
            'zai',
            $this->model([
                'id' => 'glm-5.1',
                'reasoning' => true,
                'thinkingLevelMap' => ['medium' => 'enabled'],
            ]),
            new AiCompatibility(
                supportsReasoningEffort: false,
                supportsReasoningEffortExplicit: true,
                thinkingFormat: 'zai',
            ),
        );

        $resolver = $this->resolverForProviders(['zai' => $provider]);
        $result = $resolver->resolve($this->modelRef('zai', 'glm-5.1'), 'off');

        $this->assertSame(['thinking' => ['type' => 'disabled']], $result);
    }

    public function testGlm52EmitsThinkingAndReasoningEffortWhenModelOverridesProvider(): void
    {
        $model = new AiModelDefinition(
            id: 'glm-5.2',
            reasoning: true,
            thinkingLevelMap: [
                'minimal' => null,
                'low' => 'high',
                'medium' => 'high',
                'high' => 'high',
                'xhigh' => 'max',
            ],
            compatibility: new AiCompatibility(
                supportsReasoningEffort: true,
                supportsReasoningEffortExplicit: true,
                zaiToolStream: true,
            ),
        );

        $provider = new AiProviderConfig(
            id: 'zai',
            enabled: true,
            baseUrl: 'https://api.z.ai/api/coding/paas/v4',
            compatibility: new AiCompatibility(
                supportsReasoningEffort: false,
                supportsReasoningEffortExplicit: true,
                thinkingFormat: 'zai',
            ),
            models: ['glm-5.2' => $model],
        );

        $resolver = $this->resolverForProviders(['zai' => $provider]);

        $this->assertSame([], $resolver->resolve($this->modelRef('zai', 'glm-5.2'), 'minimal'));
        $this->assertSame(
            [
                'thinking' => ['type' => 'enabled', 'clear_thinking' => false],
                'reasoning_effort' => 'high',
            ],
            $resolver->resolve($this->modelRef('zai', 'glm-5.2'), 'low'),
        );
        $this->assertSame(
            [
                'thinking' => ['type' => 'enabled', 'clear_thinking' => false],
                'reasoning_effort' => 'max',
            ],
            $resolver->resolve($this->modelRef('zai', 'glm-5.2'), 'xhigh'),
        );
    }

    public function testZaiModelWithOnlyZaiToolStreamUsesProviderReasoningEffortFalse(): void
    {
        $model = new AiModelDefinition(
            id: 'glm-5.1',
            reasoning: true,
            thinkingLevelMap: [
                'minimal' => 'enabled',
                'low' => 'enabled',
                'medium' => 'enabled',
                'high' => 'enabled',
                'xhigh' => 'enabled',
            ],
            compatibility: new AiCompatibility(zaiToolStream: true),
        );

        $provider = new AiProviderConfig(
            id: 'zai',
            enabled: true,
            baseUrl: 'https://api.z.ai/api/coding/paas/v4',
            compatibility: new AiCompatibility(
                supportsReasoningEffort: false,
                supportsReasoningEffortExplicit: true,
                thinkingFormat: 'zai',
            ),
            models: ['glm-5.1' => $model],
        );

        $resolver = $this->resolverForProviders(['zai' => $provider]);
        $result = $resolver->resolve($this->modelRef('zai', 'glm-5.1'), 'medium');

        $this->assertSame(
            ['thinking' => ['type' => 'enabled', 'clear_thinking' => false]],
            $result,
        );
        $this->assertArrayNotHasKey('reasoning_effort', $result);
    }

    // ── Forced thinking: "off" cannot disable thinking ────────────────────

    public function testForcedThinkingZaiModelNeverDisablesThinking(): void
    {
        $provider = $this->provider(
            'zai',
            $this->model([
                'id' => 'glm-5.4',
                'thinkingLevelMap' => ['low' => 'low', 'high' => 'high', 'max' => 'max'],
                'compatibility' => new AiCompatibility(
                    supportsReasoningEffort: true,
                    supportsReasoningEffortExplicit: true,
                    zaiToolStream: true,
                    forcedThinking: true,
                ),
            ]),
            new AiCompatibility(
                supportsReasoningEffort: false,
                supportsReasoningEffortExplicit: true,
                thinkingFormat: 'zai',
            ),
        );

        $resolver = $this->resolverForProviders(['zai' => $provider]);
        $ref = $this->modelRef('zai', 'glm-5.4');

        // "off" runs at the lowest level instead of disabling thinking.
        $this->assertSame(
            ['thinking' => ['type' => 'enabled', 'clear_thinking' => false], 'reasoning_effort' => 'low'],
            $resolver->resolve($ref, 'off'),
        );
        $this->assertSame(
            ['thinking' => ['type' => 'enabled', 'clear_thinking' => false], 'reasoning_effort' => 'max'],
            $resolver->resolve($ref, 'max'),
        );
        // The resolver still maps exactly the level it is given; unsupported levels are clamped upstream.
        $this->assertSame([], $resolver->resolve($ref, 'medium'));
    }

    public function testForcedThinkingFlagOnTheProviderSkipsLevelsThatSendNoOption(): void
    {
        $provider = $this->provider(
            'zai',
            $this->model([
                'id' => 'glm-5.4',
                'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'high' => 'high'],
                'compatibility' => new AiCompatibility(supportsReasoningEffort: true, supportsReasoningEffortExplicit: true),
            ]),
            new AiCompatibility(
                supportsReasoningEffort: false,
                supportsReasoningEffortExplicit: true,
                thinkingFormat: 'zai',
                forcedThinking: true,
            ),
        );

        $resolver = $this->resolverForProviders(['zai' => $provider]);
        $ref = $this->modelRef('zai', 'glm-5.4');

        $this->assertSame(
            ['thinking' => ['type' => 'enabled', 'clear_thinking' => false], 'reasoning_effort' => 'low'],
            $resolver->resolve($ref, 'off'),
        );
        $this->assertSame([], $resolver->resolve($ref, 'minimal'));
    }

    public function testForcedThinkingOffSendsTheLowestLevelKeyNotTheFirstDeclaredValue(): void
    {
        $provider = $this->provider(
            'zai',
            $this->model([
                'id' => 'glm-5.4',
                // Declared out of level order, with a value ("low") that is not a level the model offers.
                'thinkingLevelMap' => ['high' => 'high', 'medium' => 'low'],
                'compatibility' => new AiCompatibility(supportsReasoningEffort: true, supportsReasoningEffortExplicit: true, forcedThinking: true),
            ]),
            new AiCompatibility(
                supportsReasoningEffort: false,
                supportsReasoningEffortExplicit: true,
                thinkingFormat: 'zai',
            ),
        );

        $resolver = $this->resolverForProviders(['zai' => $provider]);
        $ref = $this->modelRef('zai', 'glm-5.4');

        $this->assertSame(
            ['thinking' => ['type' => 'enabled', 'clear_thinking' => false], 'reasoning_effort' => 'low'],
            $resolver->resolve($ref, 'off'),
        );
    }

    public function testForcedThinkingModelWithoutExplicitLevelsSendsNoOptionForOff(): void
    {
        $provider = $this->provider(
            'zai',
            $this->model([
                'id' => 'glm-5.4',
                'thinkingLevelMap' => ['off' => null],
                'compatibility' => new AiCompatibility(forcedThinking: true),
            ]),
            new AiCompatibility(
                supportsReasoningEffort: false,
                supportsReasoningEffortExplicit: true,
                thinkingFormat: 'zai',
            ),
        );

        $resolver = $this->resolverForProviders(['zai' => $provider]);

        $this->assertSame([], $resolver->resolve($this->modelRef('zai', 'glm-5.4'), 'off'));
    }

    public function testBundledZaiGlmModelsAreForcedThinking(): void
    {
        $home = TestDirectoryIsolation::createProjectTempDir('zai-forced-thinking-catalog');
        try {
            $catalog = new AiCatalog(\dirname(__DIR__, 3).'/config/ai-catalog.yaml', $home);
            $settings = $catalog->loadProviders()['ai'];
            $settings['providers']['zai']['enabled'] = true;
            $settings['providers']['mistral']['enabled'] = true;
            $models = new HatfieldModelCatalog(AiConfig::fromArray($settings));

            foreach (['glm-5.3', 'glm-5.3-flash', 'glm-5.4'] as $id) {
                $this->assertTrue($models->hasForcedThinking($this->modelRef('zai', $id)), $id);
            }
            // GLM 5.3 hosted by Mistral is a different offering: its "off" comes from the map.
            $this->assertFalse($models->hasForcedThinking($this->modelRef('mistral', 'zai-glm-5-3')));
        } finally {
            TestDirectoryIsolation::removeDirectory($home);
        }
    }

    // ── DeepSeek: thinking.type + reasoning_effort ─────────────────────

    public function testDeepseekEmitsThinkingTypeWithReasoningEffort(): void
    {
        $provider = $this->provider(
            'deepseek',
            $this->model([
                'id' => 'deepseek-v4-pro',
                'reasoning' => true,
                'thinkingLevelMap' => [
                    'minimal' => 'high',
                    'low' => 'high',
                    'medium' => 'high',
                    'high' => 'high',
                    'xhigh' => 'max',
                ],
            ]),
            new AiCompatibility(
                supportsReasoningEffort: true,
                thinkingFormat: 'deepseek',
            ),
        );

        $resolver = $this->resolverForProviders(['deepseek' => $provider]);

        // medium → mapped to 'high'
        $this->assertSame(
            ['thinking' => ['type' => 'enabled'], 'reasoning_effort' => 'high'],
            $resolver->resolve($this->modelRef('deepseek', 'deepseek-v4-pro'), 'medium'),
        );

        // xhigh → mapped to 'max'
        $this->assertSame(
            ['thinking' => ['type' => 'enabled'], 'reasoning_effort' => 'max'],
            $resolver->resolve($this->modelRef('deepseek', 'deepseek-v4-pro'), 'xhigh'),
        );
    }

    public function testDeepseekWithoutReasoningEffortOnlyEmitsThinkingType(): void
    {
        $provider = $this->provider(
            'deepseek',
            $this->model([
                'id' => 'deepseek-v4-pro',
                'reasoning' => true,
                'thinkingLevelMap' => ['medium' => 'high'],
            ]),
            new AiCompatibility(
                supportsReasoningEffort: false,
                thinkingFormat: 'deepseek',
            ),
        );

        $resolver = $this->resolverForProviders(['deepseek' => $provider]);

        $this->assertSame(
            ['thinking' => ['type' => 'enabled']],
            $resolver->resolve($this->modelRef('deepseek', 'deepseek-v4-pro'), 'medium'),
        );
    }

    public function testDeepseekOffLevelDisablesThinking(): void
    {
        $provider = $this->provider(
            'deepseek',
            $this->model([
                'id' => 'deepseek-v4-pro',
                'reasoning' => true,
                'thinkingLevelMap' => ['medium' => 'high'],
            ]),
            new AiCompatibility(
                supportsReasoningEffort: true,
                thinkingFormat: 'deepseek',
            ),
        );

        $resolver = $this->resolverForProviders(['deepseek' => $provider]);
        $result = $resolver->resolve($this->modelRef('deepseek', 'deepseek-v4-pro'), 'off');

        $this->assertSame(['thinking' => ['type' => 'disabled']], $result);
    }

    // ── Codex: reasoning.effort (Responses API) ─────────────────────────

    public function testCodexEmitsReasoningEffortFormat(): void
    {
        $provider = $this->provider(
            'openai-codex',
            $this->model([
                'id' => 'gpt-5.5',
                'reasoning' => true,
                'thinkingLevelMap' => [
                    'minimal' => 'low',
                    'low' => 'low',
                    'medium' => 'medium',
                    'high' => 'high',
                    'xhigh' => 'xhigh',
                ],
            ]),
            new AiCompatibility(
                supportsReasoningEffort: false,
                thinkingFormat: 'chatgpt',
            ),
        );

        $resolver = $this->resolverForProviders(['openai-codex' => $provider]);

        $this->assertSame(
            ['reasoning' => ['effort' => 'medium', 'summary' => 'auto']],
            $resolver->resolve($this->modelRef('openai-codex', 'gpt-5.5'), 'medium'),
        );

        $this->assertSame(
            ['reasoning' => ['effort' => 'xhigh', 'summary' => 'auto']],
            $resolver->resolve($this->modelRef('openai-codex', 'gpt-5.5'), 'xhigh'),
        );
    }

    public function testCodexOffLevelReturnsEmpty(): void
    {
        $provider = $this->provider(
            'openai-codex',
            $this->model([
                'id' => 'gpt-5.5',
                'reasoning' => true,
                'thinkingLevelMap' => ['medium' => 'medium'],
            ]),
            new AiCompatibility(supportsReasoningEffort: false, thinkingFormat: 'chatgpt'),
        );

        $resolver = $this->resolverForProviders(['openai-codex' => $provider]);
        $result = $resolver->resolve($this->modelRef('openai-codex', 'gpt-5.5'), 'off');

        $this->assertSame([], $result);
    }

    // ── reasoning_effort is omitted when unsupported ──────────────────────

    public function testReasoningEffortOmittedWhenUnsupported(): void
    {
        $provider = $this->provider(
            'test',
            $this->model([
                'reasoning' => true,
                'thinkingLevelMap' => ['medium' => 'high'],
            ]),
            new AiCompatibility(supportsReasoningEffort: false),
        );

        $resolver = $this->resolverForProviders(['test' => $provider]);
        $result = $resolver->resolve($this->modelRef('test', 'test-model'), 'medium');

        // No supported mechanism (neither zai nor reasoning_effort)
        $this->assertSame([], $result);
    }

    // ── Model-level thinkingFormat override ───────────────────────────────

    public function testModelLevelThinkingFormatOverridesProvider(): void
    {
        $model = $this->model([
            'id' => 'special',
            'reasoning' => true,
            'thinkingLevelMap' => ['medium' => 'enabled'],
        ]);

        // Model-level compat overrides provider thinkingFormat
        $provider = new AiProviderConfig(
            id: 'test',
            enabled: true,
            baseUrl: 'https://example.com',
            compatibility: new AiCompatibility(
                supportsReasoningEffort: false,
                thinkingFormat: null, // no thinking format at provider
            ),
            models: ['special' => $model],
        );

        // Use reflection or an anonymous class to inject model-level compat
        // We construct a different model with enough compat
        $modelWithZai = new AiModelDefinition(
            id: 'special',
            reasoning: true,
            thinkingLevelMap: ['medium' => 'enabled'],
            compatibility: new AiCompatibility(thinkingFormat: 'zai'),
        );

        $providerWithModelZai = new AiProviderConfig(
            id: 'test',
            enabled: true,
            baseUrl: 'https://example.com',
            compatibility: new AiCompatibility(supportsReasoningEffort: false, thinkingFormat: null),
            models: ['special' => $modelWithZai],
        );

        $resolver = $this->resolverForProviders(['test' => $providerWithModelZai]);
        $result = $resolver->resolve($this->modelRef('test', 'special'), 'medium');

        // Model says zai → thinking.type enabled
        $this->assertSame(['thinking' => ['type' => 'enabled', 'clear_thinking' => false]], $result);
    }

    // ── llama.cpp flash (reasoning: false) ────────────────────────────────

    public function testLlamaCppFlashProducesNoOptions(): void
    {
        $provider = $this->provider('llama_cpp', $this->model([
            'id' => 'flash',
            'reasoning' => false,
            'thinkingLevelMap' => [],
        ]));

        $resolver = $this->resolverForProviders(['llama_cpp' => $provider]);

        $this->assertSame([], $resolver->resolve($this->modelRef('llama_cpp', 'flash'), 'off'));
        $this->assertSame([], $resolver->resolve($this->modelRef('llama_cpp', 'flash'), 'medium'));
        $this->assertSame([], $resolver->resolve($this->modelRef('llama_cpp', 'flash'), 'xhigh'));
    }

    public function testLlamaCppThinkingFormatOffStillReturnsEmptyFromSharedResolver(): void
    {
        // Shared ReasoningOptionsResolver must not invent llama.cpp disable options for
        // session/default off. Explicit Dropper off is handled by ConfiguredModelAgentRunner.
        $provider = $this->provider(
            'llama_cpp',
            $this->model([
                'id' => 'flash',
                'reasoning' => true,
                'thinkingLevelMap' => [],
            ]),
            new AiCompatibility(thinkingFormat: 'llama_cpp'),
        );

        $resolver = $this->resolverForProviders(['llama_cpp' => $provider]);

        $this->assertSame([], $resolver->resolve($this->modelRef('llama_cpp', 'flash'), 'off'));
    }

    // ── Case insensitivity ────────────────────────────────────────────────

    public function testLevelIsCaseInsensitive(): void
    {
        $provider = $this->provider('deepseek', $this->model([
            'id' => 'deepseek-v4-pro',
            'reasoning' => true,
            'thinkingLevelMap' => ['medium' => 'high'],
        ]));

        $resolver = $this->resolverForProviders(['deepseek' => $provider]);

        $this->assertSame(
            ['reasoning_effort' => 'high'],
            $resolver->resolve($this->modelRef('deepseek', 'deepseek-v4-pro'), 'MEDIUM'),
        );
    }

    public function testProviderWithoutCompatibilityDefaultsReasoningEffort(): void
    {
        $provider = $this->provider('openai', $this->model([
            'id' => 'gpt-test',
            'reasoning' => true,
            'thinkingLevelMap' => ['medium' => 'high'],
        ]), null);

        $resolver = $this->resolverForProviders(['openai' => $provider]);

        $this->assertSame(
            ['reasoning_effort' => 'high'],
            $resolver->resolve($this->modelRef('openai', 'gpt-test'), 'medium'),
        );
    }

    public function testCodexMaxLevelMapsToReasoningEffort(): void
    {
        $provider = $this->provider(
            'openai-codex',
            $this->model([
                'id' => 'gpt-5.6-luna',
                'reasoning' => true,
                'thinkingLevelMap' => [
                    'minimal' => 'low',
                    'low' => 'low',
                    'medium' => 'medium',
                    'high' => 'high',
                    'xhigh' => 'xhigh',
                    'max' => 'max',
                ],
            ]),
            new AiCompatibility(
                supportsReasoningEffort: false,
                thinkingFormat: 'chatgpt',
            ),
        );

        $resolver = $this->resolverForProviders(['openai-codex' => $provider]);

        $this->assertSame(
            ['reasoning' => ['effort' => 'max', 'summary' => 'auto']],
            $resolver->resolve($this->modelRef('openai-codex', 'gpt-5.6-luna'), 'max'),
        );
    }

    public function testZaiMaxLevelEmitsThinkingAndReasoningEffort(): void
    {
        $model = new AiModelDefinition(
            id: 'glm-5.2',
            reasoning: true,
            thinkingLevelMap: [
                'minimal' => null,
                'low' => 'high',
                'medium' => 'high',
                'high' => 'high',
                'xhigh' => 'max',
                'max' => 'max',
            ],
            compatibility: new AiCompatibility(
                supportsReasoningEffort: true,
                supportsReasoningEffortExplicit: true,
                zaiToolStream: true,
            ),
        );

        $provider = new AiProviderConfig(
            id: 'zai',
            enabled: true,
            baseUrl: 'https://api.z.ai/api/coding/paas/v4',
            compatibility: new AiCompatibility(
                supportsReasoningEffort: false,
                supportsReasoningEffortExplicit: true,
                thinkingFormat: 'zai',
            ),
            models: ['glm-5.2' => $model],
        );

        $resolver = $this->resolverForProviders(['zai' => $provider]);

        $this->assertSame(
            [
                'thinking' => ['type' => 'enabled', 'clear_thinking' => false],
                'reasoning_effort' => 'max',
            ],
            $resolver->resolve($this->modelRef('zai', 'glm-5.2'), 'max'),
        );
    }

    // ── Helpers ───────────────────────────────────────────────────────────

    private function resolverForProviders(array $providers): ReasoningOptionsResolver
    {
        $aiConfig = new AiConfig(
            defaultModel: 'test/test-model',
            defaultReasoning: 'medium',
            providers: $providers,
        );

        return new ReasoningOptionsResolver(new HatfieldModelCatalog($aiConfig));
    }

    private function modelRef(string $providerId, string $modelName): AiModelReference
    {
        return new AiModelReference($providerId, $modelName);
    }

    private function model(array $overrides = []): AiModelDefinition
    {
        return new AiModelDefinition(
            id: $overrides['id'] ?? 'test-model',
            reasoning: $overrides['reasoning'] ?? true,
            thinkingLevelMap: $overrides['thinkingLevelMap'] ?? [
                'minimal' => 'low',
                'low' => 'medium',
                'medium' => 'medium',
                'high' => 'high',
                'xhigh' => 'max',
            ],
            compatibility: $overrides['compatibility'] ?? null,
            name: $overrides['name'] ?? null,
            contextWindow: $overrides['contextWindow'] ?? null,
            input: $overrides['input'] ?? [],
            toolCalling: $overrides['toolCalling'] ?? false,
        );
    }

    private function provider(string $id, AiModelDefinition $model, ?AiCompatibility $compat = null): AiProviderConfig
    {
        return new AiProviderConfig(
            id: $id,
            enabled: true,
            baseUrl: 'https://example.com',
            compatibility: $compat,
            models: [$model->id => $model],
        );
    }
}
