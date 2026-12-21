<?php

declare(strict_types=1);

namespace Ineersa\Tui\Tests\Listener;

use Doctrine\ORM\EntityManagerInterface;
use Ineersa\CodingAgent\Config\Ai\AiCatalog;
use Ineersa\CodingAgent\Config\Ai\AiConfig;
use Ineersa\CodingAgent\Config\Ai\AiModelReference;
use Ineersa\CodingAgent\Config\Ai\HatfieldModelCatalog;
use Ineersa\CodingAgent\Config\AppConfig;
use Ineersa\CodingAgent\Config\LoggingConfig;
use Ineersa\CodingAgent\Config\ModelResolver;
use Ineersa\CodingAgent\Config\ModelSelectionService;
use Ineersa\CodingAgent\Config\SessionsConfig;
use Ineersa\CodingAgent\Config\SettingsOverrideWriter;
use Ineersa\CodingAgent\Config\SettingsPathResolver;
use Ineersa\CodingAgent\Config\TuiConfig;
use Ineersa\CodingAgent\Runtime\Contract\TranscriptProjectorInterface;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEvent;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Tests\Support\SubagentProgressSerializerTestSupport;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use Ineersa\Tui\Command\SlashCommandCatalog;
use Ineersa\Tui\Listener\FooterStateSegmentProvider;
use Ineersa\Tui\Listener\ModelControlListener;
use Ineersa\Tui\Runtime\TuiRuntimeEventApplier;
use Ineersa\Tui\Runtime\TuiSessionState;
use Ineersa\Tui\Tests\Support\TuiRuntimeContextBuilderTrait;
use Ineersa\Tui\Tests\Support\VirtualTuiHarness;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\PropertyAccess\PropertyAccess;

/**
 * Test thesis: Ctrl+P and Shift+Tab hotkeys accept legacy and Kitty forms
 * through the mounted editor keybindings and invoke model-control actions.
 */
#[CoversClass(ModelControlListener::class)]
final class ModelControlListenerTest extends IsolatedKernelTestCase
{
    use TuiRuntimeContextBuilderTrait;

    private string $projectDir;
    private string $homeDir;
    private HatfieldSessionStore $sessionStore;
    private ModelResolver $modelResolver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->projectDir = TestDirectoryIsolation::createProjectTempDir('model-hotkey');
        $this->homeDir = TestDirectoryIsolation::createOsTempDir('model-hotkey-home');
        TestDirectoryIsolation::createHatfieldTree($this->projectDir, withSessions: true);
        TestDirectoryIsolation::ensureDirectory($this->homeDir.'/.hatfield');
        file_put_contents($this->homeDir.'/.hatfield/settings.yaml', "tui:\n    theme: default\n");

