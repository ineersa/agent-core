<?php

declare(strict_types=1);

namespace Ineersa\Tui\Tests\Setup;

use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\CodingAgent\CLI\Extensions\ExtensionsSetupFlow;
use Ineersa\CodingAgent\Config\AppConfigLoader;
use Ineersa\CodingAgent\Config\AppResourceLocator;
use Ineersa\CodingAgent\Config\SettingsLayerEnum;
use Ineersa\CodingAgent\Config\SettingsOverrideWriter;
use Ineersa\CodingAgent\Extension\Builtin\Scheduling\SchedulingExtension;
use Ineersa\CodingAgent\Tests\TestCase\PerMethodIsolatedKernelTestCase;
use Ineersa\HatfieldExt\Hatfield360\Hatfield360Extension;
use Ineersa\HatfieldExt\TaskWorkflow\Settings\TaskWorkflowConfiguration;
use Ineersa\Tui\Setup\ExtensionsSetupScreen;
use Ineersa\Tui\Tests\Support\VirtualTuiHarness;
use Ineersa\Tui\Theme\TuiTheme;
use Psr\Log\NullLogger;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\ContainerWidget;
use Symfony\Component\Tui\Widget\SettingItem;
use Symfony\Component\Tui\Widget\SettingsListWidget;
use Symfony\Component\Tui\Widget\TextWidget;
use Symfony\Component\Yaml\Yaml;

final class ExtensionsSetupScreenTest extends PerMethodIsolatedKernelTestCase
{
    protected const bool ISOLATE_HOME = true;

    public function testUninstallConfirmationIsReachableAfterConfigureRefusal(): void
    {
        $cwd = $this->isolatedCwd();
        $this->assertSame($cwd.'/.hatfield', realpath($cwd.'/.hatfield'));
        $this->assertFileDoesNotExist($cwd.'/.hatfield/extensions');
        $this->assertFalse(is_link($cwd.'/.hatfield/extensions'));
        $metadata = $cwd.'/.hatfield/extensions/vendor/composer/installed.json';
        $package = 'ineersa/hatfield-ext-observational-memory';
        (new Filesystem())->dumpFile($metadata, json_encode(['packages' => [['name' => $package]]], \JSON_THROW_ON_ERROR));
        (new Filesystem())->dumpFile($cwd.'/.hatfield/extensions/composer.json', '{}');
        $before = file_get_contents($cwd.'/.hatfield/settings.yaml');
        $terminal = new VirtualTerminal(columns: 150, rows: 40);
        $tui = new Tui(terminal: $terminal);
        $flow = self::getContainer()->get(ExtensionsSetupFlow::class);
        $screen = new ExtensionsSetupScreen($flow, new TuiTheme(VirtualTuiHarness::defaultVirtualPalette()), new NullLogger());
        $panel = new ContainerWidget();
        $notice = new TextWidget('');
        foreach (['tui' => $tui, 'panel' => $panel, 'notice' => $notice] as $property => $value) {
            (new \ReflectionProperty($screen, $property))->setValue($screen, $value);
        }
        $tui->add($notice)->add($panel);
        (new \ReflectionMethod($screen, 'menu'))->invoke($screen);
        $tui->start();
        try {
            $index = array_search($package, array_keys($flow->packages()), true);
            $this->assertIsInt($index);
            $terminal->simulateInput(str_repeat("\x1b[B", $index));
            $terminal->simulateInput("\r");
            $terminal->simulateInput("\r");
            $this->assertStringContainsString('Configure failed in project scope. Package metadata does not declare an extension class.', $notice->getText());
            $terminal->simulateInput("\x1b[B");
            $terminal->simulateInput("\r"); // Enter uninstall confirmation, without ever opening the form.
            $terminal->simulateInput("\x1b[B");
            $terminal->simulateInput("\r");
            $this->assertStringContainsString('Uninstall failed in project scope. Only a directly installed runtime requirement can be removed.', $notice->getText());
            $this->assertSame($before, file_get_contents($cwd.'/.hatfield/settings.yaml'));
            $this->assertFileExists($metadata);
        } finally {
            $tui->stop();
        }
    }

