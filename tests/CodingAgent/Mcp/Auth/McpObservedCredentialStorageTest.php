<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Mcp\Auth;

use Ineersa\CodingAgent\Mcp\Auth\McpOAuthDiagnostic;
use Ineersa\CodingAgent\Mcp\Auth\McpObservedCredentialStorage;
use Mcp\Client\Auth\AccessToken;
use Mcp\Client\Auth\ClientRegistration;
use Mcp\Client\Auth\CredentialStorageInterface;
use PHPUnit\Framework\TestCase;

final class McpObservedCredentialStorageTest extends TestCase
{
    public function testForwardsStorageOperationsAndObservesReadAndWrittenSecrets(): void
    {
        $issuer = 'https://issuer.test';
        $resource = 'https://resource.test';
        $readClient = new ClientRegistration('client', 'read-secret');
        $writtenClient = new ClientRegistration('client', 'written-secret');
        $readToken = new AccessToken('read-access', refreshToken: 'read-refresh');
        $writtenToken = new AccessToken('written-access', refreshToken: 'written-refresh');
        $operation = static fn (): string => 'operation result';
        $inner = $this->createMock(CredentialStorageInterface::class);
        $inner->expects($this->once())->method('getClientRegistration')->with($issuer)->willReturn($readClient);
        $inner->expects($this->once())->method('saveClientRegistration')->with($issuer, $this->identicalTo($writtenClient));
        $inner->expects($this->once())->method('getToken')->with($issuer, $resource)->willReturn($readToken);
        $inner->expects($this->once())->method('saveToken')->with($issuer, $resource, $this->identicalTo($writtenToken));
        $inner->expects($this->once())->method('forget')->with($issuer);
        $inner->expects($this->once())->method('synchronize')->with($this->identicalTo($operation))->willReturn('operation result');

        $diagnostic = new McpOAuthDiagnostic();
        $storage = new McpObservedCredentialStorage($inner, $diagnostic);
        $this->assertSame($readClient, $storage->getClientRegistration($issuer));
        $this->assertSame($readToken, $storage->getToken($issuer, $resource));
        $storage->saveClientRegistration($issuer, $writtenClient);
        $storage->saveToken($issuer, $resource, $writtenToken);
        $storage->forget($issuer);
        $this->assertSame('operation result', $storage->synchronize($operation));

        $this->assertSame(
            'Provider refused <redacted> <redacted> <redacted> <redacted> <redacted> <redacted>',
            $diagnostic->redact('Provider refused read-secret read-access read-refresh written-secret written-access written-refresh'),
        );
    }
}
