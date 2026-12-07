<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Support;

use Symfony\AI\Platform\Test\Replay\CassetteHttpClient;
use Symfony\AI\Platform\Test\Replay\HttpCassette;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/** Selects one cassette per scenario; Symfony owns request verification and replay. */
final class ProviderCassetteHttpClientFactory
{
    /**
     * @param string|null $draftCassette            Where the draft bridge request is recorded
     * @param string|null $mcpCapture               Where a live MCP provider exchange is recorded
     * @param string|null $scriptedProviderCassette Where every request to a scripted provider is recorded
     */
    public static function forTestContainer(?string $draftCassette, ?string $mcpCapture = null, ?string $scriptedProviderCassette = null): CassetteHttpClient
    {
        if (null !== $mcpCapture && '' !== $mcpCapture) {
            $home = getenv('HOME');
            if (false === $home || $home !== realpath($home) || !str_starts_with(basename($home), 'test-mcp-live-') || $mcpCapture !== $home.'/mcp-provider.json' || is_link($mcpCapture)) {
                throw new \RuntimeException('Live MCP capture requires an isolated controller fixture home.');
            }

            return new CassetteHttpClient(new HttpCassette($mcpCapture), HttpClient::create(['max_redirects' => 0]), record: true);
        }
        if (null !== $scriptedProviderCassette && '' !== $scriptedProviderCassette) {
            $home = getenv('HOME');
            if (false === $home || $home !== realpath($home) || is_link($home)
                || $scriptedProviderCassette !== $home.'/llm-cassette.json' || is_link($scriptedProviderCassette)
                || !is_dir($home.'/.hatfield') || !str_starts_with(basename($home), 'test-acp-')) {
                throw new \RuntimeException('A scripted provider requires an isolated ACP fixture home.');
            }

            // The provider is a fixture of the loopback interface named by the settings; each request is recorded as a capture is.
            return new CassetteHttpClient(new HttpCassette($scriptedProviderCassette), HttpClient::create(['max_redirects' => 0]), record: true);
        }
        if (null === $draftCassette || '' === $draftCassette) {
            return self::offline();
        }

        $home = getenv('HOME');
        if (false === $home || $draftCassette !== $home.'/draft-provider-cassette.json'
            || $home !== realpath($home) || is_link($draftCassette) || !is_dir($home.'/.hatfield')
            || !str_starts_with(basename($home), 'test-controller-draft-')) {
            throw new \RuntimeException('Draft provider cassette requires an isolated controller fixture home.');
        }

        // Record the real bridge request against a synthetic response; never use a network client.
        $chunk = 'data: {"id":"draft-proof","object":"chat.completion.chunk","created":1,"model":"chosen","choices":[{"index":0,"delta":{"role":"assistant","content":"draft provider proof"},"finish_reason":"stop"}]}'."\n\ndata: [DONE]\n\n";
        $response = new MockResponse($chunk, ['response_headers' => ['content-type: text/event-stream']]);

        return new CassetteHttpClient(new HttpCassette($draftCassette), new MockHttpClient($response), record: true);
    }

    public static function offline(string $scenario = 'no-model-requests'): CassetteHttpClient
    {
        return new CassetteHttpClient(new HttpCassette(__DIR__.'/../Fixtures/cassettes/'.$scenario.'.json'), record: false);
    }
}
