<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Mcp\Auth;

use Ineersa\CodingAgent\Mcp\Auth\McpOAuthDiagnostic;
use Ineersa\CodingAgent\Mcp\Auth\McpObservedAuthorizationHandler;
use Mcp\Client\Auth\AuthorizationHandlerInterface;
use PHPUnit\Framework\TestCase;

final class McpObservedAuthorizationHandlerTest extends TestCase
{
    public function testForwardsAuthorizationAndObservesCallbackCode(): void
    {
        $url = 'https://issuer.test/authorize?state=fixture-state';
        $redirect = 'http://127.0.0.1:8765/callback';
        $callback = ['code' => 'fixture-code', 'state' => 'fixture-state'];
        $inner = $this->createMock(AuthorizationHandlerInterface::class);
        $emitted = null;
        $inner->expects($this->once())->method('authorize')->with($url, $redirect)->willReturnCallback(function () use (&$emitted, $url, $callback): array {
            $this->assertSame($url, $emitted);

            return $callback;
        });

        $diagnostic = new McpOAuthDiagnostic();
        $handler = new McpObservedAuthorizationHandler($inner, $diagnostic, static function (string $url) use (&$emitted): void {
            $emitted = $url;
        });
        $this->assertSame($callback, $handler->authorize($url, $redirect));
        $this->assertSame('Provider refused <redacted>', $diagnostic->redact('Provider refused fixture-code'));
    }
}
