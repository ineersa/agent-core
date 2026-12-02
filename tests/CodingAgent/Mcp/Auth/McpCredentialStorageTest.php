<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Mcp\Auth;

use Ineersa\CodingAgent\Config\SettingsPathResolver;
use Ineersa\CodingAgent\Mcp\Auth\McpCredentialStorage;
use Ineersa\CodingAgent\Mcp\Config\McpServerDefinitionDTO;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Mcp\Client\Auth\AccessToken;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class McpCredentialStorageTest extends TestCase
{
    public function testPerServerFilesArePrivateAndIndependent(): void
    {
        $root = TestDirectoryIsolation::createProjectTempDir('mcp-credentials');
        try {
            $storage = new McpCredentialStorage(new SettingsPathResolver($root, $root), new Filesystem());
            $server = new McpServerDefinitionDTO('same', url: 'https://example.test/first');
            $peer = new McpServerDefinitionDTO('same', url: 'https://example.test/second');
            $this->assertFalse($storage->exists($server));
            foreach ([$server, $peer] as $definition) {
                $storage->forServer($definition)->saveToken('issuer', 'resource', new AccessToken('fixture-access'));
            }
            $directory = $root.'/.hatfield/mcp-auth';
            $files = glob($directory.'/*.json');
            $this->assertIsArray($files);
            $this->assertCount(2, $files);
            $this->assertSame(0700, fileperms($directory) & 0777);
            foreach ($files as $file) {
                $this->assertSame(0600, fileperms($file) & 0777);
                chmod($file, 0644);
            }
            chmod($directory, 0755);
            foreach ([$server, $peer] as $definition) {
                $storage->forServer($definition);
            }
            clearstatcache();
            $this->assertSame(0700, fileperms($directory) & 0777);
            foreach ($files as $file) {
                $this->assertSame(0600, fileperms($file) & 0777);
            }
            chmod($directory, 0000);
            try {
                $storage->remove($server);
                $this->assertSame(0700, fileperms($directory) & 0777);
            } finally {
                chmod($directory, 0700);
            }
            $this->assertFalse($storage->exists($server));
            $this->assertTrue($storage->exists($peer));
        } finally {
            TestDirectoryIsolation::removeDirectory($root);
        }
    }
}
