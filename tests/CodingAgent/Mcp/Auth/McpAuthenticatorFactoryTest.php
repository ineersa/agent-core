<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Mcp\Auth;

use Ineersa\CodingAgent\Config\SettingsPathResolver;
use Ineersa\CodingAgent\Mcp\Auth\McpAuthenticatorFactory;
use Ineersa\CodingAgent\Mcp\Auth\McpConsumerAuthenticator;
use Ineersa\CodingAgent\Mcp\Auth\McpCredentialStorage;
use Ineersa\CodingAgent\Mcp\Auth\McpOAuthDiagnostic;
use Ineersa\CodingAgent\Mcp\Config\McpServerDefinitionDTO;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Mcp\Client\Auth\AuthorizationHandlerInterface;
use Mcp\Client\Auth\OAuthAuthenticator;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Psr18Client;

final class McpAuthenticatorFactoryTest extends TestCase
{
    public function testSelectsStaticConsumerAndCliModes(): void
    {
        $root = TestDirectoryIsolation::createProjectTempDir('mcp-auth-factory');
        try {
            $factory = new McpAuthenticatorFactory(new McpCredentialStorage(new SettingsPathResolver($root, $root), new Filesystem()));
            $http = new Psr18Client(new MockHttpClient());
            $diagnostic = new McpOAuthDiagnostic();
            $httpServer = new McpServerDefinitionDTO('remote', url: 'https://example.test/mcp');
            $static = new McpServerDefinitionDTO('remote', url: $httpServer->url, headers: ['aUtHoRiZaTiOn' => 'custom']);
            $this->assertNull($factory->create($static, $http, null, $diagnostic));
            $this->assertInstanceOf(McpConsumerAuthenticator::class, $factory->create($httpServer, $http, null, $diagnostic));
            $this->assertInstanceOf(OAuthAuthenticator::class, $factory->create($httpServer, $http, $this->createStub(AuthorizationHandlerInterface::class), $diagnostic));
        } finally {
            TestDirectoryIsolation::removeDirectory($root);
        }
    }
}
