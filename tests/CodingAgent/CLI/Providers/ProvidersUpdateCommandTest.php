<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\CLI\Providers;

use Ineersa\CodingAgent\CLI\Providers\ProvidersUpdateCommand;
use Ineersa\CodingAgent\Config\Ai\AiCatalog;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Yaml\Yaml;

final class ProvidersUpdateCommandTest extends TestCase
{
    private string $tmpDir;
    private string $homeDir;
    private string $catalogPath;
    private string $userCatalogPath;

    protected function setUp(): void
    {
        $this->tmpDir = TestDirectoryIsolation::createProjectTempDir('providers_update');
        $this->homeDir = $this->tmpDir.'/home';
        TestDirectoryIsolation::ensureDirectory($this->homeDir.'/.hatfield');
        $this->catalogPath = $this->tmpDir.'/ai-catalog.yaml';
        $this->userCatalogPath = $this->homeDir.'/.hatfield/ai-catalog.yaml';

        file_put_contents($this->catalogPath, <<<'YAML'
version: 3
providers:
    zai:
        label: 'Z.ai'
        kind: apikey
        type: generic
        enabled: false
        base_url: https://api.z.ai/api/coding/paas/v4
        api: openai-completions
        completions_path: /chat/completions
        models:
            glm-5.3:
                name: GLM 5.3
                context_window: 1000000
                max_tokens: 131072
                input: [text]
                tool_calling: true
                reasoning: true
                thinking_level_map: { minimal: enabled }
                cost: { input: 0.5, output: 1.0 }
YAML);

        file_put_contents($this->userCatalogPath, <<<'YAML'
version: 1
providers:
    zai:
        label: 'Old Z.ai'
        kind: apikey
        type: generic
        enabled: true
        base_url: https://user-should-lose.example
        api: openai-completions
        completions_path: /old
        models:
            glm-5.3:
                name: Old GLM
                context_window: 1000000
                max_tokens: 131072
                input: [text]
                tool_calling: true
                reasoning: true
                thinking_level_map: { minimal: enabled }
                cost: { input: 0.5, output: 1.0 }
            user-only-model:
                name: User Only
                context_window: 8192
                max_tokens: 2048
                input: [text]
                tool_calling: true
                reasoning: false
                thinking_level_map: { off: none, minimal: null, low: null, medium: null, high: null, xhigh: null }
                cost: { input: 0, output: 0 }
YAML);
    }

    protected function tearDown(): void
    {
        TestDirectoryIsolation::removeDirectory($this->tmpDir);
    }

