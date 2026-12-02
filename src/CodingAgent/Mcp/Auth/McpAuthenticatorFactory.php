<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Mcp\Auth;

use Ineersa\CodingAgent\Mcp\Config\McpServerDefinitionDTO;
use Mcp\Client\Auth\AuthenticatorInterface;
use Mcp\Client\Auth\AuthorizationHandlerInterface;
use Mcp\Client\Auth\OAuth;
use Psr\Http\Client\ClientInterface;

final readonly class McpAuthenticatorFactory
{
    public function __construct(private McpCredentialStorage $storage)
    {
    }

    public static function hasAuthorizationHeader(McpServerDefinitionDTO $server): bool
    {
        return \array_key_exists('authorization', array_change_key_case($server->headers));
    }

    public function create(McpServerDefinitionDTO $server, ClientInterface $http, ?AuthorizationHandlerInterface $handler, McpOAuthDiagnostic $diagnostic): ?AuthenticatorInterface
    {
        if (self::hasAuthorizationHeader($server)) {
            return null;
        }

        $config = $server->oauth;
        $builder = OAuth::forApplication('Hatfield')
            ->setHttpClient($http)
            ->setCredentialStorage(new McpObservedCredentialStorage($this->storage->forServer($server), $diagnostic))
            ->setAuthorizationHandler(null === $handler ? new McpNonInteractiveAuthorizationHandler($server->name) : new McpObservedAuthorizationHandler($handler, $diagnostic));
        if (null !== $config?->issuer) {
            $builder->setExpectedIssuer($config->issuer);
        }
        if (null !== $config?->clientId) {
            $builder->setClientCredentials($config->clientId, $config->clientSecret);
        }
        if (null !== $config?->redirectUri) {
            $builder->setRedirectUri($config->redirectUri);
        }
        if ([] !== ($config->scopes ?? [])) {
            $builder->setScopes(...$config->scopes);
        }
        $sdk = $builder->build();

        return null === $handler ? new McpConsumerAuthenticator($sdk, $this->storage, $server) : $sdk;
    }
}
