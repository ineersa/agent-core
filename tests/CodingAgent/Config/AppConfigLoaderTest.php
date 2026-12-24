<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Config;

use Ineersa\CodingAgent\Config\AppConfigLoader;
use Ineersa\CodingAgent\Config\SettingsLayerEnum;
use Ineersa\CodingAgent\Config\SettingsPathResolver;
use Ineersa\CodingAgent\Config\SettingsValueResolver;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\PropertyAccess\Exception\UnexpectedTypeException;
use Symfony\Component\PropertyAccess\PropertyAccess;

class AppConfigLoaderTest extends TestCase
{
    private string $tmpDir;
    private string $homeDir;
    private AppConfigLoader $loader;
    private SettingsPathResolver $pathResolver;
    private SettingsValueResolver $settingsValueResolver;
    private string $defaultsPath;

    protected function setUp(): void
    {
        $this->tmpDir = TestDirectoryIsolation::createProjectTempDir('hatfield_resolver');
        $this->homeDir = $this->tmpDir.'/home/user';

        TestDirectoryIsolation::ensureDirectory($this->homeDir);
        TestDirectoryIsolation::ensureDirectory($this->homeDir.'/.hatfield');

        $this->pathResolver = new SettingsPathResolver(
            appRoot: '/app',
            homeDir: $this->homeDir,
        );
        $this->loader = new AppConfigLoader($this->pathResolver);
        // One shared accessor for the whole test case — never allocate per assertion.
        $this->settingsValueResolver = new SettingsValueResolver(
            PropertyAccess::createPropertyAccessorBuilder()
                ->enableExceptionOnInvalidIndex()
                ->getPropertyAccessor(),
        );

        // Create a defaults file
        $this->defaultsPath = $this->tmpDir.'/defaults.yaml';
        file_put_contents($this->defaultsPath, <<<'YAML'
tui:
    theme: cyberpunk
    theme_paths:
        - '%kernel.project_dir%/config/themes'
        - '.hatfield/themes'
        - '~/.hatfield/themes'
sessions:
    path: '.hatfield/sessions'
logging:
    path: .hatfield/logs
YAML
        );
    }

    protected function tearDown(): void
    {
        TestDirectoryIsolation::removeDirectory($this->tmpDir);
    }

    public function testProjectExtensionAdditionsAreRejectedAtUserScopeEvenWhenEmpty(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('extensions.project_extensions is only allowed in project settings');
        $this->loader->resolveLayers($this->tmpDir, [], ['extensions' => ['project_extensions' => []]], []);
    }

    public function testProjectExtensionAdditionsRejectNonStringEntries(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('extensions.project_extensions must be a list');
        $this->loader->resolveLayers($this->tmpDir, [], [], ['extensions' => ['project_extensions' => [true]]]);
    }

    public function testLoadDefaultsOnly(): void
    {
        $cwd = $this->tmpDir.'/project';
        TestDirectoryIsolation::ensureDirectory($cwd);

        $resolution = $this->loader->load($this->defaultsPath, $cwd);
        $config = $resolution->effective;

        $this->assertSame('cyberpunk', $config['tui']['theme']);
        $this->assertNotEmpty($config['tui']['theme_paths']);
        $this->assertContains('/app/config/themes', $config['tui']['theme_paths']);
    }

    public function testHomeSettingsOverrideDefaults(): void
    {
        $cwd = $this->tmpDir.'/project';
        TestDirectoryIsolation::ensureDirectory($cwd);

        // Create home settings that changes the theme
        file_put_contents($this->homeDir.'/.hatfield/settings.yaml', <<<'YAML'
tui:
    theme: tokyo-night
YAML
        );

        $resolution = $this->loader->load($this->defaultsPath, $cwd);
        $config = $resolution->effective;

        $this->assertSame('tokyo-night', $config['tui']['theme']);
        // Home should still have the default paths (merged, not replaced)
        $this->assertNotEmpty($config['tui']['theme_paths']);
        $this->assertContains('/app/config/themes', $config['tui']['theme_paths']);
    }

