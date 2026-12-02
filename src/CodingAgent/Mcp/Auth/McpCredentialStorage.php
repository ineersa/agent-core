<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Mcp\Auth;

use Ineersa\CodingAgent\Config\SettingsPathResolver;
use Ineersa\CodingAgent\Mcp\Config\McpServerDefinitionDTO;
use Mcp\Client\Auth\FileCredentialStorage;
use Symfony\Component\Filesystem\Filesystem;

final readonly class McpCredentialStorage
{
    public function __construct(private SettingsPathResolver $paths, private Filesystem $filesystem)
    {
    }

    public function forServer(McpServerDefinitionDTO $server): FileCredentialStorage
    {
        $path = $this->path($server);
        $directory = \dirname($path);
        foreach ([$directory => 0700, $path => 0600] as $entry => $mode) {
            clearstatcache(true, $entry);
            if (is_link($entry)) {
                throw new \RuntimeException('Refusing symlink in MCP OAuth credential storage.');
            }
            if (file_exists($entry) && ($mode !== (fileperms($entry) & 0777))) {
                $this->filesystem->chmod($entry, $mode);
            }
        }

        return new FileCredentialStorage($path);
    }

    public function exists(McpServerDefinitionDTO $server): bool
    {
        $path = $this->path($server);
        clearstatcache(true, $path);

        return is_file($path);
    }

    public function remove(McpServerDefinitionDTO $server): void
    {
        $storage = $this->forServer($server);
        if ($this->exists($server)) {
            $storage->synchronize(fn () => $this->filesystem->remove($this->path($server)));
        }
    }

    private function path(McpServerDefinitionDTO $server): string
    {
        return $this->paths->getHomeDir().'/.hatfield/mcp-auth/'.hash('sha256', $server->name."\0".$server->url).'.json';
    }
}
