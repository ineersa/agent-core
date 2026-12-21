<?php

declare(strict_types=1);

namespace Ineersa\Tui\Tests\Setup;

use Ineersa\CodingAgent\CLI\Providers\ProvidersSetupFlow;
use Ineersa\CodingAgent\Config\Ai\AiCatalog;
use Ineersa\CodingAgent\Config\Ai\AiConfig;
use Ineersa\CodingAgent\Config\Ai\AiProviderConfig;
use Ineersa\CodingAgent\Config\AppConfig;
use Ineersa\CodingAgent\Config\LoggingConfig;
use Ineersa\CodingAgent\Config\SettingsLayerEnum;
use Ineersa\CodingAgent\Config\SettingsOverrideWriter;
use Ineersa\CodingAgent\Config\SettingsPathResolver;
use Ineersa\CodingAgent\Config\TuiConfig;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\Tui\Setup\SetupScreen;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\PropertyAccess\PropertyAccess;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\ContainerWidget;
use Symfony\Component\Yaml\Yaml;

/**
 * Thesis: SetupScreen renders the picker dashboard with live status and
 * drives enable/disable/custom collision flows against a real provider setup
 * flow whose catalog and settings live in an isolated temporary home.
 */
#[CoversClass(SetupScreen::class)]
final class SetupScreenVirtualRenderTest extends TestCase
{
    /** Catalog rows of the setup picker: four API-key providers, then two log-in providers. */
    private const string CATALOG = <<<'YAML'
        version: 1
        providers:
            zai: { label: 'Z.ai (GLM)', kind: apikey, enabled: false, auth_command: null, models: { glm-5.3: { name: GLM 5.3 } } }
            deepseek: { label: DeepSeek, kind: apikey, enabled: false, auth_command: null, models: { deepseek-v4-pro: { name: DeepSeek V4 Pro } } }
            opencode-go: { label: OpenCode Go, kind: apikey, enabled: false, auth_command: null, models: { deepseek-v4.1-flash: { name: DeepSeek V4.1 Flash } } }
            mistral: { label: Mistral, kind: apikey, enabled: false, auth_command: null, models: { mistral-large-4: { name: Mistral Large 4 } } }
            openai-codex: { label: OpenAI Codex, kind: oauth, enabled: false, auth_command: 'auth:chatgpt', models: { gpt-5.6-luna: { name: GPT-5.6 Luna } } }
            grok-cli: { label: Grok / xAI, kind: oauth, enabled: false, auth_command: 'auth:grok', models: { grok-composer-2.5-fast: { name: Composer 2.5 Fast } } }
        YAML;

    private string $tmpDir;
    private string $homeDir;
    private string $projectDir;

    protected function setUp(): void
    {
        $this->tmpDir = TestDirectoryIsolation::createProjectTempDir('setup_screen_render');
        $this->homeDir = $this->tmpDir.'/home';
        $this->projectDir = $this->tmpDir.'/project';
        TestDirectoryIsolation::ensureDirectory($this->homeDir.'/.hatfield');
        TestDirectoryIsolation::ensureDirectory($this->projectDir.'/.hatfield');
    }

    protected function tearDown(): void
    {
        TestDirectoryIsolation::removeDirectory($this->tmpDir);
    }

    #[Test]
    public function emptyCatalogOffersCustomServer(): void
    {
        [$screen, $terminal, $tui] = $this->mount($this->flow(emptyCatalog: true));

        $this->assertStringContainsString('No catalog providers available', $this->plain($terminal));
        $this->assertStringContainsString('Other server', $this->plain($terminal));
        $tui->handleInput("\r");
        $this->assertSame('custom', $this->phase($screen));
    }

    #[Test]
    public function freshPickerRendersCatalogProvidersOtherServerAndStatuses(): void
    {
        $flow = $this->flow();
        [$screen, $terminal] = $this->mount($flow);

        $text = $this->plain($terminal);
        $this->assertStringContainsString('AI Provider Setup', $text);
        $this->assertStringContainsString('Hatfield needs at least one AI provider to run.', $text);
        $this->assertStringContainsString('Z.ai (GLM)', $text);
        $this->assertStringContainsString('DeepSeek', $text);
        $this->assertStringContainsString('OpenAI Codex', $text);
        $this->assertStringContainsString('Grok / xAI', $text);
        $this->assertStringContainsString('Other server', $text);
        $this->assertStringContainsString('Done', $text);
        $this->assertStringContainsString('needs an API key', $text);
        $this->assertStringContainsString('log in with your ChatGPT account', $text);
        $this->assertStringContainsString('log in with your xAI account', $text);
        $this->assertStringContainsString('✗ disabled', $text);
        $this->assertStringNotContainsString('(enabled)', $text);
        $this->assertStringNotContainsString('not set up', $text);
        $this->assertSame('picker', $this->phase($screen));
        $this->assertStringContainsString('↑/↓ select · Enter confirm · Esc exit', $text);
        $this->assertStringContainsString('┌', $text); // bordered panel
        $this->assertStringContainsString('│', $text);
    }

