<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Config\Ai;

use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\CodingAgent\Config\Ai\AiCatalog;
use Ineersa\CodingAgent\Config\Ai\AiConfig;
use Ineersa\CodingAgent\Config\AppConfigLoader;
use Ineersa\CodingAgent\Config\SettingsPathResolver;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AiCatalogTest extends TestCase
{
    private string $tmpDir;
    private string $homeDir;
    private string $catalogPath;

    protected function setUp(): void
    {
        $this->tmpDir = TestDirectoryIsolation::createProjectTempDir('ai_catalog');
        $this->homeDir = $this->tmpDir.'/home';
        TestDirectoryIsolation::ensureDirectory($this->homeDir);
        $this->catalogPath = $this->tmpDir.'/ai-catalog.yaml';

        file_put_contents($this->catalogPath, <<<'YAML'
version: 2
providers:
    zai:
        label: 'Z.ai'
        kind: apikey
        type: generic
        enabled: false
        base_url: https://api.z.ai/api/coding/paas/v4
        api: openai-completions
        completions_path: /chat/completions
        auth_command: null
        models:
            glm-5.3:
                name: GLM 5.3
                context_window: 1000000
                max_tokens: 131072
                input: [text]
                tool_calling: true
                reasoning: true
                thinking_level_map: { minimal: enabled }
                cost: { input: 0, output: 0 }
    deepseek:
        type: generic
        enabled: false
        base_url: https://api.deepseek.com
        api: openai-completions
        models:
            deepseek-v4-flash:
                name: DeepSeek V4 Flash
                context_window: 1000000
                max_tokens: 384000
                input: [text]
                tool_calling: true
                reasoning: true
                cost: { input: 0.14, output: 0.28 }
YAML);
    }

    protected function tearDown(): void
    {
        TestDirectoryIsolation::removeDirectory($this->tmpDir);
    }

    public function testBootstrapCopiesBundledCatalogToUserPath(): void
    {
        $userPath = $this->homeDir.'/.hatfield/ai-catalog.yaml';
        $this->assertFileDoesNotExist($userPath);

        $ai = AiConfig::fromArray($this->catalog()->loadProviders()['ai']);

        $this->assertFileExists($userPath);
        $this->assertSame('0600', substr(\sprintf('%o', fileperms($userPath)), -4));
        $this->assertArrayHasKey('glm-5.3', $ai->providers['zai']->models);
        $this->assertSame(1000000, $ai->providers['zai']->models['glm-5.3']->contextWindow);
        $this->assertSame('https://api.z.ai/api/coding/paas/v4', $ai->providers['zai']->baseUrl);
    }

    public function testReadOnlyLoadUsesBundledCatalogWithoutCreatingUserCopy(): void
    {
        $catalog = new AiCatalog($this->catalogPath, $this->homeDir, bootstrapUserCatalog: false);
        $this->assertArrayHasKey('zai', AiConfig::fromArray($catalog->loadProviders()['ai'])->providers);
        $this->assertFileDoesNotExist($catalog->userCatalogPath());
    }

    public function testBundledGpt62ModelsPreserveCuratedMetadata(): void
    {
        $raw = (new AiCatalog(\dirname(__DIR__, 4).'/config/ai-catalog.yaml', $this->homeDir))->loadProviders()['ai'];
        $ai = AiConfig::fromArray($raw);
        foreach (['astra' => [8.0, 40.0, 0.4, 10.0], 'sol' => [2.0, 10.0, 0.1, 2.5]] as $family => $cost) {
            $model = $ai->providers['openai-codex']->models['gpt-6.2-'.$family];
            $this->assertSame('GPT-6.2 '.ucfirst($family), $model->name);
            $this->assertSame(272000, $model->contextWindow);
            $this->assertSame(128000, $raw['providers']['openai-codex']['models']['gpt-6.2-'.$family]['max_tokens']);
            $this->assertSame(['text', 'image'], $model->input);
            $this->assertTrue($model->reasoning);
            $this->assertTrue($model->toolCalling);
            $this->assertTrue($model->compatibility?->pinContextWindow);
            $this->assertSame(['minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], $model->thinkingLevelMap);
            $this->assertSame($cost, [$model->cost?->input, $model->cost?->output, $model->cost?->cacheRead, $model->cost?->cacheWrite]);
        }
    }

    public function testBundledCatalogIncludesCurrentPiModels(): void
    {
        $catalog = new AiCatalog(
            \dirname(__DIR__, 4).'/config/ai-catalog.yaml',
            $this->homeDir,
        );
        $ai = AiConfig::fromArray($catalog->loadProviders()['ai']);

        $glm = $ai->providers['zai']->models['glm-5.3'];
        $this->assertSame(
            ['low' => 'low', 'high' => 'high', 'max' => 'max'],
            $glm->thinkingLevelMap,
        );
        $this->assertTrue($glm->compatibility?->supportsReasoningEffort);
        $this->assertTrue($glm->compatibility?->zaiToolStream);
        $this->assertTrue($glm->compatibility?->forcedThinking);

        $glmFlash = $ai->providers['zai']->models['glm-5.3-flash'];
        $this->assertSame(['text', 'image', 'video', 'pdf'], $glmFlash->input);
        $this->assertSame(1000000, $glmFlash->contextWindow);
        $this->assertSame(131072, $catalog->loadProviders()['ai']['providers']['zai']['models']['glm-5.3-flash']['max_tokens']);
        $this->assertSame($glm->thinkingLevelMap, $glmFlash->thinkingLevelMap);
        $this->assertTrue($glmFlash->compatibility?->supportsReasoningEffort);
        $this->assertTrue($glmFlash->compatibility?->zaiToolStream);
        $this->assertTrue($glmFlash->compatibility?->forcedThinking);

        $glm54 = $ai->providers['zai']->models['glm-5.4'];
        $this->assertSame('GLM 5.4', $glm54->name);
        $this->assertSame(['text', 'image', 'video', 'pdf'], $glm54->input);
        $this->assertSame(1000000, $glm54->contextWindow);
        $this->assertSame(131072, $catalog->loadProviders()['ai']['providers']['zai']['models']['glm-5.4']['max_tokens']);
        $this->assertSame($glm->thinkingLevelMap, $glm54->thinkingLevelMap);
        $this->assertTrue($glm54->compatibility?->supportsReasoningEffort);
        $this->assertTrue($glm54->compatibility?->zaiToolStream);
        $this->assertTrue($glm54->compatibility?->forcedThinking);
        $this->assertTrue($glm54->toolCalling);
        $this->assertTrue($glm54->reasoning);
        // GLM-5.4 is Coding Plan only and has no published pay-as-you-go rates.
        $this->assertNull($glm54->cost);

        $astra = $ai->providers['openai-codex']->models['gpt-6-astra'];
        $this->assertSame(272000, $astra->contextWindow);
        $this->assertSame(128000, $catalog->loadProviders()['ai']['providers']['openai-codex']['models']['gpt-6-astra']['max_tokens']);
        $this->assertSame(
            ['minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'],
            $astra->thinkingLevelMap,
        );
        $this->assertTrue($astra->compatibility?->pinContextWindow);

        $sol61 = $ai->providers['openai-codex']->models['gpt-6.1-sol'];
        $this->assertSame(272000, $sol61->contextWindow);
        $this->assertSame(128000, $catalog->loadProviders()['ai']['providers']['openai-codex']['models']['gpt-6.1-sol']['max_tokens']);
        $this->assertSame(['text', 'image'], $sol61->input);
        $this->assertSame(
            ['minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'],
            $sol61->thinkingLevelMap,
        );
        $this->assertTrue($sol61->compatibility?->pinContextWindow);
        $this->assertTrue($sol61->toolCalling);
        $this->assertTrue($sol61->reasoning);
        $this->assertSame(2.0, $sol61->cost?->input);
        $this->assertSame(10.0, $sol61->cost?->output);
        $this->assertSame(0.1, $sol61->cost?->cacheRead);
        $this->assertSame(2.5, $sol61->cost?->cacheWrite);

        $sol = $ai->providers['openai-codex']->models['gpt-6-sol'];
        $this->assertSame(272000, $sol->contextWindow);
        $this->assertSame(128000, $catalog->loadProviders()['ai']['providers']['openai-codex']['models']['gpt-6-sol']['max_tokens']);
        $this->assertSame(['text', 'image'], $sol->input);
        $this->assertSame(
            ['off' => 'none', 'minimal' => 'low', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'],
            $sol->thinkingLevelMap,
        );
        $this->assertTrue($sol->compatibility?->pinContextWindow);
        $this->assertTrue($sol->toolCalling);
        $this->assertTrue($sol->reasoning);
        $this->assertSame(2.0, $sol->cost?->input);
        $this->assertSame(10.0, $sol->cost?->output);
        $this->assertSame(0.2, $sol->cost?->cacheRead);
        $this->assertSame(2.5, $sol->cost?->cacheWrite);

        $luna = $ai->providers['openai-codex']->models['gpt-6-luna'];
        $this->assertSame(272000, $luna->contextWindow);
        $this->assertSame(128000, $catalog->loadProviders()['ai']['providers']['openai-codex']['models']['gpt-6-luna']['max_tokens']);
        $this->assertSame(['text', 'image'], $luna->input);
        $this->assertSame($sol->thinkingLevelMap, $luna->thinkingLevelMap);
        $this->assertTrue($luna->compatibility?->pinContextWindow);
        $this->assertTrue($luna->toolCalling);
        $this->assertTrue($luna->reasoning);
        $this->assertSame(0.1, $luna->cost?->input);
        $this->assertSame(0.5, $luna->cost?->output);
        $this->assertSame(0.01, $luna->cost?->cacheRead);
        $this->assertSame(0.125, $luna->cost?->cacheWrite);
    }

    public function testBundledOpenCodeGoUsesApiKeyAndSelectedModels(): void
    {
        $catalog = new AiCatalog(\dirname(__DIR__, 4).'/config/ai-catalog.yaml', $this->homeDir);
        $source = $catalog->readBundledCatalog();
        $this->assertNotNull($source);
        $this->assertSame('apikey', $source['providers']['opencode-go']['kind']);
        $this->assertArrayNotHasKey('api', $source['providers']['opencode-go']);
        $this->assertArrayNotHasKey('supports_developer_role', $source['providers']['opencode-go']['compatibility']);

        $ai = AiConfig::fromArray($catalog->loadProviders()['ai']);
        $go = $ai->providers['opencode-go'];
        $this->assertFalse($go->enabled);
        $this->assertSame('opencode-go', $go->type);
        $this->assertSame('https://opencode.ai/zen/go/v1', $go->baseUrl);
        $this->assertSame('env:OPENCODE_API_KEY', $go->apiKey);
        $this->assertSame('/chat/completions', $go->completionsPath);
        $this->assertTrue($go->supportsThinkingLevels);
        $this->assertTrue($go->compatibility?->supportsReasoningEffort);
        $this->assertSame(
            ['deepseek-v4.1-flash', 'muse-spark-1.3-contributor', 'space-bunny-free', 'longcat-2.5-preview-free'],
            array_keys($go->models),
        );
        $this->assertTrue($go->models['deepseek-v4.1-flash']->toolCalling);
        $this->assertSame(1000000, $go->models['deepseek-v4.1-flash']->contextWindow);
        $this->assertSame(['low' => 'low', 'high' => 'high', 'max' => 'max'], $go->models['deepseek-v4.1-flash']->thinkingLevelMap);
        $this->assertSame('deepseek', $go->models['deepseek-v4.1-flash']->compatibility?->thinkingFormat);
        $this->assertTrue($go->models['deepseek-v4.1-flash']->compatibility?->requiresReasoningContentOnAssistantMessages);
        $this->assertSame('chatgpt', $go->models['muse-spark-1.3-contributor']->compatibility?->thinkingFormat);
        $this->assertSame([], $go->models['longcat-2.5-preview-free']->thinkingLevelMap);
    }

    #[DataProvider('brokenCatalogProvider')]
    public function testBrokenUserCopyFallsBackToBundledWithReasonAndStaysUnchanged(string $contents, string $reason): void
    {
        $userPath = $this->homeDir.'/.hatfield/ai-catalog.yaml';
        TestDirectoryIsolation::ensureDirectory($this->homeDir.'/.hatfield');
        file_put_contents($userPath, $contents);
        $catalog = $this->catalog();

        $ai = AiConfig::fromArray($catalog->loadProviders()['ai']);

        $this->assertSame(1000000, $ai->providers['zai']->models['glm-5.3']->contextWindow);
        $this->assertSame('https://api.z.ai/api/coding/paas/v4', $ai->providers['zai']->baseUrl);
        $this->assertStringEqualsFile($userPath, $contents);
        $this->assertStringContainsString($userPath, (string) $catalog->userCatalogError());
        $this->assertStringContainsString($reason, (string) $catalog->userCatalogError());
    }

    /** @return iterable<string, array{string, string}> */
    public static function brokenCatalogProvider(): iterable
    {
        yield 'YAML error' => ["version: 1\nproviders:\n    zai: {label: [\n", 'Malformed inline YAML string'];
        yield 'not a mapping' => ["just text\n", 'not a mapping'];
        yield 'missing providers' => ["version: 1\n", '"providers"'];
        yield 'providers not a mapping' => ["version: 1\nproviders: none\n", '"providers"'];
        yield 'blank' => [" \n", 'empty'];
    }

    public function testUnreadableUserCopyIsReportedAndNotReplaced(): void
    {
        $userPath = $this->homeDir.'/.hatfield/ai-catalog.yaml';
        TestDirectoryIsolation::ensureDirectory($this->homeDir.'/.hatfield');
        file_put_contents($userPath, "version: 1\nproviders: {mine: {}}\n");
        chmod($userPath, 0o000);
        if (is_readable($userPath)) {
            $this->markTestSkipped('File permissions do not restrict this user.');
        }

        $catalog = $this->catalog();
        $this->assertArrayHasKey('zai', $catalog->loadProviders()['ai']['providers']);
        $this->assertStringContainsString('Permission denied', (string) $catalog->userCatalogError());

        chmod($userPath, 0o600);
        $this->assertStringEqualsFile($userPath, "version: 1\nproviders: {mine: {}}\n");
    }

    public function testBrokenBundledCatalogDoesNotDisableAValidUserCopy(): void
    {
        $this->catalog()->ensureUserCatalog();
        file_put_contents($this->catalogPath, "version: 3\nproviders:\n    zai: {label: [\n");
        $logger = new TestLogger();
        $catalog = $this->catalog($logger);

        $this->assertArrayHasKey('zai', $catalog->loadProviders()['ai']['providers']);
        $this->assertNull($catalog->userCatalogError());
        $this->assertFalse($catalog->isBundledNewerThanUser());
        $this->assertStringContainsString($this->catalogPath, $logger->records[0]['message']);
        $this->assertStringContainsString('Malformed inline YAML string', $logger->records[0]['message']);
    }

    public function testMissingUserCopyIsNotAnError(): void
    {
        $catalog = new AiCatalog($this->catalogPath, $this->homeDir, bootstrapUserCatalog: false);

        $this->assertArrayHasKey('zai', $catalog->loadProviders()['ai']['providers']);
        $this->assertNull($catalog->userCatalogError());
        $this->assertNull($catalog->readUserCatalog());
    }

    public function testBundledNewerThanUserLogsWarning(): void
    {
        TestDirectoryIsolation::ensureDirectory($this->homeDir.'/.hatfield');
        file_put_contents($this->homeDir.'/.hatfield/ai-catalog.yaml', <<<'YAML'
version: 1
providers:
    zai:
        type: generic
        enabled: false
        base_url: https://api.z.ai/api/coding/paas/v4
        api: openai-completions
        models:
            glm-5.3:
                name: GLM 5.3
                context_window: 1000000
                max_tokens: 131072
                input: [text]
                tool_calling: true
                reasoning: true
YAML);

        $logger = new TestLogger();
        $this->catalog($logger)->loadProviders();

        $warnings = array_values(array_filter(
            $logger->records,
            static fn (array $r): bool => 'warning' === $r['level'],
        ));
        $this->assertNotEmpty($warnings);
        $this->assertStringContainsString('`hatfield providers:update`', (string) $warnings[0]['message']);
        $this->assertStringContainsString('version 2', (string) $warnings[0]['message']);
    }

    public function testSameOrNewerUserVersionIsSilent(): void
    {
        TestDirectoryIsolation::ensureDirectory($this->homeDir.'/.hatfield');
        file_put_contents($this->homeDir.'/.hatfield/ai-catalog.yaml', <<<'YAML'
version: 2
providers:
    zai:
        type: generic
        enabled: false
        base_url: https://api.z.ai/api/coding/paas/v4
        api: openai-completions
        models:
            glm-5.3:
                name: GLM 5.3
                context_window: 1000000
                max_tokens: 131072
                input: [text]
                tool_calling: true
                reasoning: true
YAML);

        $logger = new TestLogger();
        $this->catalog($logger)->loadProviders();
        $warnings = array_values(array_filter(
            $logger->records,
            static fn (array $r): bool => 'warning' === $r['level'],
        ));
        $this->assertSame([], $warnings);
    }

    public function testIsBundledNewerThanUserQuery(): void
    {
        TestDirectoryIsolation::ensureDirectory($this->homeDir.'/.hatfield');
        file_put_contents($this->homeDir.'/.hatfield/ai-catalog.yaml', <<<'YAML'
version: 1
providers:
    zai:
        type: generic
        enabled: false
        base_url: https://api.z.ai/api/coding/paas/v4
        api: openai-completions
        models:
            glm-5.3:
                name: GLM 5.3
                context_window: 1000000
                max_tokens: 131072
                input: [text]
                tool_calling: true
                reasoning: true
YAML);

        $catalog = $this->catalog();
        $this->assertTrue($catalog->isBundledNewerThanUser());

        file_put_contents($this->homeDir.'/.hatfield/ai-catalog.yaml', str_replace(
            'version: 1',
            'version: 2',
            (string) file_get_contents($this->homeDir.'/.hatfield/ai-catalog.yaml'),
        ));
        $this->assertFalse($catalog->isBundledNewerThanUser());
    }

    public function testLoaderMergePrecedenceScalarWinWholesaleModelsUnknownPassthrough(): void
    {
        $defaultsPath = $this->tmpDir.'/defaults.yaml';
        file_put_contents($defaultsPath, "tui:\n    theme: cyberpunk\n");

        $cwd = $this->tmpDir.'/project';
        TestDirectoryIsolation::ensureDirectory($cwd.'/.hatfield');
        TestDirectoryIsolation::ensureDirectory($this->homeDir.'/.hatfield');

        file_put_contents($this->homeDir.'/.hatfield/settings.yaml', <<<'YAML'
ai:
    providers:
        zai:
            enabled: true
            api_key: env:ZAI_API_KEY
            models:
                glm-5.3:
                    name: Pinned GLM
                    context_window: 111
                    max_tokens: 222
                    input: [text]
                    tool_calling: true
                    reasoning: true
        custom-runpod:
            type: generic
            enabled: true
            base_url: https://runpod.example/v1
            api: openai-completions
            models:
                my-model:
                    name: My Model
                    context_window: 8192
                    max_tokens: 2048
                    input: [text]
YAML);

        file_put_contents($cwd.'/.hatfield/settings.yaml', <<<'YAML'
ai:
    providers:
        zai:
            base_url: https://project-override.example
YAML);

        $loader = new AppConfigLoader(
            new SettingsPathResolver(appRoot: '/app', homeDir: $this->homeDir),
            aiCatalog: $this->catalog(),
        );
        $effective = $loader->load($defaultsPath, $cwd)->effective;
        $ai = AiConfig::fromArray($effective['ai']);

        $this->assertTrue($ai->providers['zai']->enabled);
        $this->assertSame('env:ZAI_API_KEY', $ai->providers['zai']->apiKey);
        $this->assertSame('https://project-override.example', $ai->providers['zai']->baseUrl);
        $this->assertSame(['glm-5.3'], array_keys($ai->providers['zai']->models));
        $this->assertSame('Pinned GLM', $ai->providers['zai']->models['glm-5.3']->name);
        $this->assertSame(111, $ai->providers['zai']->models['glm-5.3']->contextWindow);
        $this->assertArrayHasKey('deepseek', $ai->providers);
        $this->assertFalse($ai->providers['deepseek']->enabled);
        $this->assertArrayHasKey('custom-runpod', $ai->providers);
        $this->assertSame('https://runpod.example/v1', $ai->providers['custom-runpod']->baseUrl);
        $this->assertSame(['my-model'], array_keys($ai->providers['custom-runpod']->models));
    }

    private function catalog(?TestLogger $logger = null): AiCatalog
    {
        return new AiCatalog($this->catalogPath, $this->homeDir, $logger);
    }
}