    public function testDisablingParentClearsChildControlsAndSavesWithoutManualYamlEdits(): void
    {
        $flow = self::getContainer()->get(ExtensionsSetupFlow::class);
        $terminal = new VirtualTerminal(columns: 120, rows: 40);
        $tui = new Tui(terminal: $terminal);
        $screen = new ExtensionsSetupScreen($flow, new TuiTheme(VirtualTuiHarness::defaultVirtualPalette()), new NullLogger());
        $panel = new ContainerWidget();
        $notice = new TextWidget('');
        // Mount the existing private screen wiring without introducing a test-only production API.
        foreach (['tui' => $tui, 'panel' => $panel, 'notice' => $notice] as $property => $value) {
            (new \ReflectionProperty($screen, $property))->setValue($screen, $value);
        }
        $tui->add($notice)->add($panel);
        (new \ReflectionMethod($screen, 'menu'))->invoke($screen);
        $tui->start();
        try {
            $terminal->simulateInput("\r");
            $terminal->simulateInput("\r"); // Disable parent.
            $this->assertSame(['parent' => 'false', 'agents' => 'false', 'addition' => 'false'], $flow->members);
            $settings = $tui->getFocus();
            $this->assertInstanceOf(SettingsListWidget::class, $settings);
            $this->assertSame('false', $settings->getValue('agents'));

            $terminal->simulateInput("\r"); // Re-enabling must not silently restore child choices.
            $this->assertSame(['parent' => 'true', 'agents' => 'false', 'addition' => 'false'], $flow->members);
            $terminal->simulateInput("\r");
            $saved = Yaml::parseFile($this->isolatedCwd().'/.hatfield/settings.yaml');
            $this->assertSame([Hatfield360Extension::class], $saved['extensions']['enabled']);
            $this->assertSame([Hatfield360Extension::class], $saved['agents']['extensions']['always_on']);
            $this->assertSame('acme/project', $saved['extensions']['settings']['task_workflow']['repository']);
            $this->assertSame('.hatfield/unchanged-log', $saved['logging']['path']);
            $this->assertSame('Saved to project scope. Changes load next session.', $notice->getText());

            $layers = self::getContainer()->get(AppConfigLoader::class)->load(
                self::getContainer()->get(AppResourceLocator::class)->getDefaultsPath(),
                $this->isolatedCwd(),
            );
            $this->assertNotContains(SchedulingExtension::class, $layers->effective['extensions']['enabled']);
            $this->assertNotContains(SchedulingExtension::class, $layers->effective['agents']['extensions']['always_on']);
        } finally {
            $tui->stop();
        }
    }

    public function testMissingHookIsCreatedThroughIndividualFieldEditors(): void
    {
        $flow = clone self::getContainer()->get(ExtensionsSetupFlow::class);
        $cfg = new TaskWorkflowConfiguration();
        foreach (['configuration' => $cfg, 'class' => 'fixture-task-workflow', 'key' => 'task_workflow'] as $property => $value) {
            (new \ReflectionProperty($flow, $property))->setValue($flow, $value);
        }
        $flow->members = ['parent' => 'false', 'agents' => 'false', 'addition' => 'false'];
        (new \ReflectionMethod($flow, 'collectNodes'))->invoke($flow, $cfg->getConfigTreeBuilder()->buildTree());
        $path = $this->isolatedCwd().'/.hatfield/settings.yaml';
        $this->assertSame($this->isolatedCwd().'/.hatfield', realpath(\dirname($path)));
        $this->assertFalse(is_link($path));
        $terminal = new VirtualTerminal(columns: 120, rows: 40);
        $tui = new Tui(terminal: $terminal);
        $screen = new ExtensionsSetupScreen($flow, new TuiTheme(VirtualTuiHarness::defaultVirtualPalette()), new NullLogger());
        $pane = new ContainerWidget();
        $tui->add($pane);
        $screen->mount($tui, $pane, $tui->stop(...));
        $show = new \ReflectionMethod($screen, 'showForm');
        $show->invoke($screen, 'fixture-task-workflow');
        $tui->start();
        try {
            $before = file_get_contents($path);
            $this->editField($tui, $terminal, 'hooks.cleanup.script', 'abandoned.sh');
            $terminal->simulateInput("\x1b");
            $this->assertSame($before, file_get_contents($path));
            $show->invoke($screen, 'fixture-task-workflow');
            foreach (['setup' => ['script', 'timeout_seconds'], 'validate' => ['timeout_seconds', 'script']] as $hook => $order) {
                $before = file_get_contents($path);
                $values = ['script' => $hook.'.sh', 'timeout_seconds' => '12'];
                foreach ($order as $index => $field) {
                    $this->editField($tui, $terminal, 'hooks.'.$hook.'.'.$field, $values[$field]);
                    if (0 === $index) {
                        $this->assertSame($before, file_get_contents($path));
                    }
                }
                $hooks = Yaml::parseFile($path)['extensions']['settings']['task_workflow']['hooks'];
                $this->assertSame($hook.'.sh', $hooks[$hook]['script']);
                $this->assertSame(12, $hooks[$hook]['timeout_seconds']);
                $this->assertArrayNotHasKey('cleanup', $hooks);
                $this->editField($tui, $terminal, 'hooks.'.$hook.'.timeout_seconds', '15');
                $saved = Yaml::parseFile($path)['extensions']['settings']['task_workflow']['hooks'][$hook];
                $this->assertSame(15, $saved['timeout_seconds']);
                $this->assertSame($hook.'.sh', $saved['script']);
            }
            $writer = self::getContainer()->get(SettingsOverrideWriter::class);
            $cwd = $this->isolatedCwd();
            $user = $writer->layerPath(SettingsLayerEnum::User, $cwd);
            $this->assertSame($this->isolatedHome().'/.hatfield', realpath(\dirname($user)));
            $this->assertFalse(is_link($user));
            $key = 'extensions.settings.task_workflow.hooks.setup';
            $inherited = ['script' => 'inherited.sh', 'timeout_seconds' => 21];
            $writer->set(SettingsLayerEnum::User, $cwd, $key, $inherited);
            try {
                $userBefore = file_get_contents($user);
                $this->activateField($tui, $terminal, 'clear:hooks.setup');
                $hooks = Yaml::parseFile($path)['extensions']['settings']['task_workflow']['hooks'];
                $this->assertArrayNotHasKey('setup', $hooks);
                $this->assertSame('validate.sh', $hooks['validate']['script']);
                $this->assertSame(15, $hooks['validate']['timeout_seconds']);
                $this->assertSame($inherited, $flow->settings['hooks']['setup']);
                $this->assertSame($userBefore, file_get_contents($user));
            } finally {
                $writer->remove(SettingsLayerEnum::User, $cwd, $key);
            }
        } finally {
            $tui->stop();
        }
    }