    #[Test]
    public function footerCopyMatchesPhaseAndDoneLeaves(): void
    {
        $flow = $this->flow(['zai' => ['enabled' => true]]);
        [$screen, $terminal] = $this->mount($flow);

        $this->selectValue($screen, 'zai');
        $this->assertSame('action', $this->phase($screen));
        $this->assertStringContainsString('Esc back', $this->plain($terminal));

        $this->selectValue($screen, 'configure');
        $this->assertSame('choice', $this->phase($screen)); // api where list
        $this->assertStringContainsString('Esc back', $this->plain($terminal));

        $this->selectValue($screen, 'env');
        $this->assertSame('input', $this->phase($screen));
        $this->assertStringContainsString('Enter submit · Esc back', $this->plain($terminal));

        [$screen, , $tui] = $this->mount($this->flow());
        $this->selectValue($screen, 'done');
        $this->assertSame('picker', $this->phase($screen));
        $this->assertFalse($tui->isRunning());
    }

    #[Test]
    public function listEnterSurvivesDetachAndReattachRoundtrip(): void
    {
        // list → custom settings (list detached) → Esc back → list re-added;
        // Enter must still fire onSelect after re-wire.
        $flow = $this->flow();
        [$screen, $terminal, $tui] = $this->mount($flow);

        $this->selectValue($screen, 'custom');
        $this->assertSame('custom', $this->phase($screen));

        $tui->handleInput("\x1b"); // Esc back to picker (list re-attached)
        $this->assertSame('picker', $this->phase($screen));

        $tui->handleInput("\r"); // first row = zai → api_where choice
        $this->assertSame('choice', $this->phase($screen));
        $text = $this->plain($terminal);
        $this->assertStringContainsString('environment variable', $text);
        $this->assertStringContainsString('Esc back', $text);
    }

    #[Test]
    public function enablingOauthShowsEnabledBadgeOnNextPicker(): void
    {
        $flow = $this->flow();
        [$screen, $terminal] = $this->mount($flow);

        $this->selectValue($screen, 'grok-cli'); // confirm Enable?
        $this->assertSame('confirm', $this->phase($screen));
        $this->selectValue($screen, 'yes'); // confirm → enable
        // After enable → Continue? → Continue to return.
        $this->selectValue($screen, 'yes');

        $text = $this->plain($terminal);
        $this->assertTrue($flow->isEnabled('grok-cli'));
        $this->assertStringContainsString('Grok / xAI', $text);
        $this->assertStringNotContainsString('Grok / xAI (enabled)', $text);
        $this->assertStringContainsString('✓ enabled', $text);
        $this->assertSame(['auth:grok'], $flow->pendingAuthCommands());
    }

    #[Test]
    public function oauthEnableConfirmNoWritesNothing(): void
    {
        $flow = $this->flow();
        [$screen, $terminal] = $this->mount($flow);

        $this->selectValue($screen, 'grok-cli');
        $this->assertSame('confirm', $this->phase($screen));
        $this->assertStringContainsString('Enable Grok / xAI?', $this->plain($terminal));
        $this->selectValue($screen, 'no');

        $this->assertSame('picker', $this->phase($screen));
        $this->assertFalse($flow->isEnabled('grok-cli'));
        $this->assertFalse($flow->wroteSomething());
        $this->assertSame([], $flow->pendingAuthCommands());
    }

    #[Test]
    public function oauthActionMenuOmitsReconfigure(): void
    {
        $flow = $this->flow(['grok-cli' => ['enabled' => true]]);
        [$screen, $terminal] = $this->mount($flow);

        $this->selectValue($screen, 'grok-cli');
        $this->assertSame('action', $this->phase($screen));
        $text = $this->plain($terminal);
        $this->assertStringNotContainsString('Reconfigure', $text);
        $this->assertStringContainsString('Disable', $text);
        $this->assertStringContainsString('Cancel', $text);
    }

