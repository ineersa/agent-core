<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Mcp\Auth;

use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Ineersa\CodingAgent\Config\SettingsPathResolver;
use Ineersa\CodingAgent\Mcp\Auth\McpConsumerAuthenticator;
use Ineersa\CodingAgent\Mcp\Auth\McpCredentialStorage;
use Ineersa\CodingAgent\Mcp\Config\McpServerDefinitionDTO;
use Ineersa\CodingAgent\Mcp\Exception\McpInteractionRequiredException;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Mcp\Client\Auth\OAuth;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Psr18Client;

final class McpConsumerAuthenticatorTest extends TestCase
{
    public function testMissingFileRefusesLoginWithoutContactingAuthorizationServer(): void
    {
        $root = TestDirectoryIsolation::createProjectTempDir('mcp-consumer-auth');
        try {
            $http = new MockHttpClient(static fn () => throw new \LogicException('Unexpected OAuth HTTP request'));
            $sdk = OAuth::forApplication('fixture')->setHttpClient(new Psr18Client($http))->build();
            $server = new McpServerDefinitionDTO('remote', url: 'https://example.test/mcp');
            $auth = new McpConsumerAuthenticator($sdk, new McpCredentialStorage(new SettingsPathResolver($root, $root), new Filesystem()), $server);
            $request = new Request('POST', 'https://example.test/mcp');
            $this->assertSame($request, $auth->authenticate($request));
            $this->assertFalse($auth->handleChallenge($request, new Response(403)));
            $this->expectException(McpInteractionRequiredException::class);
            $auth->handleChallenge($request, new Response(403, ['WWW-Authenticate' => 'Bearer error="insufficient_scope"']));
        } finally {
            TestDirectoryIsolation::removeDirectory($root);
        }
    }
}
