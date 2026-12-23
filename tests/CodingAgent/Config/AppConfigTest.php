<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Config;

use Ineersa\CodingAgent\Config\AppConfig;
use Ineersa\CodingAgent\Config\AppConfigLoader;
use Ineersa\CodingAgent\Config\AppResourceLocator;
use Ineersa\CodingAgent\Config\SettingsPathResolver;
use Ineersa\CodingAgent\Config\TuiTranscriptConfig;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\CodingAgent\Tool\ToolSurfaceModeEnum;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\PropertyAccess\PropertyAccess;
use Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactory;
use Symfony\Component\Serializer\Mapping\Loader\AttributeLoader;
use Symfony\Component\Serializer\NameConverter\CamelCaseToSnakeCaseNameConverter;
use Symfony\Component\Serializer\NameConverter\MetadataAwareNameConverter;
use Symfony\Component\Serializer\Normalizer\BackedEnumNormalizer;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Component\Yaml\Yaml;

/**
 * Tests AppConfig hydration via the production fromContainer() factory
 * through a controlled AppConfigLoader: ai.default_model validation at
 * boot time and fail-fast handling of malformed prompts/agents
 * sections (detailed per-field cases live in the DTO tests).
 */
class AppConfigTest extends TestCase
{
    private string $tmpDir;
    private string $homeDir;
    private AppConfigLoader $loader;
    private AppResourceLocator $resources;
    private string $defaultsDir;

    protected function setUp(): void
    {
        $this->tmpDir = TestDirectoryIsolation::createProjectTempDir('hatfield_appcfg');
        $this->homeDir = $this->tmpDir.'/home';
        $this->defaultsDir = $this->tmpDir.'/config';

        mkdir($this->homeDir, 0755, true);
        mkdir($this->homeDir.'/.hatfield', 0755, true);
        mkdir($this->defaultsDir, 0755, true);

        // Home settings with no AI section — defaults file drives testing.
        file_put_contents($this->homeDir.'/.hatfield/settings.yaml', "tui:\n    theme: cyberpunk\n");

        $pathResolver = new SettingsPathResolver(
            appRoot: '/app',
            homeDir: $this->homeDir,
        );
        $this->loader = new AppConfigLoader($pathResolver);
        $this->resources = new AppResourceLocator($this->tmpDir);

        // Base defaults drive testing; per-test sections are overlaid via defaultsWith().
        $this->defaultsWith([]);
    }

    protected function tearDown(): void
    {
        TestDirectoryIsolation::removeDirectory($this->tmpDir);
        parent::tearDown();
    }

    // ──────────────────────────────────────────────
    //  Valid default_model
    // ──────────────────────────────────────────────

    public function testNonGitFileMentionsRequireOptIn(): void
    {
        copy(self::shippedDefaultsPath(), $this->defaultsDir.'/hatfield.defaults.yaml');
        $this->assertFalse($this->buildConfig()->fileMentions->indexNonGit);
        $this->defaultsWith(['file_mentions' => ['index_non_git' => true]]);
        $this->assertTrue($this->buildConfig()->fileMentions->indexNonGit);
    }

    public function testReminderDefaultsAndOverridesAreIndependentByRunKind(): void
    {
        $defaults = $this->buildConfig()->contextBudgetReminders;
        $this->assertTrue($defaults->disableForMain);
        $this->assertFalse($defaults->disableForSubagents);

        $this->defaultsWith(['context_budget_reminders' => [
            'disable_for_main' => false,
            'disable_for_subagents' => true,
        ]]);
        $configured = $this->buildConfig()->contextBudgetReminders;
        $this->assertFalse($configured->disableForMain);
        $this->assertTrue($configured->disableForSubagents);
    }

    public function testValidDefaultModelBoots(): void
    {
        $config = $this->buildConfig();

        $this->assertNotNull($config->ai);
        $this->assertSame('deepseek/deepseek-v4-pro', $config->ai->defaultModel);
        $this->assertNotNull($config->catalog);
        $this->assertTrue($config->catalog->isAvailable('deepseek/deepseek-v4-pro'));
    }

    // ──────────────────────────────────────────────
    //  No default_model — loads cleanly
    // ──────────────────────────────────────────────