    #[Test]
    public function apiKeyActionMenuKeepsReconfigure(): void
    {
        $flow = $this->flow(['zai' => ['enabled' => true]]);
        [$screen, $terminal] = $this->mount($flow);

        $this->selectValue($screen, 'zai');
        $text = $this->plain($terminal);
        $this->assertStringContainsString('Reconfigure', $text);
        $this->assertStringContainsString('Disable', $text);
    }

    #[Test]
    public function mistralDefaultsToMistralApiKeyInEnvironmentSetup(): void
    {
        [$screen, $terminal] = $this->mount($this->flow());
        $this->assertStringContainsString('Mistral', $this->plain($terminal));
        $this->selectValue($screen, 'mistral');
        $this->selectValue($screen, 'env');
        $this->assertStringContainsString('MISTRAL_API_KEY', $this->plain($terminal));
    }

    #[Test]
    public function openCodeGoDefaultsToTheSharedOpenCodeEnvironmentVariable(): void
    {
        [$screen, $terminal] = $this->mount($this->flow());

        $this->selectValue($screen, 'opencode-go');
        $this->selectValue($screen, 'env');

        $this->assertStringContainsString('OPENCODE_API_KEY', $this->plain($terminal));
        $this->assertStringNotContainsString('OPENCODE_GO_API_KEY', $this->plain($terminal));
    }

    #[Test]
    public function disableConfirmExplainsSettingsAndCredentialsAreRetained(): void
    {
        $flow = $this->flow(['zai' => ['enabled' => true]]);
        [$screen, $terminal] = $this->mount($flow);

        $this->selectValue($screen, 'zai');
        $this->assertSame('action', $this->phase($screen));
        $this->selectValue($screen, 'disable');

        $text = $this->plain($terminal);
        $this->assertStringContainsString('Disable Z.ai (GLM)? Configuration and credentials are retained.', $text);
        $this->assertSame('confirm', $this->phase($screen));
    }

    #[Test]
    public function keyboardNavigatesSeparateCustomSectionsAndCancelsDraft(): void
    {
        $flow = $this->flow();
        [$screen, $terminal, $tui] = $this->mount($flow);
        $this->selectValue($screen, 'custom');
        $text = $this->plain($terminal);
        $this->assertStringContainsString('Connection', $text);
        $this->assertStringContainsString('Server URL', $text);
        $this->assertStringNotContainsString('Model id', $text);
        for ($row = 0; $row < 5; ++$row) {
            $tui->handleInput("\x1b[B");
        }
        $tui->handleInput("\r");
        $text = $this->plain($terminal);
        $this->assertStringContainsString('Model id', $text);
        $this->assertStringNotContainsString('Max output tokens', $text);
        $this->assertStringNotContainsString('Server URL', $text);
        for ($row = 0; $row < 8; ++$row) {
            $tui->handleInput("\x1b[B");
        }
        $tui->handleInput("\r");
        $this->assertStringContainsString('Advanced compatibility', $this->plain($terminal));
        $this->assertStringNotContainsString('Developer role', $this->plain($terminal));
        $tui->handleInput("\r");
        $tui->processRender();
        $this->assertStringContainsString('llama_cpp', $this->plain($terminal));
        $tui->handleInput("\x1b[B");
        $tui->handleInput("\r");
        $tui->handleInput("\x1b");
        $this->assertFileDoesNotExist($this->settingsPath());
        $this->assertSame('picker', $this->phase($screen));
    }

    #[Test]
    public function customFormCyclesYesNoAndSavesFullDefinition(): void
    {
        $flow = $this->flow();
        [$screen, $terminal] = $this->mount($flow);

        $this->selectValue($screen, 'custom');
        $this->changeSetting($screen, 'id', 'local-llm');
        $this->changeSetting($screen, 'baseUrl', 'http://127.0.0.1:8080');
        $this->changeSetting($screen, 'completionsPath', '/v1/chat/completions');
        $this->changeSetting($screen, 'apiKey', 'LOCAL_API_KEY');
        $this->changeSetting($screen, 'modelId', 'llama-3');
        $this->changeSetting($screen, 'modelName', 'Llama 3');
        $this->changeSetting($screen, 'contextWindow', '128000');
        $this->changeSetting($screen, 'modalities', 'text');
        $this->changeSetting($screen, 'reasoning', 'no');
        $this->changeSetting($screen, 'thinkingFormat', '');
        $this->changeSetting($screen, 'save', '↵');

        $this->assertSame('confirm', $this->phase($screen));
        $saved = $this->savedProviders();
        $this->assertSame(['local-llm'], array_keys($saved));
        $saved = $saved['local-llm'];
        $this->assertSame('http://127.0.0.1:8080', $saved['base_url']);
        $this->assertSame('/v1/chat/completions', $saved['completions_path']);
        $this->assertSame('env:LOCAL_API_KEY', $saved['api_key']);
        $this->assertArrayHasKey('llama-3', $saved['models']);
        $this->assertSame('Llama 3', $saved['models']['llama-3']['name']);
        $this->assertSame(['text'], $saved['models']['llama-3']['input']);
        $this->assertFalse($saved['models']['llama-3']['reasoning']);
        // The default thinking format writes no compatibility override.
        $this->assertArrayNotHasKey('compatibility', $saved);
        $text = $this->plain($terminal);
        $this->assertStringContainsString('Continue', $text);
        $this->assertStringContainsString('Exit', $text);
    }

