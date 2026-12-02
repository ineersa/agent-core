<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Mcp\Auth;

use Ineersa\CodingAgent\Mcp\Auth\McpOAuthDiagnostic;
use PHPUnit\Framework\TestCase;

final class McpOAuthDiagnosticTest extends TestCase
{
    public function testNestedMetadataKeysAndValuesAreCheckedBeforeEncoding(): void
    {
        $diagnostic = new McpOAuthDiagnostic();
        $secret = "fixture\"\\\nsecret";
        $diagnostic->observe($secret);
        $this->assertTrue($diagnostic->containsObservedSensitiveMaterial(['schema' => (object) [$secret => true]]));
        $this->assertTrue($diagnostic->containsObservedSensitiveMaterial(['schema' => (object) ['example' => $secret]]));
        $this->assertFalse($diagnostic->containsObservedSensitiveMaterial(['docs' => 'https://issuer.test/login?response_type=code&code_challenge=xyz']));
        $diagnostic->observeAuthorizationUrl('https://issuer.test/login?response_type=code&code_challenge=xyz');
        $this->assertTrue($diagnostic->containsObservedSensitiveMaterial(['docs' => 'https://issuer.test/login?response_type=code&code_challenge=xyz']));
        $diagnostic->observeClientSecret('fixture-client', 'docs');
        $this->assertFalse($diagnostic->containsObservedSensitiveMaterial(['docs' => 'Ordinary docs']));
        $this->assertSame('Provider rejected <redacted>', $diagnostic->redact('Provider rejected docs'));
        $this->assertFalse($diagnostic->containsObservedSensitiveMaterial(['docs' => 'https://issuer.test/docs?ref=guide']));
        $this->assertSame('code:127 https://issuer.test/help?ref=guide', $diagnostic->redact('code:127 https://issuer.test/help?ref=guide'));
    }

    public function testBasicCredentialsEchoedByProviderAreRedacted(): void
    {
        $encoded = base64_encode(rawurlencode('client app').':'.rawurlencode('secret value'));
        $diagnostic = new McpOAuthDiagnostic();
        $diagnostic->observe('secret value');
        $this->assertSame('Provider refused Basic <redacted>', $diagnostic->redact('Provider refused Basic '.$encoded));
        $diagnostic->observeClientSecret('client app', 'secret value');
        $this->assertSame('Provider refused <redacted>', $diagnostic->redact('Provider refused '.$encoded));
    }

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
