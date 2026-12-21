<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Acp;

use Ineersa\AcpSdk\Schema\SessionConfigOption\Select;
use Ineersa\AcpSdk\Schema\SessionConfigOptionCategory;
use Ineersa\AcpSdk\Schema\SessionConfigSelectOption;
use Ineersa\CodingAgent\Acp\AcpConfigOptionMapper;
use Ineersa\CodingAgent\Config\Ai\AiConfig;
use Ineersa\CodingAgent\Config\Ai\AiModelReference;
use Ineersa\CodingAgent\Config\Ai\HatfieldModelCatalog;
use Ineersa\CodingAgent\Config\AppConfig;
use Ineersa\CodingAgent\Config\LoggingConfig;
use Ineersa\CodingAgent\Config\ModelResolver;
use Ineersa\CodingAgent\Config\ModelSelectionService;
use Ineersa\CodingAgent\Config\ReasoningOptionsResolver;
use Ineersa\CodingAgent\Config\SettingsOverrideWriter;
use Ineersa\CodingAgent\Config\SettingsPathResolver;
use Ineersa\CodingAgent\Config\TuiConfig;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\CodingAgent\Tests\TestCase\PerMethodIsolatedKernelTestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\PropertyAccess\PropertyAccess;

/**
 * The two session config options of an ACP session as a client is shown them: the models of the picker, and the
 * efforts of the session's model, each with what the session runs on now.
 */
final class AcpConfigOptionMapperTest extends PerMethodIsolatedKernelTestCase
{
    private string $tempDir = '';

    protected function tearDown(): void
    {
        // Set only once a mapper was built: a test that failed before left no directory.
        if ('' !== $this->tempDir) {
            TestDirectoryIsolation::removeDirectory($this->tempDir);
        }
        parent::tearDown();
    }

    public function testTheOptionsAreTheModelsOfThePickerAndTheEffortsOfTheSessionModel(): void
    {
        $sessionId = $this->store()->createSession(
            draft: true,
            model: new AiModelReference('deepseek', 'deepseek-v4-pro'),
            reasoning: 'high',
        );

        $options = $this->mapper()->for($sessionId);

        $this->assertCount(2, $options);
        $model = $this->select($options[0]);
        $effort = $this->select($options[1]);

        // The ids the Hatfield 360 chat reads, each in its ACP category.
        $this->assertSame([AcpConfigOptionMapper::MODEL, AcpConfigOptionMapper::EFFORT], [$model->id, $effort->id]);
        $this->assertSame([SessionConfigOptionCategory::Model, SessionConfigOptionCategory::ThoughtLevel], [$model->category, $effort->category]);

        // Every model the picker offers, the favorite first, each named as the picker names it.
        $this->assertSame('deepseek/deepseek-v4-pro', $model->currentValue);
        $this->assertSame(['deepseek/deepseek-v4-flash', 'deepseek/deepseek-v4-pro'], $this->values($model));
        $this->assertSame($this->values($model), array_map(static fn (SessionConfigSelectOption $option): string => $option->name, $model->options));

        // Every level of the session's model, "off" first, each named as the picker names it.
        $this->assertSame('high', $effort->currentValue);
        $this->assertSame(['off', 'minimal', 'low', 'medium', 'high', 'xhigh'], $this->values($effort));
        $this->assertSame($this->values($effort), array_map(static fn (SessionConfigSelectOption $option): string => $option->name, $effort->options));
    }

    public function testASessionOnAModelWithoutThinkingLevelsIsOfferedOffAlone(): void
    {
        // The row names a level this model does not have: the model runs at "off", and that is what is shown.
        $sessionId = $this->store()->createSession(
            draft: true,
            model: new AiModelReference('deepseek', 'deepseek-v4-flash'),
            reasoning: 'xhigh',
        );

        [$model, $effort] = $this->mapper()->for($sessionId);

        $this->assertSame('deepseek/deepseek-v4-flash', $this->select($model)->currentValue);
        $this->assertSame('off', $this->select($effort)->currentValue);
        $this->assertSame(['off'], $this->values($this->select($effort)));
    }

