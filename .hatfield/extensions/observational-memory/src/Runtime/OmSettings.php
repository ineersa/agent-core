<?php

declare(strict_types=1);

namespace Ineersa\HatfieldExt\ObservationalMemory\Runtime;

use Ineersa\Hatfield\ExtensionApi\ExtensionApiInterface;
use Ineersa\HatfieldExt\ObservationalMemory\DTO\LibrarianSettingsDTO;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;

final readonly class OmSettings
{
    public const string SETTINGS_KEY = 'observational_memory';

    public function __construct(public LibrarianSettingsDTO $librarian)
    {
    }

    public static function fromApi(ExtensionApiInterface $api): self
    {
        return self::fromArray($api->getSettings(self::SETTINGS_KEY));
    }

    /** @param array<string, mixed> $raw */
    public static function fromArray(array $raw): self
    {
        $librarian = (new Processor())->processConfiguration(new ObservationalMemoryConfiguration(), [$raw])['librarian'];
        $token = $librarian['token'] ?? null;
        $token = '' === $token ? null : $token;
        // Match Hatfield secret settings: env:NAME is resolved only at the runtime boundary.
        if (null !== $token && str_starts_with($token, 'env:')) {
            $resolved = getenv(substr($token, 4));
            if (false === $resolved || '' === $resolved) {
                throw new InvalidConfigurationException('Librarian token environment reference could not be resolved.');
            }
            $token = $resolved;
        }
        if (null !== $token && 1 === preg_match('/[\x00-\x20\x7f]/', $token)) {
            throw new InvalidConfigurationException('Librarian token must not contain whitespace or control characters.');
        }

        return new self(new LibrarianSettingsDTO($librarian['url'], $librarian['timeout_seconds'], $token));
    }
}
