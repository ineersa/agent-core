<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Mcp\Client;

use Ineersa\CodingAgent\Config\SettingsPathResolver;
use Ineersa\CodingAgent\Mcp\Auth\McpAuthenticatorFactory;
use Ineersa\CodingAgent\Mcp\Auth\McpCredentialStorage;
use Ineersa\CodingAgent\Mcp\Client\McpSdkClientAdapter;
use Ineersa\CodingAgent\Mcp\Client\McpSdkClientFactory;
use Ineersa\CodingAgent\Mcp\Config\McpServerDefinitionDTO;
use Mcp\Client\Auth\AuthorizationHandlerInterface;
use Mcp\Client\Client;
use Mcp\Client\Configuration;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class McpSdkClientFactoryTest extends TestCase
{
    public function testOnlyInteractiveClientsGetExtraCallbackTime(): void
    {
        $factory = new McpSdkClientFactory(new McpAuthenticatorFactory(new McpCredentialStorage(new SettingsPathResolver('/unused', '/unused'), new Filesystem())));
        $server = new McpServerDefinitionDTO('remote', url: 'https://example.test', timeoutMs: 7000, startupTimeoutMs: 3000);
        $clientProperty = new \ReflectionProperty(McpSdkClientAdapter::class, 'client');
        $configProperty = new \ReflectionProperty(Client::class, 'config');
        foreach ([0, 300] as $extra) {
            $handler = 0 === $extra ? null : $this->createStub(AuthorizationHandlerInterface::class);
            $config = $configProperty->getValue($clientProperty->getValue($factory->create($server, $handler)));
            $this->assertInstanceOf(Configuration::class, $config);
            $this->assertSame(3 + $extra, $config->initTimeout);
            $this->assertSame(7 + $extra, $config->requestTimeout);
        }
    }
}
