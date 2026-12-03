<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\CLI\Extensions;

use Ineersa\CodingAgent\CLI\Extensions\Exception\ExtensionSetupRefusalException;
use Ineersa\CodingAgent\CLI\Extensions\ExtensionsSetupFlow;
use Ineersa\CodingAgent\Config\AppConfig;
use Ineersa\CodingAgent\Config\AppConfigLoader;
use Ineersa\CodingAgent\Config\AppResourceLocator;
use Ineersa\CodingAgent\Config\SettingsLayerEnum;
use Ineersa\CodingAgent\Config\SettingsOverrideWriter;
use Ineersa\CodingAgent\Config\SetupSettingsService;
use Ineersa\CodingAgent\Extension\Builtin\SafeGuard\SafeGuardExtension;
use Ineersa\CodingAgent\Extension\Builtin\Scheduling\SchedulingExtension;
use Ineersa\CodingAgent\Extension\ExtensionManager;
use Ineersa\CodingAgent\Extension\ExtensionPackageInstaller;
use Ineersa\CodingAgent\Tests\Support\ExtensionUpdateFixture;
use Ineersa\CodingAgent\Tests\TestCase\PerMethodIsolatedKernelTestCase;
use Ineersa\HatfieldExt\Hatfield360\Hatfield360Extension;
use Symfony\Component\Yaml\Yaml;

final class ExtensionsSetupFlowTest extends PerMethodIsolatedKernelTestCase
{
    protected const bool ISOLATE_HOME = true;

    public function testFreshProjectOffersBuiltinsAndSupportedOptionalPackages(): void
    {
        $flow = self::getContainer()->get(ExtensionsSetupFlow::class);

        $this->assertSame([
            'safe_guard' => ['label' => 'SafeGuard (built in)', 'installed' => true, 'class' => SafeGuardExtension::class],
            'scheduling' => ['label' => 'Scheduling (built in)', 'installed' => true, 'class' => SchedulingExtension::class],
            'hatfield_360' => ['label' => 'Hatfield 360 (built in)', 'installed' => true, 'class' => Hatfield360Extension::class],
            'ineersa/hatfield-ext-task-workflow' => ['label' => 'Task Workflow', 'installed' => false, 'class' => null],
            'ineersa/hatfield-ext-observational-memory' => ['label' => 'Observational Memory', 'installed' => false, 'class' => null],
        ], $flow->packages());
    }

    public function testBundledHatfield360CanBeEnabledInUserSettings(): void
    {
        $flow = self::getContainer()->get(ExtensionsSetupFlow::class);
        $writer = self::getContainer()->get(SettingsOverrideWriter::class);
        $flow->layer = SettingsLayerEnum::User;
        $path = $writer->layerPath($flow->layer, $this->isolatedCwd());
        $this->assertStringStartsWith($this->isolatedCwd().'/', $path);
        $this->assertSame(\dirname($path), realpath(\dirname($path)));
        $this->assertFalse(is_link($path));
        $this->assertTrue($flow->isBuiltIn('hatfield_360'));

        $flow->select('hatfield_360');
        $this->assertSame('false', $flow->members['parent']);
        $this->assertSame([], $flow->nodes);
        $flow->members['parent'] = 'true';
        $this->assertTrue($flow->save([]));
        $this->assertContains(Hatfield360Extension::class, Yaml::parseFile($path)['extensions']['enabled']);
    }

    public function testFutureOfficialSuggestionsRemainVisibleWithoutAnUninstallIdentity(): void
    {
        $fixture = new ExtensionUpdateFixture();
        try {
            $manifest = $fixture->directory.'/composer.json';
            $this->assertSame($fixture->directory, realpath(\dirname($manifest)));
            $this->assertFalse(is_link($manifest));
            $package = 'ineersa/hatfield-ext-future';
            $fixture->filesystem->dumpFile($manifest, json_encode(['suggest' => [$package => 'Future Extension', 'vendor/unrelated' => 'Unrelated']], \JSON_THROW_ON_ERROR));
            $container = self::getContainer();
            $flow = new ExtensionsSetupFlow(
                $container->get(AppConfig::class),
                $container->get(AppConfigLoader::class),
                new AppResourceLocator($fixture->directory),
                $container->get(SettingsOverrideWriter::class),
                $container->get(ExtensionPackageInstaller::class),
                $container->get(ExtensionManager::class),
                [],
            );
            $rows = $flow->packages();
            $this->assertSame(['label' => 'Future Extension', 'installed' => false, 'class' => null], $rows[$package]);
            $this->assertArrayNotHasKey('vendor/unrelated', $rows);
            $this->expectException(ExtensionSetupRefusalException::class);
            $this->expectExceptionMessage('No trusted uninstall identity');
            $flow->uninstall($package);
        } finally {
            $fixture->close();
        }
    }

    public function testProjectAdditionLeavesInheritedEnablementAndUserSettingsUntouched(): void
    {
        $flow = self::getContainer()->get(ExtensionsSetupFlow::class);
        $writer = self::getContainer()->get(SettingsOverrideWriter::class);
        $cwd = $this->isolatedCwd();
        foreach ([$cwd, $this->isolatedHome()] as $base) {
            $this->assertSame($base.'/.hatfield', realpath($base.'/.hatfield'));
            $this->assertFalse(is_link($base.'/.hatfield/settings.yaml'));
        }
        $writer->setMany(SettingsLayerEnum::User, $cwd, ['extensions.enabled' => [SafeGuardExtension::class]]);
        $flow->select('scheduling');
        $flow->members['addition'] = 'true';
        $this->assertTrue($flow->save([]));
        $loader = self::getContainer()->get(AppConfigLoader::class);
        $resources = self::getContainer()->get(AppResourceLocator::class);
        $layers = $loader->load($resources->getDefaultsPath(), $cwd);
        $this->assertSame(['enabled' => [SafeGuardExtension::class]], $layers->userRaw['extensions']);
        $this->assertSame(['project_extensions' => [SchedulingExtension::class]], $layers->projectRaw['extensions']);
        $this->assertSame([SafeGuardExtension::class, SchedulingExtension::class], self::getContainer()->get(SetupSettingsService::class)->loadConfig()->extensions->enabledClasses());
    }

    public function testDisablingParentWithDefaultChildSelectionsIsRefused(): void
    {
        $flow = self::getContainer()->get(ExtensionsSetupFlow::class);
        $flow->select('safe_guard');
        $this->assertSame(['parent' => 'true', 'forks' => 'enabled', 'agents' => 'true', 'addition' => 'false'], $flow->members);
        $flow->members['parent'] = 'false';

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Enable the parent extension before selecting it for forks or agents.');
        $flow->save([]);
    }
}