    #[Test]
    public function customCatalogCollisionShowsInlineErrorAndStaysOnForm(): void
    {
        $flow = $this->flow();
        [$screen, $terminal] = $this->mount($flow);

        $this->selectValue($screen, 'custom');
        $this->changeSetting($screen, 'id', 'zai');

        $this->assertSame('custom', $this->phase($screen));
        $this->assertStringContainsString(
            '"zai" is built into Hatfield — choose it from the list above instead.',
            $this->errorText($screen),
        );
        $text = $this->plain($terminal);
        $this->assertStringContainsString('⚠', $text);
        $this->assertFileDoesNotExist($this->settingsPath());
    }

    #[Test]
    public function customSaveWithZeroModelsShowsError(): void
    {
        $flow = $this->flow();
        [$screen, $terminal] = $this->mount($flow);

        $this->selectValue($screen, 'custom');
        $this->changeSetting($screen, 'id', 'empty');
        $this->changeSetting($screen, 'baseUrl', 'http://127.0.0.1:8080');
        $this->changeSetting($screen, 'modelId', ''); // clear draft
        $this->changeSetting($screen, 'save', '↵');

        $this->assertSame('custom', $this->phase($screen));
        $this->assertStringContainsString('Add at least one model.', $this->errorText($screen));
        $this->assertFileDoesNotExist($this->settingsPath());
    }

    #[Test]
    public function customSaveRequiresServerUrl(): void
    {
        $flow = $this->flow();
        [$screen] = $this->mount($flow);

        $this->selectValue($screen, 'custom');
        $this->changeSetting($screen, 'id', 'nourl');
        $this->changeSetting($screen, 'baseUrl', '');

        $this->assertSame('custom', $this->phase($screen));
        $this->assertStringContainsString('Server URL is required.', $this->errorText($screen));
        $this->assertFileDoesNotExist($this->settingsPath());
    }

    #[Test]
    public function customSubmenuTextPathTypesAndSavesViaRealEvents(): void
    {
        // Drives activateCurrentItem → submenu factory → SelectEvent → SettingChangeEvent.
        $flow = $this->flow();
        [$screen, $terminal, $tui] = $this->mount($flow);

        $this->selectValue($screen, 'custom');
        $this->assertSame('custom', $this->phase($screen));

        // Row 0 = Provider id (default 'local'). Clear, type, backspace, submit.
        $tui->handleInput("\r");
        $tui->processRender();
        for ($i = 0; $i < 5; ++$i) { // erase 'local'
            $tui->handleInput("\x7f");
        }
        foreach (str_split('runpodx') as $ch) {
            $tui->handleInput($ch);
        }
        $tui->handleInput("\x7f"); // backspace trailing x
        $tui->handleInput("\r"); // submit submenu
        $tui->processRender();

        $text = $this->plain($terminal);
        $this->assertStringContainsString('runpod', $text);
        $this->assertStringNotContainsString('runpodx', $text);
        $this->assertStringNotContainsString('local', $text);

        // Fill remaining required fields via drivers, then Save via changeSetting.
        $this->changeSetting($screen, 'baseUrl', 'https://abc.proxy.runpod.net');
        $this->changeSetting($screen, 'modelId', 'llama');
        $this->changeSetting($screen, 'modelName', 'Llama');
        $this->changeSetting($screen, 'save', '↵');

        $saved = $this->savedProviders();
        $this->assertSame(['runpod'], array_keys($saved));
        $this->assertSame('https://abc.proxy.runpod.net', $saved['runpod']['base_url']);
    }

