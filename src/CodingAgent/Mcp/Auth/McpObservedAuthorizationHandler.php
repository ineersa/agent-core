<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Mcp\Auth;

use Mcp\Client\Auth\AuthorizationHandlerInterface;

final class McpObservedAuthorizationHandler implements AuthorizationHandlerInterface
{
    private bool $receivedCode = false;

    public function __construct(private readonly AuthorizationHandlerInterface $handler, private readonly McpOAuthDiagnostic $diagnostic)
    {
    }

    public function receivedCode(): bool
    {
        return $this->receivedCode;
    }

    public function authorize(string $authorizationUrl, string $redirectUri): array
    {
        $this->diagnostic->observeAuthorizationUrl($authorizationUrl);
        $callback = $this->handler->authorize($authorizationUrl, $redirectUri);
        $this->receivedCode = isset($callback['code']);
        $this->diagnostic->observe($callback['code'] ?? null);

        return $callback;
    }
}
