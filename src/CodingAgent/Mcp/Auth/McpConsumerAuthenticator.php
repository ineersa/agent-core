<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Mcp\Auth;

use Ineersa\CodingAgent\Mcp\Config\McpServerDefinitionDTO;
use Ineersa\CodingAgent\Mcp\Exception\McpInteractionRequiredException;
use Mcp\Client\Auth\AuthenticatorInterface;
use Mcp\Client\Auth\AuthorizationChallenge;
use Mcp\Client\Auth\OAuthAuthenticator;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

final readonly class McpConsumerAuthenticator implements AuthenticatorInterface
{
    public function __construct(
        private OAuthAuthenticator $sdk,
        private McpCredentialStorage $storage,
        private McpServerDefinitionDTO $server,
    ) {
    }

    public function authenticate(RequestInterface $request): RequestInterface
    {
        return $this->sdk->authenticate($request);
    }

    public function handleChallenge(RequestInterface $request, ResponseInterface $response): bool
    {
        if (!$this->storage->exists($this->server)) {
            if (401 === $response->getStatusCode() || (403 === $response->getStatusCode() && 'insufficient_scope' === AuthorizationChallenge::fromResponse($response)->getError())) {
                throw new McpInteractionRequiredException();
            }

            return false;
        }

        return $this->sdk->handleChallenge($request, $response);
    }
}
