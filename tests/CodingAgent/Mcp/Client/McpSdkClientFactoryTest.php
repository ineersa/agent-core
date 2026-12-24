<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Mcp\Client;

use Ineersa\CodingAgent\Build\ApplicationBuildIdentity;
use Ineersa\CodingAgent\Config\SettingsPathResolver;
use Ineersa\CodingAgent\Mcp\Auth\McpAuthenticatorFactory;
use Ineersa\CodingAgent\Mcp\Auth\McpCredentialStorage;
use Ineersa\CodingAgent\Mcp\Client\McpSdkClientAdapter;
use Ineersa\CodingAgent\Mcp\Client\McpSdkClientFactory;
use Ineersa\CodingAgent\Mcp\Config\McpServerDefinitionDTO;
use Ineersa\CodingAgent\Runtime\Process\RuntimeProcessConfig;
use Mcp\Client\Auth\AuthorizationHandlerInterface;
use Mcp\Client\Client;
use Mcp\Client\Configuration;
use Mcp\Client\Transport\StdioTransport;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class McpSdkClientFactoryTest extends TestCase
{
    public function testClientInfoReportsBuildIdentityVersionWithoutCommit(): void
    {
        $factory = new McpSdkClientFactory(
            new McpAuthenticatorFactory(new McpCredentialStorage(new SettingsPathResolver('/unused', '/unused'), new Filesystem())),
            new ApplicationBuildIdentity('0.5.3', 'abc123def456'),
        );
        $server = new McpServerDefinitionDTO('remote', url: 'https://example.test');
        $clientProperty = new \ReflectionProperty(McpSdkClientAdapter::class, 'client');
        $configProperty = new \ReflectionProperty(Client::class, 'config');
        $config = $configProperty->getValue($clientProperty->getValue($factory->create($server)));

        $this->assertInstanceOf(Configuration::class, $config);
        $this->assertSame('hatfield', $config->clientInfo->name);
        $this->assertSame('0.5.3', $config->clientInfo->version);
    }

    public function testOnlyInteractiveClientsGetExtraCallbackTime(): void
    {
        $factory = new McpSdkClientFactory(
            new McpAuthenticatorFactory(new McpCredentialStorage(new SettingsPathResolver('/unused', '/unused'), new Filesystem())),
            new ApplicationBuildIdentity('dev', 'unknown'),
        );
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

    /**
     * Thesis: a stdio server without its own env inherits ours without the
     * session's internal variables; a configured env still replaces it whole.
     */
    public function testStdioServersDoNotInheritSessionInternalVariables(): void
    {
        $factory = new McpSdkClientFactory(
            new McpAuthenticatorFactory(new McpCredentialStorage(new SettingsPathResolver('/unused', '/unused'), new Filesystem())),
            new ApplicationBuildIdentity('dev', 'unknown'),
        );
        $transportProperty = new \ReflectionProperty(McpSdkClientAdapter::class, 'transport');
        $envProperty = new \ReflectionProperty(StdioTransport::class, 'env');
        $saved = [];
        foreach (['HATFIELD_SESSION_ID', ...RuntimeProcessConfig::SESSION_INTERNAL_ENV] as $name) {
            $saved[$name] = getenv($name);
            putenv($name.'=leaked');
        }
        try {
            $inherited = $envProperty->getValue($transportProperty->getValue($factory->create(new McpServerDefinitionDTO('local', command: 'mcp-server'))));
            $configured = $envProperty->getValue($transportProperty->getValue($factory->create(new McpServerDefinitionDTO('own', command: 'mcp-server', env: ['APP_ENV' => 'dev']))));
        } finally {
            foreach ($saved as $name => $value) {
                false === $value ? putenv($name) : putenv($name.'='.$value);
            }
        }

        $this->assertIsArray($inherited);
        $this->assertSame([], array_intersect(RuntimeProcessConfig::SESSION_INTERNAL_ENV, array_keys($inherited)));
        $this->assertSame('leaked', $inherited['HATFIELD_SESSION_ID'] ?? null);
        $this->assertSame(getenv('PATH'), $inherited['PATH'] ?? null);
        $this->assertSame(['APP_ENV' => 'dev'], $configured);
    }
}