    public function testASessionWhoseStoredModelIsNotOfferedIsShownOnTheModelItRunsOn(): void
    {
        // Neither the stored model nor a stored level the resolver knows: what the session runs on is shown.
        $sessionId = $this->store()->createSession(draft: true, model: new AiModelReference('deepseek', 'removed'), reasoning: 'max');

        [$model, $effort] = $this->mapper()->for($sessionId);

        $this->assertSame('deepseek/deepseek-v4-pro', $this->select($model)->currentValue);
        $this->assertNotContains('deepseek/removed', $this->values($this->select($model)));
        $this->assertSame('xhigh', $this->select($effort)->currentValue);
    }

    public function testAModelThatAlwaysThinksIsOfferedItsLevelsAndNeverOff(): void
    {
        $aiData = $this->aiData();
        $aiData['providers']['thinker'] = [
            'type' => 'generic',
            'enabled' => true,
            'base_url' => 'https://thinker.invalid',
            'completions_path' => '/chat/completions',
            'compatibility' => ['forced_thinking' => true],
            'models' => ['always' => [
                'name' => 'Always',
                'input' => ['text'],
                'reasoning' => true,
                'thinking_level_map' => ['low' => 'low', 'high' => 'high'],
            ]],
        ];
        // The row names "off", which this model cannot run at: it runs at its lowest level.
        $sessionId = $this->store()->createSession(draft: true, model: new AiModelReference('thinker', 'always'), reasoning: 'off');

        [$model, $effort] = $this->mapper($aiData)->for($sessionId);

        $this->assertSame('thinker/always', $this->select($model)->currentValue);
        $this->assertSame(['low', 'high'], $this->values($this->select($effort)));
        $this->assertSame('low', $this->select($effort)->currentValue);
    }

    public function testAModelThatAlwaysThinksIsOfferedTheLevelsItsClampKeepsIncludingOneThatSendsNoOption(): void
    {
        $aiData = $this->aiData();
        $aiData['providers']['thinker'] = [
            'type' => 'generic',
            'enabled' => true,
            'base_url' => 'https://thinker.invalid',
            'completions_path' => '/chat/completions',
            'compatibility' => ['forced_thinking' => true, 'thinking_format' => 'zai'],
            'models' => ['bounded' => [
                'name' => 'Bounded',
                'input' => ['text'],
                'reasoning' => true,
                'thinking_level_map' => ['minimal' => null, 'low' => 'low', 'high' => 'high'],
            ]],
        ];
        // The session runs at "minimal", a level of the map that sends no option.
        $sessionId = $this->store()->createSession(draft: true, model: new AiModelReference('thinker', 'bounded'), reasoning: 'minimal');

        [, $effort] = $this->mapper($aiData)->for($sessionId);

        $this->assertSame(['minimal', 'low', 'high'], $this->values($this->select($effort)));
        $this->assertSame('minimal', $this->select($effort)->currentValue);
        // "minimal" leaves the effort to the provider; "low", which was shown in its place, asks for one.
        $this->assertSame([], $this->requestOptions($aiData, new AiModelReference('thinker', 'bounded'), 'minimal'));
        $this->assertSame(['thinking' => ['type' => 'enabled', 'clear_thinking' => false], 'reasoning_effort' => 'low'], $this->requestOptions($aiData, new AiModelReference('thinker', 'bounded'), 'low'));
    }

    public function testAModelWithoutDeclaredLevelsIsOfferedEveryLevelAndShownAtTheOneItRunsAt(): void
    {
        // A map is the only way Hatfield has to tell a model an effort: whatever level is stored, the request sends
        // none, and "off" alone is sent as thinking disabled. So the session runs at the level it stores, and to
        // show another one would make setting it a change of execution.
        $aiData = $this->aiData();
        $aiData['providers']['deepseek']['compatibility'] = ['thinking_format' => 'zai'];
        $aiData['providers']['deepseek']['models']['deepseek-v4-bare'] = ['name' => 'DeepSeek V4 Bare', 'input' => ['text'], 'reasoning' => true];
        $sessionId = $this->store()->createSession(draft: true, model: new AiModelReference('deepseek', 'deepseek-v4-bare'), reasoning: 'medium');

        [, $effort] = $this->mapper($aiData)->for($sessionId);

        $this->assertSame('medium', $this->select($effort)->currentValue);
        $this->assertSame(['off', 'minimal', 'low', 'medium', 'high', 'xhigh', 'max'], $this->values($this->select($effort)));
        // What the model is asked for the level shown, and for "off": the execution a wrong "off" would have hidden.
        $this->assertSame([], $this->requestOptions($aiData, new AiModelReference('deepseek', 'deepseek-v4-bare'), 'medium'));
        $this->assertSame(['thinking' => ['type' => 'disabled']], $this->requestOptions($aiData, new AiModelReference('deepseek', 'deepseek-v4-bare'), 'off'));
    }