    public function testRefusedActionShowsItsReason(): void
    {
        $notice = new TextWidget('');
        $screen = new ExtensionsSetupScreen(self::getContainer()->get(ExtensionsSetupFlow::class), new TuiTheme(VirtualTuiHarness::defaultVirtualPalette()), new NullLogger());
        (new \ReflectionProperty($screen, 'notice'))->setValue($screen, $notice);

        (new \ReflectionMethod($screen, 'attempt'))->invoke($screen, static fn () => throw new \RuntimeException('composer.json is not readable.'));

        $this->assertStringContainsString('Action failed. composer.json is not readable. Check the configuration', $notice->getText());
    }

    public function testUnexpectedConfigureFailureShowsAndLogsItsReason(): void
    {
        $notice = new TextWidget('');
        $logger = new TestLogger();
        $screen = new ExtensionsSetupScreen(self::getContainer()->get(ExtensionsSetupFlow::class), new TuiTheme(VirtualTuiHarness::defaultVirtualPalette()), $logger);
        (new \ReflectionProperty($screen, 'notice'))->setValue($screen, $notice);

        (new \ReflectionMethod($screen, 'actionRefused'))->invoke($screen, 'Configure', 'project', new \RuntimeException('Autoload file is missing.'), 'Unable to open the settings form.');

        $this->assertStringContainsString('Configure failed in project scope. Unable to open the settings form. Autoload file is missing.', $notice->getText());
        $this->assertSame('Autoload file is missing.', $logger->records[0]['context']['error']);
    }

    public function testRefusedEditShowsItsReason(): void
    {
        $flow = clone self::getContainer()->get(ExtensionsSetupFlow::class);
        $cfg = new TaskWorkflowConfiguration();
        foreach (['configuration' => $cfg, 'class' => 'fixture-task-workflow', 'key' => 'task_workflow'] as $property => $value) {
            (new \ReflectionProperty($flow, $property))->setValue($flow, $value);
        }
        // Agents need the parent extension, so saving this combination is refused.
        $flow->members = ['parent' => 'false', 'agents' => 'false', 'addition' => 'false'];
        (new \ReflectionMethod($flow, 'collectNodes'))->invoke($flow, $cfg->getConfigTreeBuilder()->buildTree());
        $terminal = new VirtualTerminal(columns: 120, rows: 40);
        $tui = new Tui(terminal: $terminal);
        $screen = new ExtensionsSetupScreen($flow, new TuiTheme(VirtualTuiHarness::defaultVirtualPalette()), new NullLogger());
        $pane = new ContainerWidget();
        $tui->add($pane);
        $screen->mount($tui, $pane, $tui->stop(...));
        (new \ReflectionMethod($screen, 'showForm'))->invoke($screen, 'fixture-task-workflow');
        $tui->start();
        try {
            $this->activateField($tui, $terminal, 'agents');
            $notice = (new \ReflectionProperty($screen, 'notice'))->getValue($screen);
            $this->assertStringContainsString('Not saved. Enable the parent extension before selecting it for agents. Check the setting', $notice->getText());
        } finally {
            $tui->stop();
        }
    }