    public function testProjectSettingsOverrideHomeSettings(): void
    {
        $cwd = $this->tmpDir.'/project';
        TestDirectoryIsolation::ensureDirectory($cwd.'/.hatfield');

        // Home says tokyo-night
        file_put_contents($this->homeDir.'/.hatfield/settings.yaml', <<<'YAML'
tui:
    theme: tokyo-night
YAML
        );

        // Project says nord
        file_put_contents($cwd.'/.hatfield/settings.yaml', <<<'YAML'
tui:
    theme: nord
YAML
        );

        $resolution = $this->loader->load($this->defaultsPath, $cwd);
        $config = $resolution->effective;

        $this->assertSame('nord', $config['tui']['theme']);
    }

    public function testMissingSettingsFilesAreIgnored(): void
    {
        $cwd = $this->tmpDir.'/project_no_hatfield';
        TestDirectoryIsolation::ensureDirectory($cwd);
        // No .hatfield/ created — should not error

        $resolution = $this->loader->load($this->defaultsPath, $cwd);
        $config = $resolution->effective;

        $this->assertSame('cyberpunk', $config['tui']['theme']);
    }

    public function testNestedMergePreservesUnchangedKeys(): void
    {
        $cwd = $this->tmpDir.'/project';
        TestDirectoryIsolation::ensureDirectory($cwd.'/.hatfield');

        // Project only sets theme, not theme_paths
        file_put_contents($cwd.'/.hatfield/settings.yaml', <<<'YAML'
tui:
    theme: nord
YAML
        );

        $resolution = $this->loader->load($this->defaultsPath, $cwd);
        $config = $resolution->effective;

        // Theme overridden
        $this->assertSame('nord', $config['tui']['theme']);
        // theme_paths still from defaults (not wiped)
        $this->assertNotEmpty($config['tui']['theme_paths']);
        $this->assertContains('/app/config/themes', $config['tui']['theme_paths']);
    }

    public function testListArraysReplaceNotMerge(): void
    {
        $cwd = $this->tmpDir.'/project';
        TestDirectoryIsolation::ensureDirectory($cwd.'/.hatfield');

        // Project specifies a new theme_paths list — should replace defaults
        file_put_contents($cwd.'/.hatfield/settings.yaml', <<<'YAML'
tui:
    theme_paths:
        - '/custom/themes'
        - '.hatfield/custom'
YAML
        );

        $resolution = $this->loader->load($this->defaultsPath, $cwd);
        $config = $resolution->effective;

        // theme_paths from project (not merged with defaults)
        $this->assertCount(2, $config['tui']['theme_paths']);
        $this->assertContains('/custom/themes', $config['tui']['theme_paths']);
        $this->assertNotContains('/app/config/themes', $config['tui']['theme_paths']);
    }

    #[DataProvider('invalidThemePathsProvider')]
    public function testThemePathsRejectsInvalidEntriesWithSettingName(string $yaml, string $expectedFragment): void
    {
        $cwd = $this->tmpDir.'/project';
        TestDirectoryIsolation::ensureDirectory($cwd.'/.hatfield');

        file_put_contents($cwd.'/.hatfield/settings.yaml', $yaml);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($expectedFragment);
        $this->loader->load($this->defaultsPath, $cwd);
    }

    /** @return iterable<string, array{string, string}> */
    public static function invalidThemePathsProvider(): iterable
    {
        yield 'non-string entry' => [
            "tui:\n    theme_paths:\n        - 'custom/themes'\n        - 42\n",
            'tui.theme_paths[1]',
        ];
        yield 'blank entry' => [
            "tui:\n    theme_paths:\n        - '   '\n",
            'tui.theme_paths[0]',
        ];
        yield 'associative mapping' => [
            "tui:\n    theme_paths:\n        custom: 'custom/themes'\n",
            'tui.theme_paths',
        ];
    }

