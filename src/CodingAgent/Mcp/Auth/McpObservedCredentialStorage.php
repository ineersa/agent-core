<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Mcp\Auth;

use Mcp\Client\Auth\AccessToken;
use Mcp\Client\Auth\ClientRegistration;
use Mcp\Client\Auth\CredentialStorageInterface;

final readonly class McpObservedCredentialStorage implements CredentialStorageInterface
{
    public function __construct(private CredentialStorageInterface $storage, private McpOAuthDiagnostic $diagnostic)
    {
    }

    public function getClientRegistration(string $issuer): ?ClientRegistration
    {
        $registration = $this->storage->getClientRegistration($issuer);
        $this->diagnostic->observeClientSecret($registration?->clientId, $registration?->clientSecret);

        return $registration;
    }

    public function saveClientRegistration(string $issuer, ClientRegistration $registration): void
    {
        $this->diagnostic->observeClientSecret($registration->clientId, $registration->clientSecret);
        $this->storage->saveClientRegistration($issuer, $registration);
    }

    public function getToken(string $issuer, string $resource): ?AccessToken
    {
        $token = $this->storage->getToken($issuer, $resource);
        $this->diagnostic->observe($token?->accessToken);
        $this->diagnostic->observe($token?->refreshToken);

        return $token;
    }

    public function saveToken(string $issuer, string $resource, AccessToken $token): void
    {
        $this->diagnostic->observe($token->accessToken);
        $this->diagnostic->observe($token->refreshToken);
        $this->storage->saveToken($issuer, $resource, $token);
    }

    public function forget(?string $issuer = null): void
    {
        $this->storage->forget($issuer);
    }

    public function synchronize(callable $operation): mixed
    {
        return $this->storage->synchronize($operation);
    }
}