    #[Test]
    public function existingModelIsPrefilledAndUpdatedWithoutReplacingItsMetadata(): void
    {
        $model = ['name' => 'Old name', 'max_tokens' => 333, 'tool_calling' => false];
        $flow = $this->flow(['local-server' => ['base_url' => 'http://localhost:8080', 'models' => ['same.id' => $model, 'sibling' => ['name' => 'Sibling']], 'enabled' => false]]);
        [$screen, $terminal, $tui] = $this->mount($flow);
        try {
            $this->selectValue($screen, 'custom');
            $this->selectValue($screen, 'local-server');
            $this->selectValue($screen, 'edit');
            $this->changeSetting($screen, 'section_models', '↵');
            $this->changeSetting($screen, 'modelsSaved', 'same.id');
            $this->assertStringContainsString('Old name', $this->plain($terminal));
            $this->changeSetting($screen, 'modelName', 'New name');
            $this->changeSetting($screen, 'add_model', '↵');
            $this->assertFileDoesNotExist($this->settingsPath());
            $this->changeSetting($screen, 'modelId', 'b');
            $this->changeSetting($screen, 'modelName', 'Just added');
            $this->changeSetting($screen, 'add_model', '↵');
            // From the first row, open Saved models and choose the third model.
            $terminal->simulateInput("\r");
            $terminal->simulateInput("\x1b[B");
            $terminal->simulateInput("\x1b[B");
            $terminal->simulateInput("\r");
            $tui->requestRender(force: true);
            $tui->processRender();
            $this->assertStringContainsString('Just added', $this->plain($terminal));
            $this->changeSetting($screen, 'modelName', 'Updated B');
            // A directory in place of the settings file makes the write fail.
            mkdir($this->settingsPath());
            $this->changeSetting($screen, 'save', '↵');
            $this->assertStringContainsString('Cannot rename', $this->errorText($screen));
            $this->assertStringContainsString('Updated B', $this->plain($terminal));
            rmdir($this->settingsPath());
            $this->changeSetting($screen, 'save', '↵');
            $models = $this->savedProviders()['local-server']['models'];
            $this->assertSame('Updated B', $models['b']['name']);
            $this->assertSame(array_replace($model, ['name' => 'New name']), $models['same.id']);
            $this->assertFalse($flow->isEnabled('local-server'));
        } finally {
            $tui->stop();
        }
    }

    #[Test]
    public function escapeCancelsProviderFormsAndExitsFromThePicker(): void
    {
        $flow = $this->flow();
        [$screen, $terminal, $tui] = $this->mount($flow);
        try {
            $this->selectValue($screen, 'custom');
            $terminal->simulateInput("\x1b");
            $this->assertSame('picker', $this->phase($screen));

            $this->selectValue($screen, 'custom');
            $terminal->simulateInput("\r");
            $terminal->simulateInput('changed');
            $terminal->simulateInput("\r");
            $terminal->simulateInput("\x1b");
            $this->assertSame('picker', $this->phase($screen));
            $this->assertFileDoesNotExist($this->settingsPath());

            $this->selectValue($screen, 'zai');
            $this->selectValue($screen, 'env');
            $terminal->simulateInput("\x1b");
            $this->assertSame('picker', $this->phase($screen));
            $this->selectValue($screen, 'zai');
            $this->selectValue($screen, 'raw');
            $terminal->simulateInput('fixture');
            $terminal->simulateInput("\r"); // Second, empty credential field still has a draft.
            $terminal->simulateInput("\x1b");
            $this->assertSame('picker', $this->phase($screen));
            $this->assertFalse($flow->isEnabled('zai'));
            $terminal->simulateInput("\x1b");
            $this->assertFalse($tui->isRunning());
        } finally {
            $tui->stop();
        }
    }

    #[Test]
    public function customSubmenuEscCancelsWithoutChangingValue(): void
    {
        $flow = $this->flow();
        [$screen, $terminal, $tui] = $this->mount($flow);

        $this->selectValue($screen, 'custom');
        $before = $this->plain($terminal);
        $this->assertStringContainsString('local', $before); // default id

        $tui->handleInput("\r"); // open id submenu
        $tui->processRender();
        foreach (str_split('changed') as $ch) {
            $tui->handleInput($ch);
        }
        $tui->handleInput("\x1b"); // Esc cancel
        $tui->processRender();

        $this->assertSame('custom', $this->phase($screen));
        $text = $this->plain($terminal);
        $this->assertStringContainsString('local', $text);
        $this->assertStringNotContainsString('changed', $text);
        $this->assertFileDoesNotExist($this->settingsPath());
    }