    public function testSessionsPathResolved(): void
    {
        $cwd = $this->tmpDir.'/project';
        TestDirectoryIsolation::ensureDirectory($cwd);

        $resolution = $this->loader->load($this->defaultsPath, $cwd);
        $config = $resolution->effective;

        $this->assertArrayHasKey('path', $config['sessions']);
        $this->assertStringContainsString('.hatfield/sessions', (string) $config['sessions']['path']);
    }

    public function testLoggingPathResolvedToCwd(): void
    {
        $cwd = $this->tmpDir.'/project';
        TestDirectoryIsolation::ensureDirectory($cwd);

        $resolution = $this->loader->load($this->defaultsPath, $cwd);
        $config = $resolution->effective;

        $this->assertArrayHasKey('path', $config['logging']);
        $logPath = (string) $config['logging']['path'];
        $this->assertStringContainsString($cwd, $logPath);
        $this->assertStringContainsString('.hatfield/logs', $logPath);
    }

    public function testLoggingPathNotKernelProjectDir(): void
    {
        $cwd = $this->tmpDir.'/project';
        TestDirectoryIsolation::ensureDirectory($cwd);

        $resolution = $this->loader->load($this->defaultsPath, $cwd);
        $config = $resolution->effective;

        $logPath = (string) $config['logging']['path'];
        // Must NOT contain the app install dir — logs are project-local
        $this->assertStringNotContainsString('/app', $logPath);
        // Must contain the actual project CWD
        $this->assertStringContainsString($cwd, $logPath);
    }

    // ── overlayConfig() unit tests (no file I/O) ──────────────────────────

    public function testOverlayConfigScalarWinsNotArray(): void
    {
        // This is the core reason array_merge_recursive() is unsuitable:
        // scalar overrides must win, not become an array of two values.
        $base = ['theme' => 'cyberpunk'];
        $over = ['theme' => 'nord'];

        $result = $this->loader->overlayConfig($base, $over);

        $this->assertIsString($result['theme']);
        $this->assertSame('nord', $result['theme']);
    }

    public function testOverlayConfigNestedAssociativeDeepOverlay(): void
    {
        $base = [
            'tui' => [
                'theme' => 'cyberpunk',
                'options' => [
                    'animations' => true,
                    'fps' => 60,
                ],
            ],
        ];

        $over = [
            'tui' => [
                'theme' => 'nord',
                'options' => [
                    'fps' => 30,
                ],
            ],
        ];

        $result = $this->loader->overlayConfig($base, $over);

        $this->assertSame('nord', $result['tui']['theme']);
        // Deeper associative key not touched by overlay survives
        $this->assertTrue($result['tui']['options']['animations']);
        // Deeper associative key in overlay replaces base value
        $this->assertSame(30, $result['tui']['options']['fps']);
    }

    public function testOverlayConfigListDoesNotIndexMerge(): void
    {
        // array_replace_recursive() would do index-based partial replacement
        // where $base[0] gets replaced but $base[1] survives. Our overlay
        // must replace the whole list.
        $base = ['items' => ['A', 'B', 'C']];
        $over = ['items' => ['X']];

        $result = $this->loader->overlayConfig($base, $over);

        $this->assertSame(['X'], $result['items']);
    }

    public function testOverlayConfigNullOverridesValue(): void
    {
        $base = ['key' => 'present'];
        $over = ['key' => null];

        $result = $this->loader->overlayConfig($base, $over);

        $this->assertNull($result['key']);
    }

    public function testOverlayConfigNewKeyAdded(): void
    {
        $base = ['existing' => true];
        $over = ['new_key' => 'added'];

        $result = $this->loader->overlayConfig($base, $over);

        $this->assertTrue($result['existing']);
        $this->assertSame('added', $result['new_key']);
    }