    public function testNoDefaultModelBoots(): void
    {
        $this->writeDefaults([
            'tui' => ['theme' => 'cyberpunk', 'theme_paths' => ['/app/config/themes']],
            'sessions' => ['path' => '.hatfield/sessions'],
            'logging' => ['path' => '.hatfield/logs', 'level' => 'info', 'max_files' => 14],
            'ai' => [
                'providers' => [
                    'deepseek' => [
                        'type' => 'generic',
                        'enabled' => true,
                        'base_url' => 'https://api.deepseek.com',
                        'models' => [
                            'deepseek-v4-pro' => [
                                'name' => 'DeepSeek V4 Pro',
                                'context_window' => 131072,
                                'max_tokens' => 131072,
                                'input' => ['text'],
                                'reasoning' => true,
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $config = $this->buildConfig();

        $this->assertNotNull($config->ai);
        $this->assertNull($config->ai->defaultModel);
        $this->assertNotNull($config->catalog);
    }

    // ──────────────────────────────────────────────
    //  Malformed default_model — throws
    // ──────────────────────────────────────────────

    public function testMalformedDefaultModelThrows(): void
    {
        $this->writeDefaults([
            'tui' => ['theme' => 'cyberpunk', 'theme_paths' => ['/app/config/themes']],
            'sessions' => ['path' => '.hatfield/sessions'],
            'logging' => ['path' => '.hatfield/logs', 'level' => 'info', 'max_files' => 14],
            'ai' => [
                'default_model' => 'not-a-valid-format',
                'providers' => [
                    'deepseek' => [
                        'type' => 'generic',
                        'enabled' => true,
                        'base_url' => 'https://api.deepseek.com',
                        'models' => [
                            'deepseek-v4-pro' => [
                                'name' => 'DeepSeek V4 Pro',
                                'context_window' => 131072,
                                'max_tokens' => 131072,
                                'input' => ['text'],
                                'reasoning' => true,
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('invalid');

        $this->buildConfig();
    }

    // ──────────────────────────────────────────────
    //  Dangling default_model — falls back
    // ──────────────────────────────────────────────

    public function testDanglingDefaultModelFallsBackToFirstAvailable(): void
    {
        $this->writeDefaults([
            'tui' => ['theme' => 'cyberpunk', 'theme_paths' => ['/app/config/themes']],
            'sessions' => ['path' => '.hatfield/sessions'],
            'logging' => ['path' => '.hatfield/logs', 'level' => 'info', 'max_files' => 14],
            'ai' => [
                'default_model' => 'openai/gpt-5',
                'providers' => [
                    'deepseek' => [
                        'type' => 'generic',
                        'enabled' => true,
                        'base_url' => 'https://api.deepseek.com',
                        'models' => [
                            'deepseek-v4-pro' => [
                                'name' => 'DeepSeek V4 Pro',
                                'context_window' => 131072,
                                'max_tokens' => 131072,
                                'input' => ['text'],
                                'reasoning' => true,
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $config = $this->buildConfig();

        $this->assertSame('openai/gpt-5', $config->staleDefaultModel);
        $this->assertSame('deepseek/deepseek-v4-pro', $config->ai?->defaultModel);
        // $raw must stay faithful to disk — mutating it would permanently trip
        // SettingsShowCommandHandler's "Restart required: disk settings differ".
        $this->assertSame('openai/gpt-5', $config->raw['ai']['default_model'] ?? null);
        $this->assertNotNull($config->catalog);
        $this->assertTrue($config->catalog->isAvailable('deepseek/deepseek-v4-pro'));
    }

    // ──────────────────────────────────────────────
    //  Dangling default_model with no providers at all
    // ──────────────────────────────────────────────

    public function testDanglingDefaultModelWhenNoProvidersConfiguredBoots(): void
    {
        $this->writeDefaults([
            'tui' => ['theme' => 'cyberpunk', 'theme_paths' => ['/app/config/themes']],
            'sessions' => ['path' => '.hatfield/sessions'],
            'logging' => ['path' => '.hatfield/logs', 'level' => 'info', 'max_files' => 14],
            'ai' => [
                'default_model' => 'openai/gpt-5',
            ],
        ]);

        $config = $this->buildConfig();

        // No fallback available — keep configured value; AgentCommand gate owns the fail-fast.
        $this->assertSame('openai/gpt-5', $config->staleDefaultModel);
        $this->assertSame('openai/gpt-5', $config->ai?->defaultModel);
    }

    public function testAvailableDefaultModelLeavesStaleNull(): void
    {
        $config = $this->buildConfig();

        $this->assertNull($config->staleDefaultModel);
        $this->assertSame('deepseek/deepseek-v4-pro', $config->ai?->defaultModel);
    }

    // ──────────────────────────────────────────────
    //  tui.transcript config hydration
    // ──────────────────────────────────────────────

    public function testTranscriptConfigHydratesFromYaml(): void
    {
        $this->writeDefaults([
            'tui' => [
                'theme' => 'cyberpunk',
                'theme_paths' => ['/app/config/themes'],
                'transcript' => [
                    'compact_groups' => true,
                    'thinking' => [
                        'visible' => false,
                        'style' => 'dim',
                    ],
                    'previews' => [
                        'expanded_by_default' => true,
                        'tool_result_lines' => 12,
                        'diff_lines' => 30,
                    ],
                ],
            ],
            'sessions' => ['path' => '.hatfield/sessions'],
            'logging' => ['path' => '.hatfield/logs', 'level' => 'info', 'max_files' => 14],
            'ai' => [
                'default_model' => 'deepseek/deepseek-v4-pro',
                'providers' => [
                    'deepseek' => [
                        'type' => 'generic',
                        'enabled' => true,
                        'base_url' => 'https://api.deepseek.com',
                        'models' => [
                            'deepseek-v4-pro' => [
                                'name' => 'DeepSeek V4 Pro',
                                'context_window' => 131072,
                                'max_tokens' => 131072,
                                'input' => ['text'],
                                'reasoning' => true,
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $config = $this->buildConfig();

        $transcript = $config->tui->transcript;
        $this->assertTrue($transcript->compactGroups);
        $this->assertFalse($transcript->thinking->visible);
        $this->assertSame('dim', $transcript->thinking->style);
        $this->assertTrue($transcript->previews->expandedByDefault);
        $this->assertSame(12, $transcript->previews->toolResultLines);
        $this->assertSame(30, $transcript->previews->diffLines);
    }

    public function testTranscriptStartsCompactWithTheShippedDefaults(): void
    {
        // Neither the user nor the project layer sets the key: the built-in default decides.
        copy(self::shippedDefaultsPath(), $this->defaultsDir.'/hatfield.defaults.yaml');

        $config = $this->buildConfig();

        $this->assertTrue($config->tui->transcript->compactGroups);
        // A transcript config built without settings carries the same default.
        $this->assertTrue((new TuiTranscriptConfig())->compactGroups);
    }

    public function testTranscriptSettingRestoresTheOrdinaryView(): void
    {
        copy(self::shippedDefaultsPath(), $this->defaultsDir.'/hatfield.defaults.yaml');
        file_put_contents($this->homeDir.'/.hatfield/settings.yaml', "tui:\n    transcript:\n        compact_groups: false\n");

        $config = $this->buildConfig();

        $this->assertFalse($config->tui->transcript->compactGroups);
    }

    // ──────────────────────────────────────────────
    //  Target sections (prompts / agents)
    // ──────────────────────────────────────────────
    //
    // Explicit malformed values fail configuration load; omission keeps
    // the documented defaults. Detailed per-field failure cases live in
    // PromptsConfigTest / AgentsConfigTest.

    public function testTargetSectionsHydrateValidValues(): void
    {
        $this->defaultsWith([
            'prompts' => ['a.md', 'b.md'],
            'agents' => [
                'enabled' => false,
                'paths' => ['custom'],
                'subagent_excluded_tools' => ['bash'],
            ],
        ]);

        $config = $this->buildConfig();

        $this->assertCount(2, $config->prompts->paths);
        $this->assertStringEndsWith('a.md', $config->prompts->paths[0]);
        $this->assertFalse($config->agents->enabled);
        $this->assertCount(1, $config->agents->paths);
        $this->assertStringEndsWith('custom', $config->agents->paths[0]);
        $this->assertSame(['bash'], $config->agents->subagentExcludedTools);
    }

    public function testLeftoverForkSettingsAreIgnored(): void
    {
        $this->defaultsWith([
            'forks' => ['enabled' => 'not-a-bool', 'model' => 5, 'extensions' => ['enabled' => ['A\\Ext']]],
            'context_budget_reminders' => ['disable_for_forks' => 'not-a-bool', 'disable_for_subagents' => true],
        ]);

        $config = $this->buildConfig();

        $this->assertTrue($config->contextBudgetReminders->disableForSubagents);
        $this->assertTrue($config->contextBudgetReminders->disableForMain);
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function malformedTargetSectionCases(): iterable
    {
        yield 'prompts wrong type' => [['prompts' => 'not-a-list'], 'Invalid value for prompts: expected list of strings, got string'];
        yield 'prompts non-string entry' => [['prompts' => ['ok.md', 123]], 'Invalid value for prompts[1]'];
        yield 'prompts associative map' => [['prompts' => ['a.md' => 'x']], 'Invalid value for prompts: expected list of strings, got associative array'];
        yield 'prompts explicit null' => [['prompts' => null], 'Invalid value for prompts: expected list of strings, got null'];
        yield 'agents wrong type' => [['agents' => 5], 'Invalid value for agents.paths: expected mappings along the config path.'];
        yield 'agents sequential list' => [['agents' => ['a', 'b']], 'Invalid value for agents: expected mapping, got list'];
        yield 'agents explicit null' => [['agents' => null], 'Invalid value for agents.paths: expected mappings along the config path.'];
        yield 'agents unknown key' => [['agents' => ['bogus' => 1]], 'Invalid key for agents: "bogus" is not supported'];
        yield 'agents.paths non-string entry' => [['agents' => ['paths' => ['ok', 5]]], 'Invalid value for agents.paths[1]'];
        yield 'agents.paths associative map' => [['agents' => ['paths' => ['a' => 'x.md']]], 'Invalid value for agents.paths: expected list of strings, got associative array'];
        yield 'agents.extensions unknown key' => [['agents' => ['extensions' => ['bogus' => 1]]], 'Invalid key for agents.extensions: "bogus" is not supported'];
        yield 'agents.extensions explicit null' => [['agents' => ['extensions' => null]], 'Invalid value for agents.extensions: expected mapping, got null'];
    }

    #[DataProvider('malformedTargetSectionCases')]
    public function testTargetSectionMalformedInputFails(array $overrides, string $messageFragment): void
    {
        $this->defaultsWith($overrides);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($messageFragment);

        $this->buildConfig();
    }

    public function testInternalToolPolicyCannotBeOverriddenInSettings(): void
    {
        $this->defaultsWith(['tools' => [
            'bash' => ['poll_interval_micros' => 10, 'default_timeout_seconds' => 7],
            'image' => ['max_dimension' => 9, 'encoded_max_bytes' => 11, 'jpeg_quality' => 12, 'jpeg_min_quality' => 13, 'max_bytes' => 14],
            'output_cap' => ['path' => '/ignored', 'retention' => 15, 'doc_cap' => 16],
            'background_process' => ['path' => '/ignored', 'stop_grace_seconds' => 17, 'log_tail_chars' => 18],
        ]]);
        $config = $this->buildConfig();

        $this->assertSame(100_000, $config->tools->bash->pollIntervalMicros);
        $this->assertSame(7, $config->tools->bash->defaultTimeoutSeconds);
        $this->assertSame(2000, $config->tools->image->maxDimension);
        $this->assertSame(4_718_592, $config->tools->image->encodedMaxBytes);
        $this->assertSame(80, $config->tools->image->jpegQuality);
        $this->assertSame(40, $config->tools->image->jpegMinQuality);
        $this->assertSame(14, $config->tools->image->maxBytes);
        $this->assertSame($this->tmpDir.'/.hatfield/tmp/output-cap', $config->tools->outputCap->storageDir);
        $this->assertSame(86400, $config->tools->outputCap->retentionSeconds);
        $this->assertSame(16, $config->tools->outputCap->docCap);
        $this->assertSame($this->tmpDir.'/.hatfield/tmp/bg', $config->tools->backgroundProcess->storageDir);
        $this->assertSame(5, $config->tools->backgroundProcess->stopGraceSeconds);
        $this->assertSame(18, $config->tools->backgroundProcess->logTailChars);
    }

    public function testTheToolSurfaceDefaultsToCliAndTakesDirect(): void
    {
        $this->assertSame(ToolSurfaceModeEnum::Cli, $this->buildConfig()->tools->surface);

        $this->defaultsWith(['tools' => ['surface' => 'direct']]);
        $this->assertSame(ToolSurfaceModeEnum::Direct, $this->buildConfig()->tools->surface);
    }

    public function testAnUnknownToolSurfaceFails(): void
    {
        $this->defaultsWith(['tools' => ['surface' => 'code_mode']]);

        $this->expectException(\Throwable::class);
        $this->expectExceptionMessage('The data must be one of the following values: "cli", "direct"');

        $this->buildConfig();
    }

    /** Settings saved before code mode was removed still load: its section is ignored. */
    public function testALeftoverCodeModeSettingIsIgnored(): void
    {
        copy(self::shippedDefaultsPath(), $this->defaultsDir.'/hatfield.defaults.yaml');
        $settings = $this->homeDir.'/.hatfield/settings.yaml';
        $this->assertStringStartsWith($this->tmpDir.'/', $settings);
        file_put_contents($settings, "tools:\n    code_mode:\n        enabled: true\n        timeout_seconds: 30\n");

        $config = $this->buildConfig();

        $this->assertSame(ToolSurfaceModeEnum::Cli, $config->tools->surface);
        $this->assertSame(['enabled' => true, 'timeout_seconds' => 30], $config->raw['tools']['code_mode'] ?? null, 'The leftover section was read.');
    }

    // ──────────────────────────────────────────────
    //  Helpers
    // ──────────────────────────────────────────────

    /**
     * @param array<string, mixed> $data
     */
    private function writeDefaults(array $data): void
    {
        file_put_contents(
            $this->defaultsDir.'/hatfield.defaults.yaml',
            Yaml::dump($data),
        );
    }

    /**
     * Write defaults with the base sections plus the given top-level
     * section overrides (prompts / agents).
     *
     * @param array<string, mixed> $overrides
     */
    private function defaultsWith(array $overrides): void
    {
        $this->writeDefaults(array_merge(self::baseDefaults(), $overrides));
    }

    /**
     * @return array<string, mixed>
     */
    private static function baseDefaults(): array
    {
        return [
            'tui' => ['theme' => 'cyberpunk', 'theme_paths' => ['/app/config/themes']],
            'sessions' => ['path' => '.hatfield/sessions'],
            'logging' => ['path' => '.hatfield/logs', 'level' => 'info', 'max_files' => 14],
            'ai' => [
                'default_model' => 'deepseek/deepseek-v4-pro',
                'providers' => [
                    'deepseek' => [
                        'type' => 'generic',
                        'enabled' => true,
                        'base_url' => 'https://api.deepseek.com',
                        'models' => [
                            'deepseek-v4-pro' => [
                                'name' => 'DeepSeek V4 Pro',
                                'context_window' => 131072,
                                'max_tokens' => 131072,
                                'input' => ['text'],
                                'reasoning' => true,
                            ],
                        ],
                    ],
                ],
            ],
        ];
    }

    private static function shippedDefaultsPath(): string
    {
        return \dirname(__DIR__, 3).'/config/hatfield.defaults.yaml';
    }

    private function buildConfig(): AppConfig
    {
        return AppConfig::fromContainer(
            $this->loader,
            $this->resources,
            $this->createSerializer(),
            $this->tmpDir,
        );
    }

    private function createSerializer(): SerializerInterface
    {
        $reflectionExtractor = new ReflectionExtractor();
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());

        $denormalizers = [
            // As the framework serializer has it, for tools.surface.
            new BackedEnumNormalizer(),
            // ObjectNormalizer with ClassMetadataFactory + MetadataAwareNameConverter
            // reads #[SerializedName] attributes from config DTOs.
            new ObjectNormalizer(
                classMetadataFactory: $classMetadataFactory,
                nameConverter: new MetadataAwareNameConverter($classMetadataFactory, new CamelCaseToSnakeCaseNameConverter()),
                propertyAccessor: PropertyAccess::createPropertyAccessor(),
                propertyTypeExtractor: $reflectionExtractor,
            ),
        ];

        return new Serializer(
            normalizers: $denormalizers,
            encoders: [],
        );
    }
}