    #[Test]
    public function mainPickerWithCustomsShowsOtherServerNotCustomIds(): void
    {
        $flow = $this->flow([
            'runpod' => [
                'base_url' => 'https://abc.proxy.runpod.net',
                'models' => ['m' => ['name' => 'm']],
            ],
        ]);
        [$screen, $terminal] = $this->mount($flow);

        $text = $this->plain($terminal);
        $this->assertSame('picker', $this->phase($screen));
        $this->assertStringContainsString('Other server', $text);
        $this->assertStringContainsString('Z.ai (GLM)', $text);
        // Customs live under the submenu, not the main picker.
        $this->assertStringNotContainsString('runpod', $text);
        $this->assertStringNotContainsString('https://abc.proxy.runpod.net', $text);
    }

    #[Test]
    public function serversSubmenuShowsUrlAndStatusGlyphs(): void
    {
        $flow = $this->flow([
            'runpod' => [
                'base_url' => 'https://abc.proxy.runpod.net',
                'enabled' => true,
                'models' => ['m' => ['name' => 'm']],
            ],
            'llama-local' => [
                'base_url' => 'http://127.0.0.1:8080',
                'enabled' => false,
                'models' => ['m' => ['name' => 'm']],
            ],
        ]);
        [$screen, $terminal] = $this->mount($flow);

        $this->selectValue($screen, 'custom');
        $this->assertSame('servers', $this->phase($screen));
        $text = $this->plain($terminal);
        $this->assertStringContainsString('Your servers', $text);
        $this->assertStringContainsString('runpod', $text);
        $this->assertStringContainsString('https://abc.proxy.runpod.net', $text);
        $this->assertStringContainsString('llama-local', $text);
        $this->assertStringContainsString('http://127.0.0.1:8080', $text);
        $this->assertStringContainsString('✓ enabled', $text);
        $this->assertStringContainsString('✗ disabled', $text);
        $this->assertStringContainsString('Add a new server', $text);
        $this->assertStringNotContainsString('Back', $text);
    }

    #[Test]
    public function customServerActionMenuHasEditDisableRemove(): void
    {
        $flow = $this->flow([
            'runpod' => [
                'base_url' => 'https://abc.proxy.runpod.net',
                'enabled' => true,
                'models' => ['m' => ['name' => 'm']],
            ],
        ]);
        [$screen, $terminal] = $this->mount($flow);

        $this->selectValue($screen, 'custom');
        $this->selectValue($screen, 'runpod');
        $this->assertSame('action', $this->phase($screen));
        $text = $this->plain($terminal);
        $this->assertStringContainsString('Edit', $text);
        $this->assertStringContainsString('Disable', $text);
        $this->assertStringContainsString('Remove', $text);
        $this->assertStringNotContainsString('Reconfigure', $text);
    }

    #[Test]
    public function removeCustomConfirmNoWritesNothingYesDeletes(): void
    {
        $providers = [
            'runpod' => [
                'base_url' => 'https://abc.proxy.runpod.net',
                'enabled' => true,
                'models' => ['m' => ['name' => 'm']],
            ],
        ];
        // The user settings file holds the provider, so removing it must delete it from there.
        $this->assertStringStartsWith($this->tmpDir.'/', $this->settingsPath());
        file_put_contents($this->settingsPath(), Yaml::dump(['ai' => ['providers' => $providers]], 6));
        $seeded = file_get_contents($this->settingsPath());
        $this->assertArrayHasKey('runpod', $this->savedProviders());
        $flow = $this->flow($providers);
        [$screen, $terminal] = $this->mount($flow);

        $this->selectValue($screen, 'custom');
        $this->selectValue($screen, 'runpod');
        $this->selectValue($screen, 'remove');
        $this->assertSame('confirm', $this->phase($screen));
        $this->assertStringContainsString('Remove runpod? This deletes its settings entry.', $this->plain($terminal));

        $this->selectValue($screen, 'no');
        $this->assertSame('servers', $this->phase($screen));
        $this->assertFalse($flow->wroteSomething());
        $this->assertSame($seeded, file_get_contents($this->settingsPath()));
        $this->assertNotEmpty($flow->customProviderRows());

        $this->selectValue($screen, 'runpod');
        $this->selectValue($screen, 'remove');
        $this->selectValue($screen, 'yes');
        $this->assertTrue($flow->wroteSomething());
        $this->assertArrayNotHasKey('runpod', $this->savedProviders());
        $this->assertSame([], $flow->customProviderRows());
    }

