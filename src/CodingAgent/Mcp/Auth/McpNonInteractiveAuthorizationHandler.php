<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Mcp\Auth;

use Ineersa\CodingAgent\Mcp\Exception\McpInteractionRequiredException;
use Mcp\Client\Auth\AuthorizationHandlerInterface;

final class McpNonInteractiveAuthorizationHandler implements AuthorizationHandlerInterface
{
    public function __construct(private readonly string $serverName)
    {
    }

    public function authorize(string $authorizationUrl, string $redirectUri): array
    {
        throw new McpInteractionRequiredException($this->serverName);
    }
}