    public function testAModelThatDeclaresLevelsButDoesNotThinkIsOfferedOffAlone(): void
    {
        // A map of levels under a definition that says the model does not think: none of them can be set.
        $aiData = $this->aiData();
        $aiData['providers']['deepseek']['models']['deepseek-v4-silent'] = [
            'name' => 'DeepSeek V4 Silent',
            'input' => ['text'],
            'reasoning' => false,
            'thinking_level_map' => ['low' => 'low', 'high' => 'high'],
        ];
        $sessionId = $this->store()->createSession(draft: true, model: new AiModelReference('deepseek', 'deepseek-v4-silent'), reasoning: 'high');

        [, $effort] = $this->mapper($aiData)->for($sessionId);

        $this->assertSame(['off'], $this->values($this->select($effort)));
        $this->assertSame('off', $this->select($effort)->currentValue);
    }

    private function select(mixed $option): Select
    {
        $this->assertInstanceOf(Select::class, $option);

        return $option;
    }

    private function values(Select $select): array
    {
        return array_map(static fn (SessionConfigSelectOption $option): string => $option->value, $select->options);
    }

    /** The mapper over the models given, on the session store of the container; its home is an owned directory. */
    private function mapper(?array $aiData = null): AcpConfigOptionMapper
    {
        $ai = AiConfig::optionalFromArray(['ai' => $aiData ?? $this->aiData()]);
        $appConfig = new AppConfig(
            tui: new TuiConfig(theme: 'default'),
            logging: new LoggingConfig(),
            ai: $ai,
            catalog: null !== $ai ? new HatfieldModelCatalog($ai) : null,
        );
        $this->tempDir = TestDirectoryIsolation::createProjectTempDir('acp-config-options', 0o750);
        $writer = new SettingsOverrideWriter(
            new SettingsPathResolver($this->tempDir, $this->tempDir.'/home'),
            PropertyAccess::createPropertyAccessor(),
            new Filesystem(),
        );

        $resolver = new ModelResolver($appConfig, $this->store(), new NullLogger());

        return new AcpConfigOptionMapper(
            new ModelSelectionService($appConfig, $resolver, $writer, $this->store()),
            $resolver,
        );
    }

    private function store(): HatfieldSessionStore
    {
        return self::getContainer()->get(HatfieldSessionStore::class);
    }

    /** The reasoning options a request of that level carries to the model. */
    private function requestOptions(array $aiData, AiModelReference $model, string $level): array
    {
        $ai = AiConfig::optionalFromArray(['ai' => $aiData]);

        return (new ReasoningOptionsResolver(new HatfieldModelCatalog($ai)))->resolve($model, $level);
    }

    /** Two models of one provider: one with thinking levels, the default, and one without, the favorite. */
    private function aiData(): array
    {
        return [
            'default_model' => 'deepseek/deepseek-v4-pro',
            'default_reasoning' => 'medium',
            'favorite_models' => ['deepseek/deepseek-v4-flash'],
            'providers' => [
                'deepseek' => [
                    'type' => 'generic',
                    'enabled' => true,
                    'base_url' => 'https://api.deepseek.com',
                    'completions_path' => '/chat/completions',
                    'models' => [
                        'deepseek-v4-pro' => [
                            'name' => 'DeepSeek V4 Pro',
                            'input' => ['text'],
                            'reasoning' => true,
                            'thinking_level_map' => ['minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'max'],
                        ],
                        'deepseek-v4-flash' => [
                            'name' => 'DeepSeek V4 Flash',
                            'input' => ['text'],
                            'reasoning' => false,
                        ],
                    ],
                ],
            ],
        ];
    }
}
