<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Mcp\Auth;

use Ineersa\AgentCore\Contract\Tool\DiagnosticMessageSanitizer;
use Ineersa\CodingAgent\Mcp\Config\McpServerDefinitionDTO;

final class McpOAuthDiagnostic
{
    /** @var array<string, string> */
    private array $known = [];

    /** @var array<string, true> */
    private array $metadataSecrets = [];

    /** @var array<string, true> */
    private array $authorizationEndpoints = [];

    public function observeAuthorizationUrl(string $url): void
    {
        $this->observe($url);
        $endpoint = explode('?', $url, 2)[0];
        $this->authorizationEndpoints[$endpoint.'?'] = true;
    }

    public function containsObservedSensitiveMaterial(mixed $value): bool
    {
        if (\is_array($value) || $value instanceof \stdClass) {
            foreach ((array) $value as $key => $item) {
                if ($this->containsObservedSensitiveMaterial($key) || $this->containsObservedSensitiveMaterial($item)) {
                    return true;
                }
            }

            return false;
        }
        if (!\is_string($value)) {
            return false;
        }
        foreach ($this->metadataSecrets + $this->authorizationEndpoints as $secret => $observed) {
            if (str_contains($value, (string) $secret)) {
                return true;
            }
        }

        return false;
    }

    public function observe(?string $value, bool $checkMetadata = true): void
    {
        if (null !== $value && '' !== $value) {
            foreach ([$value, rawurlencode($value), urlencode($value)] as $form) {
                $this->known[$form] = '<redacted>';
                if ($checkMetadata && \strlen($value) >= 8) {
                    $this->metadataSecrets[$form] = true;
                }
            }
        }
    }

    public function observeClientSecret(?string $clientId, ?string $secret): void
    {
        $this->observe($secret);
        if (null !== $clientId && null !== $secret && '' !== $secret) {
            $this->observe(base64_encode(rawurlencode($clientId).':'.rawurlencode($secret)), checkMetadata: \strlen($secret) >= 8);
        }
    }

    public function redact(string $message): string
    {
        return self::sanitize(strtr($message, $this->known));
    }

    public function redactToolOutput(string $message): string
    {
        return DiagnosticMessageSanitizer::redact(self::redactOAuthCredentials(strtr($message, $this->known)));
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

        return DiagnosticMessageSanitizer::sanitize(self::redactOAuthCredentials($message));
    }

    private static function redactOAuthCredentials(string $message): string
    {
        $message = self::redactUrlQueries($message);
        // OAuth authentication parameters are diagnostics, not Bearer credential material.
        $message = preg_replace('~\bBearer\s+(?=(?:error|error_description|scope|realm|resource_metadata)\s*=)~i', '', $message) ?? $message;
        $message = preg_replace('~\b(Basic)\s+[A-Za-z0-9+/]+={0,2}~i', '$1 <redacted>', $message) ?? $message;
        $message = preg_replace('~\b(code|code_verifier|code_challenge)\s*(?:["\']\s*:|=)\s*("[^"]*"|\'[^\']*\'|[^\s,)}]+)~i', '$1=<redacted>', $message) ?? $message;

        return $message;
    }

    private static function redactUrlQueries(string $value): string
    {
        return preg_replace_callback('~(https?://[^\s<>"\'?]+)\?([^\s<>"\'#]+)~i', static function (array $match): string {
            parse_str($match[2], $query);
            $query = array_change_key_case($query);
            if ([] !== array_intersect_key($query, array_flip(['access_token', 'refresh_token', 'id_token', 'client_secret', 'code', 'code_verifier', 'state', 'error_description']))
                || ('code' === ($query['response_type'] ?? null) && isset($query['code_challenge']))) {
                return $match[1].'?<redacted>';
            }

            return $match[0];
        }, $value) ?? $value;
    }
}