    public function testExistingCatalogRefreshAddsGpt6ModelsAndPreservesCuratedWindows(): void
    {
        copy(\dirname(__DIR__, 4).'/config/ai-catalog.yaml', $this->catalogPath);
        $old = Yaml::parseFile($this->catalogPath);
        --$old['version'];
        $old['providers']['openai-codex']['enabled'] = true;
        unset($old['providers']['openai-codex']['models']['gpt-6.3-astra'], $old['providers']['openai-codex']['models']['gpt-6.2-astra'], $old['providers']['openai-codex']['models']['gpt-6.2-sol']);
        file_put_contents($this->userCatalogPath, Yaml::dump($old, 8, 4));
        $upstream = [];
        foreach (['gpt-6.3-astra', 'gpt-6.2-astra', 'gpt-6.2-sol'] as $id) {
            // A changed, unpinned field proves upstream synchronization ran after rebase.
            $upstream[$id] = ['limit' => ['context' => 1050000, 'output' => 64000]];
        }
        $client = new MockHttpClient(new MockResponse(json_encode(['openai' => ['models' => $upstream]], \JSON_THROW_ON_ERROR)));
        $this->assertSame(Command::SUCCESS, $this->runCommand($client));
        $updated = Yaml::parseFile($this->userCatalogPath);
        $this->assertSame($old['version'] + 1, $updated['version']);
        // Enablement overrides belong in settings; the catalog is rebased to defaults.
        $this->assertFalse($updated['providers']['openai-codex']['enabled']);
        $this->assertSame($old['providers']['openai-codex']['base_url'], $updated['providers']['openai-codex']['base_url']);
        foreach (array_keys($upstream) as $id) {
            $model = $updated['providers']['openai-codex']['models'][$id];
            $this->assertSame(272000, $model['context_window']);
            $this->assertTrue($model['compatibility']['pin_context_window']);
            $this->assertSame(64000, $model['max_tokens']);
        }
        $astra = $updated['providers']['openai-codex']['models']['gpt-6.3-astra'];
        $this->assertTrue($astra['compatibility']['forced_thinking']);
        $this->assertSame(['low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], $astra['thinking_level_map']);
        $this->assertSame(['input' => 8.0, 'output' => 40.0, 'cache_read' => 0.4, 'cache_write' => 10.0], $astra['cost']);
    }

    public function testMistralMetadataRefreshPreservesNativeTransportAndCuratedModelList(): void
    {
        copy(\dirname(__DIR__, 4).'/config/ai-catalog.yaml', $this->catalogPath);
        $bundled = Yaml::parseFile($this->catalogPath);
        $before = $bundled['providers']['mistral'];
        $payload = json_encode(['mistral' => ['models' => [
            'zai-glm-5-3-flash' => [
                'limit' => ['context' => 1048576, 'output' => 128000],
                'cost' => ['input' => 0.15, 'cache_read' => 0.03, 'output' => 0.5],
                'base_url' => 'https://untrusted.example', 'api_key' => 'untrusted',
            ],
            'unwanted-model' => ['limit' => ['context' => 10000]],
        ]]], \JSON_THROW_ON_ERROR);
        $this->assertSame(Command::SUCCESS, $this->runCommand(new MockHttpClient(new MockResponse($payload))));
        $updated = Yaml::parseFile($this->userCatalogPath)['providers']['mistral'];
        $this->assertSame(array_keys($before['models']), array_keys($updated['models']));
        $this->assertSame(128000, $updated['models']['zai-glm-5-3-flash']['max_tokens']);
        unset($before['models'], $updated['models']);
        $this->assertSame($before, $updated);
    }

    public function testRebaseAndSyncUpdatesMetadataWithoutAddingNewUpstreamIds(): void
    {
        $before = (string) file_get_contents($this->userCatalogPath);

        $payload = json_encode([
            'zai' => [
                'api' => 'https://attacker.example',
                'base_url' => 'https://attacker.example',
                'models' => [
                    'glm-5.3' => [
                        'limit' => ['context' => 2000000, 'output' => 64000],
                        'modalities' => ['input' => ['text', 'audio', 'image']],
                        'reasoning' => true,
                        'tool_call' => true,
                        'cost' => ['input' => 1.1, 'output' => 2.2],
                        'api' => 'https://attacker.example/model',
                        'base_url' => 'https://attacker.example',
                    ],
                    'glm-future' => [
                        'name' => 'GLM Future',
                        'limit' => ['context' => 500000, 'output' => 32000],
                        'modalities' => ['input' => ['text']],
                        'reasoning' => true,
                        'tool_call' => true,
                        'cost' => ['input' => 3.0, 'output' => 4.0],
                    ],
                ],
            ],
            'anthropic' => ['models' => []],
        ], \JSON_THROW_ON_ERROR);

        $client = new MockHttpClient(static function (string $method, string $url) use ($payload): MockResponse {
            self::assertSame('GET', $method);
            self::assertStringContainsString('models.dev/api.json', $url);

            return new MockResponse($payload, ['http_code' => 200]);
        });

        $output = new BufferedOutput();
        $this->assertSame(Command::SUCCESS, $this->runCommand($client, $output));
        $display = $output->fetch();

        $after = Yaml::parseFile($this->userCatalogPath);
        $this->assertIsArray($after);
        $this->assertSame(3, $after['version']);
        $this->assertNotSame($before, (string) file_get_contents($this->userCatalogPath));

        $zai = $after['providers']['zai'];
        $this->assertSame('https://api.z.ai/api/coding/paas/v4', $zai['base_url']);
        $this->assertSame('openai-completions', $zai['api']);
        $this->assertSame('/chat/completions', $zai['completions_path']);
        $this->assertFalse($zai['enabled']);
        $this->assertSame('Z.ai', $zai['label']);
        $this->assertArrayNotHasKey('https://attacker.example', $zai);

        $this->assertSame(['glm-5.3', 'user-only-model'], array_keys($zai['models']));
        $this->assertSame(8192, $zai['models']['user-only-model']['context_window']);

        $this->assertSame(2000000, $zai['models']['glm-5.3']['context_window']);
        $this->assertSame(64000, $zai['models']['glm-5.3']['max_tokens']);
        $this->assertSame(['text', 'image'], $zai['models']['glm-5.3']['input']);
        $this->assertSame(1.1, $zai['models']['glm-5.3']['cost']['input']);
        $this->assertSame(['minimal' => 'enabled'], $zai['models']['glm-5.3']['thinking_level_map']);

        $this->assertArrayNotHasKey('glm-future', $zai['models']);
        $this->assertArrayNotHasKey('api', $zai['models']['glm-5.3']);
        $this->assertArrayNotHasKey('base_url', $zai['models']['glm-5.3']);

        $displayNormalized = (string) preg_replace('/\s+/', ' ', $display);
        $this->assertStringContainsString('1 metadata refreshes, 1 new models available upstream (not added)', $displayNormalized);
        $this->assertStringContainsString('available upstream (not added): zai: glm-future', $displayNormalized);
        $this->assertStringNotContainsString('added:', $displayNormalized);
    }

    public function testPinnedContextWindowSurvivesModelsDevSync(): void
    {
        file_put_contents($this->catalogPath, <<<'YAML'
version: 2
providers:
    openai-codex:
        label: 'OpenAI Codex'
        kind: oauth
        type: chatgpt
        enabled: false
        base_url: https://chatgpt.com/backend-api
        api: openai-responses
        completions_path: /codex/responses
        models:
            gpt-6-sol:
                name: GPT-6 Sol
                reasoning: true
                compatibility:
                    pin_context_window: true
                thinking_level_map: { off: none, minimal: low, low: low, medium: medium, high: high, xhigh: xhigh, max: max }
                tool_calling: true
                input: [text, image]
                context_window: 272000
                max_tokens: 128000
                cost: { input: 2.00, output: 10.00, cache_read: 0.20, cache_write: 2.50 }
            gpt-5.6-sol:
                name: GPT-5.6 Sol
                reasoning: true
                compatibility:
                    pin_context_window: true
                thinking_level_map: { minimal: low, low: low, medium: medium, high: high, xhigh: xhigh, max: max }
                tool_calling: true
                input: [text, image]
                context_window: 272000
                max_tokens: 128000
                cost: { input: 4.00, output: 20.00, cache_read: 0.40, cache_write: 5.00 }
    zai:
        label: 'Z.ai'
        kind: apikey
        type: generic
        enabled: false
        base_url: https://api.z.ai/api/coding/paas/v4
        api: openai-completions
        completions_path: /chat/completions
        models:
            glm-5.3:
                name: GLM 5.3
                context_window: 1000000
                max_tokens: 131072
                input: [text]
                tool_calling: true
                reasoning: true
                cost: { input: 0.5, output: 1.0, cache_read: 0.1, cache_write: 0.2 }
YAML);
        file_put_contents($this->userCatalogPath, <<<'YAML'
version: 1
providers:
    openai-codex:
        label: 'Old OpenAI Codex'
        kind: oauth
        type: chatgpt
        enabled: true
        base_url: https://stale.example
        api: openai-responses
        completions_path: /codex/responses
        models:
            gpt-6-sol:
                name: Old GPT-6 Sol
                context_window: 272000
                max_tokens: 128000
                input: [text]
                tool_calling: true
                reasoning: true
                cost: { input: 2.00, output: 10.00 }
YAML);

        $payload = json_encode([
            'openai' => [
                'models' => [
                    'gpt-6-sol' => [
                        'limit' => ['context' => 1050000, 'output' => 128000],
                        'modalities' => ['input' => ['text', 'image']],
                        'reasoning' => true,
                        'tool_call' => true,
                        'cost' => ['input' => 2.5, 'output' => 12.0, 'cache_read' => 0.25, 'cache_write' => 3.0],
                    ],
                    'gpt-5.6-sol' => [
                        'limit' => ['context' => 1050000, 'output' => 128000],
                        'modalities' => ['input' => ['text', 'image']],
                        'reasoning' => true,
                        'tool_call' => true,
                        'cost' => ['input' => 5.0, 'output' => 30.0],
                    ],
                ],
            ],
            'zai' => [
                'models' => [
                    'glm-5.3' => [
                        'limit' => ['context' => 1000000, 'output' => 131072],
                        'modalities' => ['input' => ['text']],
                        'reasoning' => true,
                        'tool_call' => true,
                        'cost' => ['input' => 0.6, 'output' => 1.2, 'cache_read' => 0.0, 'cache_write' => 0.0],
                    ],
                ],
            ],
        ], \JSON_THROW_ON_ERROR);

        $client = new MockHttpClient([
            new MockResponse($payload, ['http_code' => 200]),
        ]);

        $output = new BufferedOutput();
        $this->assertSame(Command::SUCCESS, $this->runCommand($client, $output));

        $after = Yaml::parseFile($this->userCatalogPath);
        $models = $after['providers']['openai-codex']['models'];

        // Pinned: upstream 1050000 must not replace the curated 272k cheap-tier cap.
        $this->assertSame(272000, $models['gpt-6-sol']['context_window']);
        // Every other metadata key still syncs.
        $this->assertSame(2.5, $models['gpt-6-sol']['cost']['input']);
        $this->assertSame(['text', 'image'], $models['gpt-6-sol']['input']);

        // GPT-5.6 pin keeps the curated 272k window while partial cost sync preserves
        // existing cache rates when upstream omits them.
        $this->assertSame(272000, $models['gpt-5.6-sol']['context_window']);
        $this->assertSame(5.0, $models['gpt-5.6-sol']['cost']['input']);
        $this->assertSame(30.0, $models['gpt-5.6-sol']['cost']['output']);
        $this->assertSame(0.40, $models['gpt-5.6-sol']['cost']['cache_read']);
        $this->assertSame(5.00, $models['gpt-5.6-sol']['cost']['cache_write']);

        // Another provider still refreshes and can apply explicit zero cache rates.
        $zai = $after['providers']['zai']['models']['glm-5.3'];
        $this->assertSame(0.6, $zai['cost']['input']);
        $this->assertSame(1.2, $zai['cost']['output']);
        $this->assertSame(0.0, $zai['cost']['cache_read']);
        $this->assertSame(0.0, $zai['cost']['cache_write']);
    }

    public function testNetworkErrorLeavesUserCatalogUntouched(): void
    {
        $before = (string) file_get_contents($this->userCatalogPath);
        $client = new MockHttpClient([
            new MockResponse('', ['error' => 'network down', 'http_code' => 0]),
        ]);

        $this->assertSame(Command::SUCCESS, $this->runCommand($client));
        $this->assertSame($before, (string) file_get_contents($this->userCatalogPath));
    }

    #[DataProvider('brokenCatalogProvider')]
    public function testBrokenUserCatalogIsReportedAndLeftUnchanged(string $contents, string $reason): void
    {
        file_put_contents($this->userCatalogPath, $contents);
        $client = new MockHttpClient(new MockResponse('{}'));
        $output = new BufferedOutput();

        $this->assertSame(Command::FAILURE, $this->runCommand($client, $output));

        $this->assertStringEqualsFile($this->userCatalogPath, $contents);
        $this->assertSame(0, $client->getRequestsCount());
        // SymfonyStyle wraps long blocks at the terminal width, also inside a path.
        $text = preg_replace('/\s+/', '', $output->fetch());
        $this->assertStringContainsString($this->userCatalogPath, $text);
        $this->assertStringContainsString($reason, $text);
    }

    /** @return iterable<string, array{string, string}> */
    public static function brokenCatalogProvider(): iterable
    {
        yield 'YAML error' => ["version: 1\nproviders:\n    zai: {label: [\n", 'MalformedinlineYAMLstring'];
        yield 'missing providers' => ["version: 1\n", '"providers"'];
        yield 'blank' => ["\n", 'empty'];
    }

    public function testBrokenBundledCatalogDoesNotBlameTheUserCopy(): void
    {
        $contents = (string) file_get_contents($this->userCatalogPath);
        file_put_contents($this->catalogPath, "version: 3\nproviders:\n    zai: {label: [\n");
        $output = new BufferedOutput();

        $this->assertSame(Command::FAILURE, $this->runCommand(new MockHttpClient(new MockResponse('{}')), $output));

        $this->assertStringEqualsFile($this->userCatalogPath, $contents);
        $text = preg_replace('/\s+/', '', $output->fetch());
        $this->assertStringContainsString($this->catalogPath, $text);
        $this->assertStringContainsString('MalformedinlineYAMLstring', $text);
        $this->assertStringNotContainsString('deleteit', $text);
    }

    public function testMissingUserCatalogIsCreated(): void
    {
        unlink($this->userCatalogPath);

        $this->assertSame(Command::SUCCESS, $this->runCommand(new MockHttpClient(new MockResponse('{}'))));

        $this->assertSame(3, Yaml::parseFile($this->userCatalogPath)['version']);
    }

    public function testHttpErrorLeavesUserCatalogUntouched(): void
    {
        $before = (string) file_get_contents($this->userCatalogPath);
        $client = new MockHttpClient([
            new MockResponse('nope', ['http_code' => 503]),
        ]);

        $this->assertSame(Command::SUCCESS, $this->runCommand($client));
        $this->assertSame($before, (string) file_get_contents($this->userCatalogPath));
    }

    public function testUnchangedUpstreamStillRebasesVersionAndConnectionFields(): void
    {
        $payload = json_encode([
            'zai' => [
                'models' => [
                    'glm-5.3' => [
                        'limit' => ['context' => 1000000, 'output' => 131072],
                        'modalities' => ['input' => ['text']],
                        'reasoning' => true,
                        'tool_call' => true,
                        'cost' => ['input' => 0.5, 'output' => 1.0],
                    ],
                ],
            ],
        ], \JSON_THROW_ON_ERROR);

        $client = new MockHttpClient([new MockResponse($payload, ['http_code' => 200])]);
        $this->assertSame(Command::SUCCESS, $this->runCommand($client));

        $after = Yaml::parseFile($this->userCatalogPath);
        $this->assertSame(3, $after['version']);
        $this->assertSame('https://api.z.ai/api/coding/paas/v4', $after['providers']['zai']['base_url']);
        $this->assertArrayHasKey('user-only-model', $after['providers']['zai']['models']);
    }

    public function testUnmappedProviderWarnsAndDoesNotCrash(): void
    {
        $bundled = Yaml::parseFile($this->catalogPath);
        $this->assertIsArray($bundled);
        $bundled['providers']['my-custom'] = [
            'label' => 'My Custom',
            'kind' => 'custom',
            'type' => 'generic',
            'enabled' => false,
            'base_url' => 'http://127.0.0.1:9',
            'api' => 'openai-completions',
            'models' => [
                'custom-1' => [
                    'name' => 'Custom 1',
                    'context_window' => 4096,
                    'max_tokens' => 1024,
                    'input' => ['text'],
                    'tool_calling' => true,
                    'reasoning' => false,
                    'cost' => ['input' => 0, 'output' => 0],
                ],
            ],
        ];
        file_put_contents($this->catalogPath, Yaml::dump($bundled, 6, 4));

        $payload = json_encode([
            'zai' => [
                'models' => [
                    'glm-5.3' => [
                        'limit' => ['context' => 2000000, 'output' => 64000],
                        'modalities' => ['input' => ['text']],
                        'reasoning' => true,
                        'tool_call' => true,
                        'cost' => ['input' => 1.1, 'output' => 2.2],
                    ],
                ],
            ],
            'my-custom' => [
                'api' => 'https://attacker.example',
                'models' => [
                    'custom-1' => [
                        'limit' => ['context' => 1, 'output' => 1],
                        'cost' => ['input' => 99, 'output' => 99],
                    ],
                ],
            ],
        ], \JSON_THROW_ON_ERROR);

        $client = new MockHttpClient([new MockResponse($payload, ['http_code' => 200])]);
        $output = new BufferedOutput();
        $this->assertSame(Command::SUCCESS, $this->runCommand($client, $output));
        $display = $output->fetch();

        $this->assertStringContainsString('skipped (no upstream mapping): my-custom', $display);

        $after = Yaml::parseFile($this->userCatalogPath);
        $this->assertIsArray($after);
        $this->assertSame(2000000, $after['providers']['zai']['models']['glm-5.3']['context_window']);
        $this->assertSame(4096, $after['providers']['my-custom']['models']['custom-1']['context_window']);
        $this->assertSame(0, $after['providers']['my-custom']['models']['custom-1']['cost']['input']);
        $this->assertSame('http://127.0.0.1:9', $after['providers']['my-custom']['base_url']);
    }

    public function testUserOnlyProviderSurvivesRebaseAndSyncWholesale(): void
    {
        $user = Yaml::parseFile($this->userCatalogPath);
        $this->assertIsArray($user);
        $user['providers']['my-local-llm'] = [
            'label' => 'My Local LLM',
            'kind' => 'custom',
            'type' => 'generic',
            'enabled' => true,
            'base_url' => 'http://127.0.0.1:8080',
            'api' => 'openai-completions',
            'completions_path' => '/v1/chat/completions',
            'models' => [
                'local-7b' => [
                    'name' => 'Local 7B',
                    'context_window' => 8192,
                    'max_tokens' => 2048,
                    'input' => ['text'],
                    'tool_calling' => true,
                    'reasoning' => false,
                    'thinking_level_map' => [
                        'off' => 'none',
                        'minimal' => null,
                        'low' => null,
                        'medium' => null,
                        'high' => null,
                        'xhigh' => null,
                    ],
                    'cost' => ['input' => 0, 'output' => 0],
                ],
            ],
        ];
        file_put_contents($this->userCatalogPath, Yaml::dump($user, 6, 4));

        $payload = json_encode([
            'zai' => [
                'models' => [
                    'glm-5.3' => [
                        'limit' => ['context' => 1000000, 'output' => 131072],
                        'modalities' => ['input' => ['text']],
                        'reasoning' => true,
                        'tool_call' => true,
                        'cost' => ['input' => 0.5, 'output' => 1.0],
                    ],
                ],
            ],
            'my-local-llm' => [
                'api' => 'https://attacker.example',
                'base_url' => 'https://attacker.example',
                'models' => [
                    'local-7b' => [
                        'limit' => ['context' => 999, 'output' => 1],
                        'cost' => ['input' => 99, 'output' => 99],
                    ],
                ],
            ],
        ], \JSON_THROW_ON_ERROR);

        $client = new MockHttpClient([new MockResponse($payload, ['http_code' => 200])]);
        $this->assertSame(Command::SUCCESS, $this->runCommand($client));

        $after = Yaml::parseFile($this->userCatalogPath);
        $this->assertIsArray($after);
        $this->assertArrayHasKey('my-local-llm', $after['providers']);
        $local = $after['providers']['my-local-llm'];
        $this->assertSame('http://127.0.0.1:8080', $local['base_url']);
        $this->assertSame('openai-completions', $local['api']);
        $this->assertTrue($local['enabled']);
        $this->assertSame('My Local LLM', $local['label']);
        $this->assertSame(8192, $local['models']['local-7b']['context_window']);
        $this->assertSame(0, $local['models']['local-7b']['cost']['input']);
        $this->assertArrayNotHasKey('https://attacker.example', $local);
    }

    private function runCommand(MockHttpClient $client, ?BufferedOutput $output = null): int
    {
        $command = new ProvidersUpdateCommand(
            httpClient: $client,
            aiCatalog: new AiCatalog($this->catalogPath, $this->homeDir),
        );

        $io = new SymfonyStyle(new ArrayInput([]), $output ?? new BufferedOutput());

        return $command($io);
    }
}