    public function testOverlayConfigMixedTypeOverride(): void
    {
        // Higher layer can change the type of a key completely.
        $base = ['key' => 'string'];
        $over = ['key' => ['nested' => 'value']];

        $result = $this->loader->overlayConfig($base, $over);

        $this->assertIsArray($result['key']);
        $this->assertSame('value', $result['key']['nested']);
    }

    public function testOverlayConfigAiProviderModelsWholesaleReplace(): void
    {
        $base = [
            'ai' => [
                'providers' => [
                    'zai' => [
                        'enabled' => false,
                        'models' => [
                            'glm-5.3' => ['name' => 'Catalog', 'context_window' => 1000],
                            'glm-old' => ['name' => 'Old', 'context_window' => 500],
                        ],
                    ],
                ],
            ],
        ];
        $over = [
            'ai' => [
                'providers' => [
                    'zai' => [
                        'enabled' => true,
                        'models' => [
                            'glm-5.3' => ['name' => 'Pinned', 'context_window' => 111],
                        ],
                    ],
                ],
            ],
        ];

        $result = $this->loader->overlayConfig($base, $over);

        $this->assertTrue($result['ai']['providers']['zai']['enabled']);
        $this->assertSame(['glm-5.3'], array_keys($result['ai']['providers']['zai']['models']));
        $this->assertSame('Pinned', $result['ai']['providers']['zai']['models']['glm-5.3']['name']);
        $this->assertSame(111, $result['ai']['providers']['zai']['models']['glm-5.3']['context_window']);
    }

    public function testOverlayConfigModelsOutsideAiProvidersDeepMerges(): void
    {
        $base = [
            'extensions' => [
                'models' => [
                    'keep' => ['enabled' => true, 'weight' => 1],
                    'shared' => ['enabled' => false, 'weight' => 2],
                ],
            ],
        ];
        $over = [
            'extensions' => [
                'models' => [
                    'shared' => ['enabled' => true],
                    'new' => ['enabled' => true, 'weight' => 3],
                ],
            ],
        ];

        $result = $this->loader->overlayConfig($base, $over);

        $this->assertTrue($result['extensions']['models']['keep']['enabled']);
        $this->assertSame(1, $result['extensions']['models']['keep']['weight']);
        $this->assertTrue($result['extensions']['models']['shared']['enabled']);
        $this->assertSame(2, $result['extensions']['models']['shared']['weight']);
        $this->assertTrue($result['extensions']['models']['new']['enabled']);
        $this->assertSame(3, $result['extensions']['models']['new']['weight']);
    }

    // ── Integration-style tests via load() ─────────────────────────────────

    public function testDeepNestedMergePreservesUnchangedDeepKeys(): void
    {
        $cwd = $this->tmpDir.'/project';
        TestDirectoryIsolation::ensureDirectory($cwd.'/.hatfield');

        // Project overrides only tui.theme — tui.theme_paths from defaults survive
        file_put_contents($cwd.'/.hatfield/settings.yaml', <<<'YAML'
tui:
    theme: gruvbox-dark
YAML
        );

        $resolution = $this->loader->load($this->defaultsPath, $cwd);
        $config = $resolution->effective;

        $this->assertSame('gruvbox-dark', $config['tui']['theme']);
        $this->assertNotEmpty($config['tui']['theme_paths']);
        $this->assertContains('/app/config/themes', $config['tui']['theme_paths']);
    }

    public function testProjectExtensionsEnabledListReplacesDefaults(): void
    {
        $cwd = $this->tmpDir.'/project';
        TestDirectoryIsolation::ensureDirectory($cwd.'/.hatfield');

        file_put_contents($cwd.'/.hatfield/settings.yaml', <<<'YAML'
extensions:
    enabled:
        - Ineersa\CodingAgent\Extension\Builtin\SafeGuard\SafeGuardExtension
        - Ineersa\HatfieldExt\TaskWorkflow\TaskWorkflowExtension
YAML
        );

        $resolution = $this->loader->load($this->defaultsPath, $cwd);
        $config = $resolution->effective;

        $this->assertSame(
            [
                'Ineersa\CodingAgent\Extension\Builtin\SafeGuard\SafeGuardExtension',
                'Ineersa\HatfieldExt\TaskWorkflow\TaskWorkflowExtension',
            ],
            $config['extensions']['enabled'],
        );
    }

