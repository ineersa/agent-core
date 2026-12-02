<?php

declare(strict_types=1);

namespace Ineersa\Tui\Picker;

use Ineersa\CodingAgent\Mcp\Auth\McpAuthenticatorFactory;
use Ineersa\CodingAgent\Mcp\Auth\McpCredentialStorage;
use Ineersa\CodingAgent\Mcp\Config\McpConfigLoader;
use Ineersa\CodingAgent\Mcp\Config\McpServerDefinitionDTO;
use Ineersa\CodingAgent\Mcp\Config\McpTransportTypeEnum;

final readonly class McpCredentialActions
{
    public function __construct(private McpConfigLoader $config, private McpCredentialStorage $storage)
    {
    }

    public function eligible(string $server): ?McpServerDefinitionDTO
    {
        $definition = $this->config->load()->servers[$server] ?? null;

        return null !== $definition && McpTransportTypeEnum::HTTP === $definition->transportType && !McpAuthenticatorFactory::hasAuthorizationHeader($definition)
            ? $definition : null;
    }

    public function exists(McpServerDefinitionDTO $definition): bool
    {
        return $this->storage->exists($definition);
    }

    public function clear(McpServerDefinitionDTO $definition): void
    {
        $this->storage->remove($definition);
    }
}