    public function testRefusedHiddenValueIsNotShown(): void
    {
        $flow = clone self::getContainer()->get(ExtensionsSetupFlow::class);
        $cfg = new TaskWorkflowConfiguration();
        foreach (['configuration' => $cfg, 'class' => 'fixture-task-workflow', 'key' => 'task_workflow'] as $property => $value) {
            (new \ReflectionProperty($flow, $property))->setValue($flow, $value);
        }
        $flow->members = ['parent' => 'false', 'agents' => 'false', 'addition' => 'false'];
        $flow->settings = ['repository' => 'acme/project'];
        (new \ReflectionMethod($flow, 'collectNodes'))->invoke($flow, $cfg->getConfigTreeBuilder()->buildTree());
        $terminal = new VirtualTerminal(columns: 150, rows: 40);
        $tui = new Tui(terminal: $terminal);
        $screen = new ExtensionsSetupScreen($flow, new TuiTheme(VirtualTuiHarness::defaultVirtualPalette()), new NullLogger());
        $pane = new ContainerWidget();
        $tui->add($pane);
        $screen->mount($tui, $pane, $tui->stop(...));
        (new \ReflectionMethod($screen, 'showForm'))->invoke($screen, 'fixture-task-workflow');
        $tui->start();
        try {
            $settings = $tui->getFocus();
            $this->assertInstanceOf(SettingsListWidget::class, $settings);
            // Empty confirmation on a masked field must leave the saved value untouched.
            $this->activateField($tui, $terminal, 'repository');
            $terminal->simulateInput("\r");
            $this->assertSame('(configured)', $settings->getValue('repository'));
            $this->assertSame('acme/project', Yaml::parseFile($this->isolatedCwd().'/.hatfield/settings.yaml')['extensions']['settings']['task_workflow']['repository']);

            $this->editField($tui, $terminal, 'hooks.setup', '{auth: private-value');
            $notice = (new \ReflectionProperty($screen, 'notice'))->getValue($screen)->getText();
            $this->assertStringContainsString('Not saved.', $notice);
            $this->assertStringContainsString('may quote a hidden value', $notice);
            $this->assertStringNotContainsString('private-value', $notice);
        } finally {
            $tui->stop();
        }
    }

    protected function afterKernelBoot(): void
    {
        $classCwd = $this->isolatedCwd();
        $this->assertSame($classCwd, realpath($classCwd));
        $this->assertSame($classCwd.'/.hatfield', realpath($classCwd.'/.hatfield'));
        $this->assertFalse(is_link($classCwd.'/.hatfield/settings.yaml'));
        file_put_contents($classCwd.'/.hatfield/settings.yaml', Yaml::dump([
            'extensions' => [
                'enabled' => [SchedulingExtension::class, Hatfield360Extension::class],
                'settings' => ['task_workflow' => ['repository' => 'acme/project']],
            ],
            'agents' => ['extensions' => ['always_on' => [SchedulingExtension::class, Hatfield360Extension::class]]],
            'logging' => ['path' => '.hatfield/unchanged-log'],
        ], 6));
    }

    private function editField(Tui $tui, VirtualTerminal $terminal, string $id, string $value): void
    {
        $this->activateField($tui, $terminal, $id);
        $terminal->simulateInput("\x7f");
        $terminal->simulateInput("\x7f");
        $terminal->simulateInput($value);
        $terminal->simulateInput("\r");
    }

    private function activateField(Tui $tui, VirtualTerminal $terminal, string $id): void
    {
        $settings = $tui->getFocus();
        $this->assertInstanceOf(SettingsListWidget::class, $settings);
        $items = (new \ReflectionProperty(SettingsListWidget::class, 'items'))->getValue($settings);
        $index = array_search($id, array_map(static fn (SettingItem $item): string => $item->getId(), $items), true);
        $this->assertIsInt($index);
        (new \ReflectionProperty(SettingsListWidget::class, 'selectedIndex'))->setValue($settings, $index);
        $terminal->simulateInput("\r");
    }
}
