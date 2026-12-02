<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Mcp\Auth;

use Ineersa\AgentCore\Contract\Tool\DiagnosticMessageSanitizer;
use Ineersa\CodingAgent\Mcp\Config\McpServerDefinitionDTO;

final class McpOAuthDiagnostic
{
    /** @var array<string, string> */
    private array $known = [];

    public function observe(?string $value): void
    {
        if (null !== $value && '' !== $value) {
            foreach ([$value, rawurlencode($value), urlencode($value)] as $form) {
                $this->known[$form] = '<redacted>';
            }
        }
    }

    public function redact(string $message): string
    {
        return self::sanitize(strtr($message, $this->known));
    }

    public static function terminalText(string $text): string
    {
        return preg_replace('/[\x00-\x1f\x7f]/', ' ', $text) ?? $text;
    }

    public static function sanitize(string $message, ?McpServerDefinitionDTO $server = null): string
    {
        $secret = $server?->oauth?->clientSecret;
        if (null !== $secret && '' !== $secret) {
            $message = str_replace([$secret, rawurlencode($secret), urlencode($secret)], '<redacted>', $message);
        }
        $message = preg_replace('~(https?://[^\s<>"\'?]+)\?[^\s<>"\']*~i', '$1?<redacted>', $message) ?? $message;
        $message = preg_replace('~\b(code|code_verifier|code_challenge)\s*["\']?\s*[:=]\s*("[^"]*"|\'[^\']*\'|[^\s,)}]+)~i', '$1=<redacted>', $message) ?? $message;

        return DiagnosticMessageSanitizer::sanitize($message);
    }
}
