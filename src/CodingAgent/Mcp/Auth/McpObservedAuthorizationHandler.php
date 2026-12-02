<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Mcp\Auth;

use Mcp\Client\Auth\AuthorizationHandlerInterface;

final readonly class McpObservedAuthorizationHandler implements AuthorizationHandlerInterface
{
    public function __construct(private AuthorizationHandlerInterface $handler, private McpOAuthDiagnostic $diagnostic)
    {
    }

    public function authorize(string $authorizationUrl, string $redirectUri): array
    {
        $callback = $this->handler->authorize($authorizationUrl, $redirectUri);
        $this->diagnostic->observe($callback['code'] ?? null);

        return $callback;
    }
}