    public function testHomeThenProjectLayeredOverlay(): void
    {
        $cwd = $this->tmpDir.'/project';
        TestDirectoryIsolation::ensureDirectory($cwd.'/.hatfield');

        // Home overrides theme, adds custom list
        file_put_contents($this->homeDir.'/.hatfield/settings.yaml', <<<'YAML'
tui:
    theme: home-theme
    theme_paths:
        - '/home/custom'
YAML
        );

        // Project only overrides theme again — leaves home's theme_paths in place
        file_put_contents($cwd.'/.hatfield/settings.yaml', <<<'YAML'
tui:
    theme: project-theme
YAML
        );

        $resolution = $this->loader->load($this->defaultsPath, $cwd);
        $config = $resolution->effective;

        // Project scalar wins
        $this->assertSame('project-theme', $config['tui']['theme']);
        // Home's list replaced defaults; project didn't touch list, so home's list survives
        $this->assertCount(1, $config['tui']['theme_paths']);
        $this->assertContains('/home/custom', $config['tui']['theme_paths']);
        $this->assertNotContains('/app/config/themes', $config['tui']['theme_paths']);
    }

    // ──────────────────────────────────────────────
    //  Path map declarative tests
    // ──────────────────────────────────────────────

    public function testPathMapResolvesAllEntries(): void
    {
        // Given a config with all path-bearing keys
        $cwd = $this->tmpDir.'/project';
        TestDirectoryIsolation::ensureDirectory($cwd);

        $resolution = $this->loader->load($this->defaultsPath, $cwd);
        $config = $resolution->effective;

        // All path-bearing keys should be resolved (not containing placeholders)
        // theme_paths is a list — each entry should be resolved
        foreach ($config['tui']['theme_paths'] as $path) {
            $this->assertStringNotContainsString('%', $path);
            $this->assertStringNotContainsString('~', $path);
        }

        // sessions.path should be an absolute path
        $this->assertStringStartsWith('/', $config['sessions']['path']);

        // logging.path should be resolved
        $this->assertStringStartsWith('/', $config['logging']['path']);
    }

    public function testPathMapHandlesMissingKeysGracefully(): void
    {
        // Given a minimal config without any path keys
        $cwd = $this->tmpDir.'/project';
        TestDirectoryIsolation::ensureDirectory($cwd);

        // Load defaults WITHOUT path keys
        $minimalDefaults = $this->tmpDir.'/minimal-defaults.yaml';
        file_put_contents($minimalDefaults, <<<'YAML'
tui:
    theme: cyberpunk
YAML
        );

        // Should not throw despite missing sessions.path, logging.path, etc.
        $resolution = $this->loader->load($minimalDefaults, $cwd);
        $config = $resolution->effective;

        // Path keys that don't exist in YAML should be absent from result
        // but the loader should not throw or crash.
        $this->assertArrayNotHasKey('sessions', $config);
        $this->assertArrayNotHasKey('logging', $config);
        $this->assertSame('cyberpunk', $config['tui']['theme']);
    }

    public function testPathMapRejectsScalarIntermediateNode(): void
    {
        try {
            $this->loader->resolveLayers($this->tmpDir, [], [], ['logging' => 'not a mapping']);
            $this->fail('Expected malformed config to be rejected.');
        } catch (\InvalidArgumentException $exception) {
            $this->assertStringContainsString('Invalid value for logging', $exception->getMessage());
            $this->assertInstanceOf(UnexpectedTypeException::class, $exception->getPrevious());
        }
    }