    #[Test]
    public function editCustomPrefillsPublicFieldsAndPreservesHiddenKeyUntilExplicitClear(): void
    {
        $flow = $this->flow([
            'runpod' => [
                'base_url' => 'https://abc.proxy.runpod.net',
                'completions_path' => '/v1/chat/completions',
                'api_key' => 'env:RUNPOD_API_KEY',
                'enabled' => true,
                'models' => [
                    'llama' => [
                        'name' => 'Llama',
                        'context_window' => 128000,
                        'max_tokens' => 8192,
                        'input' => ['text'],
                        'tool_calling' => true,
                        'reasoning' => false,
                        'thinking_level_map' => [],
                        'cost' => ['input' => 0, 'output' => 0, 'cache_read' => 0, 'cache_write' => 0],
                    ],
                ],
            ],
        ]);
        [$screen, $terminal, $tui] = $this->mount($flow);

        $this->selectValue($screen, 'custom');
        $this->selectValue($screen, 'runpod');
        $this->selectValue($screen, 'edit');

        $this->assertSame('custom', $this->phase($screen));
        $text = $this->plain($terminal);
        $this->assertStringContainsString('Edit your server', $text);
        $this->assertStringContainsString('https://abc.proxy.runpod.net', $text);
        $this->assertStringContainsString('/v1/chat/completions', $text);
        $this->assertStringNotContainsString('env:RUNPOD_API_KEY', $text);
        $this->assertStringContainsString('Locked while editing', $text);

        for ($i = 0; $i < 3; ++$i) {
            $tui->handleInput("\x1b[B");
        }
        $tui->handleInput("\r"); // Open existing API key.
        $tui->handleInput("\r"); // Empty confirmation leaves the credential untouched.
        $this->assertFileDoesNotExist($this->settingsPath());
        $tui->handleInput("\x1b[B"); // Select Clear API key.
        $tui->handleInput("\r");
        $this->assertFileDoesNotExist($this->settingsPath());
        $tui->handleInput("\x1b[B");
        $tui->handleInput("\x1b[B");
        $tui->handleInput("\x1b[B");
        $tui->handleInput("\r"); // Save changes.
        $this->assertSame(['api_key' => null], $this->savedProviders()['runpod']);
    }

    #[Test]
    public function setDefaultModelRowAbsentWhenNoConfiguredModels(): void
    {
        $flow = $this->flow();
        [$screen, $terminal] = $this->mount($flow);

        $text = $this->plain($terminal);
        $this->assertSame('picker', $this->phase($screen));
        $this->assertStringNotContainsString('Set default model', $text);
        $this->assertSame([], $flow->configuredModelRefs());
    }

    #[Test]
    public function setDefaultModelRowShowsCurrentAndReturnsToPicker(): void
    {
        $flow = $this->flow(defaultModel: 'zai/glm-5.3');
        [$screen, $terminal] = $this->mount($flow);

        // Enable an API-key provider so configuredModelRefs becomes non-empty.
        $this->selectValue($screen, 'zai');
        $this->selectValue($screen, 'env');
        $this->submitInput($screen, 'ZAI_API_KEY');
        $this->selectValue($screen, 'yes'); // Continue → picker

        $text = $this->plain($terminal);
        $this->assertSame('picker', $this->phase($screen));
        $this->assertStringContainsString('Set default model', $text);
        $this->assertStringContainsString('current: zai/glm-5.3', $text);
        $this->assertStringContainsString('Done', $text);

        $this->selectValue($screen, 'default_model');
        $this->assertSame('choice', $this->phase($screen));
        $text = $this->plain($terminal);
        $this->assertStringContainsString('Choose the model new chats start with.', $text);
        $this->assertStringContainsString('zai/glm-5.3', $text);
        $this->assertStringContainsString('(current)', $text);

        $this->selectValue($screen, 'zai/glm-5.3');
        $this->assertSame('picker', $this->phase($screen));
        $this->assertSame('zai/glm-5.3', $flow->currentDefaultModel());
        $text = $this->plain($terminal);
        $this->assertStringContainsString('Set default model', $text);
        $this->assertStringContainsString('current: zai/glm-5.3', $text);
    }

    #[Test]
    public function continueNoLeavesSetupWithoutDefaultModelAsk(): void
    {
        $flow = $this->flow();
        [$screen, $terminal, $tui] = $this->mount($flow);

        $this->selectValue($screen, 'grok-cli');
        $this->selectValue($screen, 'yes'); // Enable?
        $this->selectValue($screen, 'no'); // Exit

        $this->assertFalse($tui->isRunning());
        $text = $this->plain($terminal);
        $this->assertStringNotContainsString('Set as your default model?', $text);
        $this->assertStringNotContainsString('Add another?', $text);
    }

    #[Test]
    public function doneImmediatelyReportsNothingChangedAndLeaves(): void
    {
        $flow = $this->flow();
        [$screen, , $tui] = $this->mount($flow);

        $this->selectValue($screen, 'done');

        $this->assertFalse($tui->isRunning());
        $this->assertSame('Nothing changed.', $this->hintText($screen));
    }

