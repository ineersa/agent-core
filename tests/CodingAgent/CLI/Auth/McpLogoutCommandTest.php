<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\CLI\Auth;

use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\CodingAgent\CLI\Auth\McpLogoutCommand;
use Ineersa\CodingAgent\Config\SettingsPathResolver;
use Ineersa\CodingAgent\Mcp\Auth\McpCredentialStorage;
use Ineersa\CodingAgent\Tests\Support\Mcp\TestMcpConfigLoaderFactory;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Mcp\Client\Auth\AccessToken;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Filesystem\Filesystem;

final class McpLogoutCommandTest extends TestCase
{
    public function testOnlySelectedCredentialsAreRemovedAndInvalidConfigIsReported(): void
    {
        $root = TestDirectoryIsolation::createProjectTempDir('mcp-logout-cli');
        try {
            TestDirectoryIsolation::createHatfieldTree($root);
            $path = $root.'/.hatfield/mcp.json';
            file_put_contents($path, '{"mcpServers":{"first":{"url":"https://example.test/first"},"second":{"url":"https://example.test/second"}}}');
            $paths = new SettingsPathResolver($root, $root);
            $loader = TestMcpConfigLoaderFactory::create($paths, $root);
            $storage = new McpCredentialStorage($paths, new Filesystem());
            $logger = new TestLogger();
            $definitions = $loader->load()->servers;
            foreach ($definitions as $definition) {
                $storage->forServer($definition)->saveToken('issuer', 'resource', new AccessToken('fixture-access'));
            }
            $command = new McpLogoutCommand($loader, $storage, $logger);
            $output = new BufferedOutput();
            $this->assertSame(0, $command('first', $output));
            $this->assertFalse($storage->exists($definitions['first']));
            $this->assertTrue($storage->exists($definitions['second']));
            $this->assertSame(1, $command("\033unknown\n", $output));
            $this->assertStringNotContainsString("\033", $output->fetch());
            file_put_contents($path, '{invalid json');
            $this->assertSame(1, $command('second', $output));
            $this->assertStringContainsString('Syntax error', $output->fetch());
            $this->assertSame('oauth.logout_failed', $logger->records[0]['context']['event_type']);
        } finally {
            TestDirectoryIsolation::removeDirectory($root);
        }
    }
}
