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
        return new FileCredentialStorage($this->path($server));
    }

    public function exists(McpServerDefinitionDTO $server): bool
    {
        $path = $this->path($server);
        clearstatcache(true, $path);

        return is_file($path);
    }

    public function remove(McpServerDefinitionDTO $server): void
    {
        if ($this->exists($server)) {
            $this->forServer($server)->synchronize(fn () => $this->filesystem->remove($this->path($server)));
        }
    }

    private function path(McpServerDefinitionDTO $server): string
    {
        return $this->paths->getHomeDir().'/.hatfield/mcp-auth/'.hash('sha256', $server->name."\0".$server->url).'.json';
    }
}