    /**
     * A real setup flow over the fixture catalog, with the given ai.providers settings
     * already loaded, writing to the isolated user settings file.
     *
     * @param array<string, array<string, mixed>> $providers ai.providers entries as written in settings.yaml
     */
    private function flow(array $providers = [], ?string $defaultModel = null, bool $emptyCatalog = false): ProvidersSetupFlow
    {
        $catalogPath = $this->tmpDir.'/ai-catalog.yaml';
        file_put_contents($catalogPath, $emptyCatalog ? "version: 1\nproviders: {}\n" : self::CATALOG);
        $configs = [];
        foreach ($providers as $id => $provider) {
            $configs[$id] = AiProviderConfig::fromArray($provider, $id);
        }
        $appConfig = new AppConfig(
            tui: new TuiConfig(theme: 'default'),
            logging: new LoggingConfig(logDir: $this->tmpDir.'/logs'),
            cwd: $this->projectDir,
            ai: new AiConfig(defaultModel: $defaultModel, providers: $configs),
            raw: ['ai' => ['providers' => $providers]],
        );

        return new ProvidersSetupFlow(
            new AiCatalog($catalogPath, $this->homeDir),
            new SettingsOverrideWriter(new SettingsPathResolver($this->projectDir, $this->homeDir), PropertyAccess::createPropertyAccessor(), new Filesystem()),
            $appConfig,
            SettingsLayerEnum::User,
            $this->projectDir,
        );
    }

    private function settingsPath(): string
    {
        return $this->homeDir.'/.hatfield/settings.yaml';
    }

    /** @return array<string, array<string, mixed>> ai.providers as written to the user settings file */
    private function savedProviders(): array
    {
        $this->assertFileExists($this->settingsPath());

        return Yaml::parseFile($this->settingsPath())['ai']['providers'] ?? [];
    }

    /**
     * @return array{0: SetupScreen, 1: VirtualTerminal, 2: Tui}
     */
    private function mount(ProvidersSetupFlow $flow, int $columns = 100): array
    {
        $terminal = new VirtualTerminal(columns: $columns, rows: 40);
        $tui = new Tui(terminal: $terminal);
        $screen = new SetupScreen($flow);
        $pane = new ContainerWidget();
        $tui->add($pane);
        // As in the setup TUI: leaving the providers pane stops the application.
        $screen->mount($tui, $pane, $tui->stop(...));
        $tui->start();
        $tui->requestRender(force: true);
        $tui->processRender();

        return [$screen, $terminal, $tui];
    }

    private function plain(VirtualTerminal $terminal): string
    {
        $buffer = new ScreenBuffer(
            width: $terminal->getColumns(),
            height: $terminal->getRows(),
        );
        $buffer->write($terminal->getOutput());

        return $buffer->getScreen();
    }

    private function phase(SetupScreen $screen): string
    {
        return (new \ReflectionProperty(SetupScreen::class, 'phase'))->getValue($screen);
    }

    private function selectValue(SetupScreen $screen, string $value): void
    {
        (new \ReflectionMethod(SetupScreen::class, 'onListSelect'))->invoke($screen, $value);
        $tui = (new \ReflectionProperty(SetupScreen::class, 'tui'))->getValue($screen);
        $tui->requestRender(force: true);
        $tui->processRender();
    }

    private function submitInput(SetupScreen $screen, string $value): void
    {
        (new \ReflectionMethod(SetupScreen::class, 'onInputSubmit'))->invoke($screen, trim($value));
        $tui = (new \ReflectionProperty(SetupScreen::class, 'tui'))->getValue($screen);
        $tui->requestRender(force: true);
        $tui->processRender();
    }

    private function changeSetting(SetupScreen $screen, string $id, string $value): void
    {
        (new \ReflectionMethod(SetupScreen::class, 'onCustomSettingChange'))->invoke($screen, $id, $value);
        $tui = (new \ReflectionProperty(SetupScreen::class, 'tui'))->getValue($screen);
        $tui->requestRender(force: true);
        $tui->processRender();
    }

    private function hintText(SetupScreen $screen): string
    {
        return (new \ReflectionProperty(SetupScreen::class, 'hintWidget'))->getValue($screen)->getText();
    }

    private function errorText(SetupScreen $screen): string
    {
        $errorWidget = (new \ReflectionProperty(SetupScreen::class, 'errorWidget'))->getValue($screen);

        return $errorWidget->getText();
    }
}