        $this->sessionStore = new HatfieldSessionStore(
            appConfig: new AppConfig(
                tui: new TuiConfig(theme: 'default'),
                logging: new LoggingConfig(),
                cwd: $this->projectDir,
            ),
            entityManager: self::getContainer()->get(EntityManagerInterface::class),
            dispatcher: new EventDispatcher(), lockFactory: new LockFactory(new FlockStore()));
    }

    protected function tearDown(): void
    {
        TestDirectoryIsolation::removeDirectory($this->projectDir);
        TestDirectoryIsolation::removeDirectory($this->homeDir);
        parent::tearDown();
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function provideCtrlPSequences(): iterable
    {
        yield 'legacy' => ["\x10"];
        yield 'kitty' => ["\x1b[112;5u"];
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function provideShiftTabSequences(): iterable
    {
        yield 'legacy' => ["\x1b[Z"];
        yield 'kitty' => ["\x1b[9;2u"];
    }

    #[Test]
    #[DataProvider('provideCtrlPSequences')]
    public function ctrlPCyclesFavoriteModel(string $sequence): void
    {
        $aiData = $this->standardAiData();
        $aiData['favorite_models'] = ['deepseek/deepseek-v4-pro', 'llama_cpp/flash'];
        $appConfig = $this->makeAppConfig($aiData);
        $modelService = $this->buildService($aiData);

        $harness = new VirtualTuiHarness(sessionId: '1');
        $state = new TuiSessionState('');
        $state->footerModel = 'deepseek-v4-pro';

        $catalog = new SlashCommandCatalog();
        $context = $this->buildTuiContext()
            ->withTui($harness->tui())
            ->withState($state)
            ->withScreen($harness->screen())
            ->withSessionServices($this->createSessionServices(
                tui: $harness->tui(),
                state: $state,
                screen: $harness->screen(),
                catalog: $catalog,
            ))
            ->build();

        $listener = new ModelControlListener($modelService, $this->modelResolver, $appConfig, new NullLogger());
        $listener->register($context);

        $harness->startInputLoop();
        $harness->sendInput($sequence);

        $this->assertSame('llama_cpp/flash', $state->footerModel);
        $harness->stopInputLoop();
    }

    #[Test]
    public function ctrlPUpdatesPersistedDraftModel(): void
    {
        $aiData = $this->standardAiData();
        $aiData['favorite_models'] = ['deepseek/deepseek-v4-pro', 'llama_cpp/flash'];
        $appConfig = $this->makeAppConfig($aiData);
        $modelService = $this->buildService($aiData);

        $id = $this->sessionStore->createSession(draft: true, model: AiModelReference::tryParse('deepseek/deepseek-v4-pro'), reasoning: 'high');
        $harness = new VirtualTuiHarness(sessionId: $id);
        $state = new TuiSessionState($id, draft: true);
        $state->footerModel = 'deepseek-v4-pro';

        $catalog = new SlashCommandCatalog();
        $context = $this->buildTuiContext()
            ->withTui($harness->tui())
            ->withState($state)
            ->withScreen($harness->screen())
            ->withSessionServices($this->createSessionServices(
                tui: $harness->tui(),
                state: $state,
                screen: $harness->screen(),
                catalog: $catalog,
            ))
            ->build();

        $listener = new ModelControlListener($modelService, $this->modelResolver, $appConfig, new NullLogger());
        $listener->register($context);

        $harness->startInputLoop();
        $harness->sendInput("\x10");

        $this->assertSame('llama_cpp/flash', $state->footerModel);
        $this->assertSame('llama_cpp/flash', $this->sessionStore->findSession($id)?->model);
        $this->assertTrue($this->sessionStore->findSession($id)?->draft);
        $this->assertSame('off', $this->sessionStore->findSession($id)?->reasoning);
        $this->assertSame('off', $state->footerReasoning);
        $harness->stopInputLoop();

        // A resolved effort is not a usable thinking level on this provider.
        $applier = new TuiRuntimeEventApplier($this->createStub(TranscriptProjectorInterface::class), SubagentProgressSerializerTestSupport::denormalizer(), $this->modelResolver);
        $footer = new FooterStateSegmentProvider($state);
        foreach (['assistant.message_started', 'assistant.message_completed'] as $seq => $type) {
            $applier->apply($state, new RuntimeEvent($type, $id, $seq, ['model' => 'llama_cpp/flash', 'reasoning' => 'medium']));
            $this->assertSame('off', $state->footerInvocation?->reasoning);
            $this->assertStringNotContainsString('→', $footer->footerFingerprint());
        }
    }

    #[Test]
    #[DataProvider('provideShiftTabSequences')]
    public function shiftTabCyclesReasoning(string $sequence): void
    {
        $aiData = $this->standardAiData();
        $appConfig = $this->makeAppConfig($aiData);
        $modelService = $this->buildService($aiData);

        $harness = new VirtualTuiHarness(sessionId: '1');
        $state = new TuiSessionState('');
        $state->footerReasoning = 'medium';
        $harness->screen()->applyEditorBorderColor('medium');
        $beforeBorder = $this->editorBottomBorderSgr($harness->ansiOutput());
        $this->assertNotNull($beforeBorder);

        $catalog = new SlashCommandCatalog();
        $context = $this->buildTuiContext()
            ->withTui($harness->tui())
            ->withState($state)
            ->withScreen($harness->screen())
            ->withSessionServices($this->createSessionServices(
                tui: $harness->tui(),
                state: $state,
                screen: $harness->screen(),
                catalog: $catalog,
            ))
            ->build();

        $listener = new ModelControlListener($modelService, $this->modelResolver, $appConfig, new NullLogger());
        $listener->register($context);

        $harness->startInputLoop();
        $harness->sendInput($sequence);

        $this->assertSame('high', $state->footerReasoning);
        $screen = $harness->plainScreenText();
        $this->assertStringContainsString('reasoning', $screen);
        $this->assertStringContainsString('high', $screen);
        $this->assertNotSame($beforeBorder, $this->editorBottomBorderSgr($harness->ansiOutput()));
        $harness->stopInputLoop();
    }

    #[Test]
    public function shiftTabSelectsBundledOpenCodeGoReasoningLevel(): void
    {
        $catalog = new AiCatalog(\dirname(__DIR__, 3).'/config/ai-catalog.yaml', $this->homeDir);
        $aiData = $catalog->loadProviders()['ai'];
        $aiData['providers']['opencode-go']['enabled'] = true;
        $aiData['default_model'] = 'opencode-go/deepseek-v4.1-flash';
        $aiData['default_reasoning'] = 'off';
        $appConfig = $this->makeAppConfig($aiData);
        $modelService = $this->buildService($aiData);

        $harness = new VirtualTuiHarness(sessionId: '1');
        $state = new TuiSessionState('');
        $state->footerReasoning = 'off';
        $catalog = new SlashCommandCatalog();
        $context = $this->buildTuiContext()
            ->withTui($harness->tui())
            ->withState($state)
            ->withScreen($harness->screen())
            ->withSessionServices($this->createSessionServices(
                tui: $harness->tui(),
                state: $state,
                screen: $harness->screen(),
                catalog: $catalog,
            ))
            ->build();

        $listener = new ModelControlListener($modelService, $this->modelResolver, $appConfig, new NullLogger());
        $listener->register($context);
        $harness->startInputLoop();
        try {
            $harness->sendInput("\x1b[Z");
            $this->assertSame('low', $state->footerReasoning);
            $this->assertStringContainsString('reasoning', $harness->plainScreenText());
        } finally {
            $harness->stopInputLoop();
        }
    }

    /**
     * @param array<string, mixed> $aiData
     */
    private function buildService(array $aiData): ModelSelectionService
    {
        $appConfig = $this->makeAppConfig($aiData);
        $pathResolver = new SettingsPathResolver($this->projectDir, $this->homeDir);
        $homeWriter = new SettingsOverrideWriter($pathResolver, PropertyAccess::createPropertyAccessor(), new Filesystem());

        $this->modelResolver = new ModelResolver($appConfig, $this->sessionStore, new NullLogger());

        return new ModelSelectionService($appConfig, $this->modelResolver, $homeWriter, $this->sessionStore);
    }

    /**
     * @param array<string, mixed> $aiData
     */
    private function makeAppConfig(array $aiData): AppConfig
    {
        $raw = [
            'tui' => ['theme' => 'default'],
            'ai' => $aiData,
        ];
        $ai = AiConfig::optionalFromArray($raw);

        return new AppConfig(
            tui: new TuiConfig(theme: 'default'),
            logging: new LoggingConfig(),
            sessions: new SessionsConfig(),
            ai: $ai,
            raw: $raw,
            catalog: null !== $ai ? new HatfieldModelCatalog($ai) : null,
            cwd: $this->projectDir,
        );
    }

    /**
     * @return array<string, mixed>
     */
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
                    ],
                ],
                'llama_cpp' => [
                    'type' => 'generic',
                    'enabled' => true,
                    'base_url' => 'http://127.0.0.1:9052/v1',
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

    private function editorBottomBorderSgr(string $ansi): ?string
    {
        $lines = explode("\n", $ansi);
        for ($i = \count($lines) - 1; $i >= 0; --$i) {
            if (str_contains($lines[$i], '─') && preg_match('/\\x1b\\[([0-9;]+)m/', $lines[$i], $match)) {
                return $match[1];
            }
        }

        return null;
    }
}