    public function testResolveDoesNotCreateUserSettingsFile(): void
    {
        $cwd = $this->tmpDir.'/project';
        TestDirectoryIsolation::ensureDirectory($cwd);

        $homeFile = $this->homeDir.'/.hatfield/settings.yaml';
        $this->assertFileDoesNotExist($homeFile);

        $this->loader->load($this->defaultsPath, $cwd);

        $this->assertFileDoesNotExist($homeFile);
    }

    public function testResolutionExposesRawLayers(): void
    {
        $cwd = $this->tmpDir.'/project';
        TestDirectoryIsolation::ensureDirectory($cwd.'/.hatfield');
        file_put_contents($this->homeDir.'/.hatfield/settings.yaml', 'tui:
    theme: home-theme
');
        file_put_contents($cwd.'/.hatfield/settings.yaml', 'tui:
    theme: project-theme
');

        $resolution = $this->loader->load($this->defaultsPath, $cwd);

        $this->assertSame('cyberpunk', $resolution->defaultsRaw['tui']['theme']);
        $this->assertSame('home-theme', $resolution->userRaw['tui']['theme']);
        $this->assertSame('project-theme', $resolution->projectRaw['tui']['theme']);
        $this->assertSame('project-theme', $resolution->effective['tui']['theme']);
    }

    public function testFreshResolveAfterDiskChange(): void
    {
        $cwd = $this->tmpDir.'/project';
        TestDirectoryIsolation::ensureDirectory($cwd.'/.hatfield');

        $first = $this->loader->load($this->defaultsPath, $cwd);
        $this->assertSame('cyberpunk', $first->effective['tui']['theme']);

        file_put_contents($cwd.'/.hatfield/settings.yaml', 'tui:
    theme: changed
');

        $second = $this->loader->load($this->defaultsPath, $cwd);
        $this->assertSame('changed', $second->effective['tui']['theme']);
    }

    public function testGetValueReportsScalarSourceLayers(): void
    {
        $cwd = $this->tmpDir.'/project';
        TestDirectoryIsolation::ensureDirectory($cwd.'/.hatfield');
        file_put_contents($this->homeDir.'/.hatfield/settings.yaml', 'tui:
    theme: home-theme
');
        file_put_contents($cwd.'/.hatfield/settings.yaml', 'tui:
    theme: project-theme
');

        $resolution = $this->loader->load($this->defaultsPath, $cwd);

        $defaultsTheme = $this->settingsValueResolver->resolve($resolution, 'tui.theme');
        $this->assertTrue($defaultsTheme->exists);
        $this->assertSame('project-theme', $defaultsTheme->value);
        $this->assertSame(SettingsLayerEnum::Project, $defaultsTheme->layer);

        file_put_contents($cwd.'/.hatfield/settings.yaml', 'logging:
    level: debug
');
        $resolution2 = $this->loader->load($this->defaultsPath, $cwd);
        $homeOnly = $this->settingsValueResolver->resolve($resolution2, 'tui.theme');
        $this->assertSame(SettingsLayerEnum::User, $homeOnly->layer);

        @unlink($this->homeDir.'/.hatfield/settings.yaml');
        @unlink($cwd.'/.hatfield/settings.yaml');
        $resolution3 = $this->loader->load($this->defaultsPath, $cwd);
        $fromDefaults = $this->settingsValueResolver->resolve($resolution3, 'tui.theme');
        $this->assertSame(SettingsLayerEnum::Defaults, $fromDefaults->layer);
    }

    public function testGetValueListSourceIsWholeListPath(): void
    {
        $cwd = $this->tmpDir.'/project';
        TestDirectoryIsolation::ensureDirectory($cwd.'/.hatfield');
        file_put_contents($cwd.'/.hatfield/settings.yaml', "tui:
    theme_paths:
        - '/only/project'
");

        $resolution = $this->loader->load($this->defaultsPath, $cwd);
        $paths = $this->settingsValueResolver->resolve($resolution, 'tui.theme_paths');

        $this->assertTrue($paths->exists);
        $this->assertSame(SettingsLayerEnum::Project, $paths->layer);
        $this->assertCount(1, $paths->value);
    }

    public function testGetValueExplicitNullInOverlay(): void
    {
        $cwd = $this->tmpDir.'/project';
        TestDirectoryIsolation::ensureDirectory($cwd.'/.hatfield');
        file_put_contents($cwd.'/.hatfield/settings.yaml', 'tui:
    theme: null
');

        $resolution = $this->loader->load($this->defaultsPath, $cwd);
        $theme = $this->settingsValueResolver->resolve($resolution, 'tui.theme');

        $this->assertTrue($theme->exists);
        $this->assertNull($theme->value);
        $this->assertSame(SettingsLayerEnum::Project, $theme->layer);
    }

    public function testCompositeGroupDoesNotClaimSingleLayer(): void
    {
        $cwd = $this->tmpDir.'/project';
        TestDirectoryIsolation::ensureDirectory($cwd.'/.hatfield');

        file_put_contents($cwd.'/.hatfield/settings.yaml', <<<'YAML'
tui:
    theme: project-only-theme
YAML
        );

        $resolution = $this->loader->load($this->defaultsPath, $cwd);

        $group = $this->settingsValueResolver->resolve($resolution, 'tui');
        $this->assertTrue($group->exists);
        $this->assertTrue($group->composite);
        $this->assertNull($group->layer);
        $this->assertIsArray($group->value);
        $this->assertSame('project-only-theme', $group->value['theme']);

        $theme = $this->settingsValueResolver->resolve($resolution, 'tui.theme');
        $this->assertFalse($theme->composite);
        $this->assertSame(SettingsLayerEnum::Project, $theme->layer);
        $this->assertSame('project-only-theme', $theme->value);

        $paths = $this->settingsValueResolver->resolve($resolution, 'tui.theme_paths');
        $this->assertFalse($paths->composite);
        $this->assertSame(SettingsLayerEnum::Defaults, $paths->layer);
        $this->assertNotEmpty($paths->value);
    }

    public function testDottedPathRejectsControlCharacters(): void
    {
        $cwd = $this->tmpDir.'/project';
        TestDirectoryIsolation::ensureDirectory($cwd);

        $resolution = $this->loader->load($this->defaultsPath, $cwd);
        $missing = $this->settingsValueResolver->resolve($resolution, "tui.theme\x00evil");

        $this->assertFalse($missing->exists);

        $bracketSegment = $this->settingsValueResolver->resolve($resolution, 'tui.the]me');
        $this->assertFalse($bracketSegment->exists);

        $backslashSegment = $this->settingsValueResolver->resolve($resolution, 'tui.the\\me');
        $this->assertFalse($backslashSegment->exists);
    }

    public function testGetValueMissingPath(): void
    {
        $cwd = $this->tmpDir.'/project';
        TestDirectoryIsolation::ensureDirectory($cwd);

        $resolution = $this->loader->load($this->defaultsPath, $cwd);
        $missing = $this->settingsValueResolver->resolve($resolution, 'no.such.path');

        $this->assertFalse($missing->exists);
        $this->assertNull($missing->layer);
    }

    public function testGetValueUnknownUserKey(): void
    {
        $cwd = $this->tmpDir.'/project';
        TestDirectoryIsolation::ensureDirectory($cwd);
        file_put_contents($this->homeDir.'/.hatfield/settings.yaml', 'future_feature:
    enabled: true
');

        $resolution = $this->loader->load($this->defaultsPath, $cwd);
        $value = $this->settingsValueResolver->resolve($resolution, 'future_feature.enabled');

        $this->assertTrue($value->exists);
        $this->assertTrue($value->value);
        $this->assertSame(SettingsLayerEnum::User, $value->layer);
    }
}
