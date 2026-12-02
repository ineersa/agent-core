<?php

declare(strict_types=1);

namespace Ineersa\Tui\Tests\Picker;

use Ineersa\CodingAgent\Config\SettingsPathResolver;
use Ineersa\CodingAgent\Mcp\Auth\McpCredentialStorage;
use Ineersa\CodingAgent\Tests\Support\Mcp\TestMcpConfigLoaderFactory;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\Tui\Picker\McpCredentialActions;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class McpCredentialActionsTest extends TestCase
{
    public function testOnlyHttpWithoutStaticAuthorizationIsEligible(): void
    {
        $root = TestDirectoryIsolation::createProjectTempDir('mcp-credential-actions');
        TestDirectoryIsolation::createHatfieldTree($root);
        try {
            file_put_contents($root.'/.hatfield/mcp.json', json_encode(['mcpServers' => [
                'stdio' => ['command' => \PHP_BINARY],
                'static' => ['url' => 'https://example.test', 'headers' => ['aUtHoRiZaTiOn' => 'Bearer fixture']],
                'oauth' => ['url' => 'https://example.test'],
            ]], \JSON_THROW_ON_ERROR));
            $paths = new SettingsPathResolver($root, $root);
            $actions = new McpCredentialActions(TestMcpConfigLoaderFactory::create($paths, $root), new McpCredentialStorage($paths, new Filesystem()));
            $this->assertNull($actions->eligible('stdio'));
            $this->assertNull($actions->eligible('static'));
            $this->assertNotNull($actions->eligible('oauth'));
        } finally {
            TestDirectoryIsolation::removeDirectory($root);
        }
    }
}
