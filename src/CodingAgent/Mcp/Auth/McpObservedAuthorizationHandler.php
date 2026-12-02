<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Mcp\Auth;

use Mcp\Client\Auth\AuthorizationHandlerInterface;

final class McpObservedAuthorizationHandler implements AuthorizationHandlerInterface
{
    private bool $receivedCode = false;

    /** @param (\Closure(string): void)|null $onAuthorizationUrl */
    public function __construct(
        private readonly AuthorizationHandlerInterface $handler,
        private readonly McpOAuthDiagnostic $diagnostic,
        private readonly ?\Closure $onAuthorizationUrl = null,
    ) {
    }

    public function receivedCode(): bool
    {
        return $this->receivedCode;
    }

    public function authorize(string $authorizationUrl, string $redirectUri): array
    {
        $this->diagnostic->observeAuthorizationUrl($authorizationUrl);
        if (null !== $this->onAuthorizationUrl) {
            ($this->onAuthorizationUrl)($authorizationUrl);
        }
        $callback = $this->handler->authorize($authorizationUrl, $redirectUri);
        $this->receivedCode = isset($callback['code']);
        $this->diagnostic->observe($callback['code'] ?? null);

        return $callback;
    }
}
