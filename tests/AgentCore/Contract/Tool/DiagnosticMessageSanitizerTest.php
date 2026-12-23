<?php

declare(strict_types=1);

namespace Ineersa\AgentCore\Tests\Contract\Tool;

use Ineersa\AgentCore\Contract\Tool\DiagnosticMessageSanitizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DiagnosticMessageSanitizerTest extends TestCase
{
    #[DataProvider('messages')]
    public function testSanitizeBoundsAndRedactsSecrets(string $input, array $mustContain, array $mustNotContain): void
    {
        $sanitized = DiagnosticMessageSanitizer::sanitize($input);

        foreach ($mustContain as $required) {
            $this->assertStringContainsString($required, $sanitized);
        }
        foreach ($mustNotContain as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $sanitized);
        }
    }

    public function testTruncationKeepsValidUtf8(): void
    {
        $box = "\u{2500}";
        $sanitized = DiagnosticMessageSanitizer::sanitize(str_repeat($box, 600));

        $this->assertTrue(mb_check_encoding($sanitized, 'UTF-8'));
        $this->assertStringEndsWith('...', $sanitized);
        $this->assertStringContainsString($box, $sanitized);
    }

    public function testInvalidUtf8IsReplacedInsteadOfThrowing(): void
    {
        $this->assertSame('Cannot open /tmp/?.txt', DiagnosticMessageSanitizer::sanitize("Cannot open /tmp/\xFF.txt"));
    }

    public function testLongQuotedSecretIsRedacted(): void
    {
        $secret = str_repeat('private', 5000);

        $this->assertSame('{"token=<redacted>}', DiagnosticMessageSanitizer::sanitize('{"token":"'.$secret.'"}'));
        $this->assertSame('token=<redacted>', DiagnosticMessageSanitizer::sanitize("token='".$secret."'"));
    }

    public static function messages(): iterable
    {
        yield 'credentials in diagnostic formats' => [
            'password=hidden token: private https://user:pass@example.test ghp_examplecredential',
            ['<redacted>', 'example.test'],
            ['hidden', 'private', 'user:pass', 'ghp_examplecredential'],
        ];
        yield 'plain actionable cause' => [
            'Selected extension "MissingExt" is not in extensions.enabled',
            ['Selected extension "MissingExt" is not in extensions.enabled'],
            [],
        ];
        yield 'bearer token redacted' => [
            'HTTP 401: Bearer sk-abc123xyz-secret-token not authorized',
            ['bearer <redacted>'],
            ['sk-abc123xyz-secret-token'],
        ];
        yield 'authorization header redacted' => [
            'Failed with Authorization: Bearer gh_token_1234 and other info',
            ['<redacted>'],
            ['gh_token_1234'],
        ];
        yield 'api_key in url redacted' => [
            'Request to http://host?api_key=abcdef123456 failed',
            ['<redacted>'],
            ['abcdef123456'],
        ];
        yield 'truncates long unicode-safe text' => [
            str_repeat("\u{2500}", 600),
            ['...'],
            [],
        ];
    }
}
