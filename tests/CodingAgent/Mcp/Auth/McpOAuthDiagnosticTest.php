<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Mcp\Auth;

use Ineersa\CodingAgent\Mcp\Auth\McpOAuthDiagnostic;
use PHPUnit\Framework\TestCase;

final class McpOAuthDiagnosticTest extends TestCase
{
    public function testRedactsJsonFieldsQueriesAndUnlabeledKnownValues(): void
    {
        $diagnostic = new McpOAuthDiagnostic();
        $diagnostic->observe('unlabeled/code');
        $message = $diagnostic->redact('Consent denied for unlabeled%2Fcode {"access_token":"json-token","client_secret":"json-secret","code":"json-code"} https://issuer.test/authorize?error_description=private-detail');
        $this->assertStringContainsString('Consent denied', $message);
        foreach (['unlabeled%2Fcode', 'json-token', 'json-secret', 'json-code', 'private-detail'] as $value) {
            $this->assertStringNotContainsString($value, $message);
        }
    }
}
