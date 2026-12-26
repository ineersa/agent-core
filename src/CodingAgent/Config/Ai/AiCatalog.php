<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Config\Ai;

use Ineersa\CodingAgent\Config\Ai\Exception\InvalidAiCatalogException;
use Ineersa\CodingAgent\Utility\AtomicFileWriter;
use Psr\Log\LoggerInterface;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Bundled AI provider catalog + user copy under ~/.hatfield/ai-catalog.yaml.
 *
 * Bundled config/ai-catalog.yaml is frozen in the install. First load copies it
 * to the user path. Runtime parses the user copy. A missing copy falls back to
 * the bundled file; so does a broken one, whose error is kept for the user, and
 * it is never overwritten. models.dev never touches this class —
 * providers:update writes the user catalog.
 */
final class AiCatalog
{
    public const USER_CATALOG_RELATIVE_PATH = '.hatfield/ai-catalog.yaml';

    private ?string $userCatalogError = null;

    public function __construct(
        private readonly string $catalogPath,
        private readonly string $homeDir,
        private readonly ?LoggerInterface $logger = null,
        private readonly bool $bootstrapUserCatalog = true,
    ) {
    }

    /**
     * Settings-shaped layer: `{ ai: { providers: { ... } } }`, or [] when neither
     * user nor bundled catalog exists.
     *
     * @return array<string, mixed>
     */
    public function loadProviders(): array
    {
        if ($this->bootstrapUserCatalog) {
            $this->ensureUserCatalog();
        }

        $source = $this->readEffectiveCatalog();
        if (null === $source) {
            return [];
        }

        $shaped = [];
        foreach ($source['providers'] as $id => $provider) {
            if (!\is_string($id) || !\is_array($provider)) {
                continue;
            }
            unset($provider['label'], $provider['kind'], $provider['auth_command']);
            $shaped[$id] = $provider;
        }

        return ['ai' => ['providers' => $shaped]];
    }

    /**
     * Copy bundled default to ~/.hatfield/ai-catalog.yaml when the user copy is absent.
     */
    public function ensureUserCatalog(): void
    {
        $userPath = $this->userCatalogPath();
        if (file_exists($userPath)) {
            return;
        }

        if (!is_readable($this->catalogPath)) {
            return;
        }

        $contents = file_get_contents($this->catalogPath);
        if (false === $contents || '' === trim($contents)) {
            return;
        }

        AtomicFileWriter::write($userPath, $contents, fileMode: 0o600, directoryMode: 0o700);
    }

    public function userCatalogPath(): string
    {
        return rtrim($this->homeDir, '/').'/'.self::USER_CATALOG_RELATIVE_PATH;
    }

    /**
     * True when the bundled default version is newer than the user copy.
     * Does not bootstrap or mutate files — callers decide when to ensure/copy.
     *
     * @throws InvalidAiCatalogException when the user copy exists but is broken
     */
    public function isBundledNewerThanUser(): bool
    {
        $user = $this->readUserCatalog();
        $bundled = null === $user ? null : $this->readBundledCatalogForComparison();

        return null !== $bundled && $bundled['version'] > $user['version'];
    }

    /**
     * @return array{version: int, providers: array<string, mixed>}|null
     *
     * @throws InvalidAiCatalogException when the bundled catalog is broken
     */
    public function readBundledCatalog(): ?array
    {
        return $this->readCatalogFile($this->catalogPath);
    }

    /**
     * @return array{version: int, providers: array<string, mixed>}|null null when there is no user copy
     *
     * @throws InvalidAiCatalogException when the user copy exists but is broken
     */
    public function readUserCatalog(): ?array
    {
        return $this->readCatalogFile($this->userCatalogPath());
    }

    /**
     * The catalog in use: the user copy, or the bundled one when the user copy
     * is missing or broken.
     *
     * @return array{version: int, providers: array<string, mixed>}|null
     *
     * @throws InvalidAiCatalogException when the bundled catalog is needed and broken
     */
    public function readEffectiveCatalog(): ?array
    {
        try {
            $user = $this->readUserCatalog();
        } catch (InvalidAiCatalogException $exception) {
            // AiCatalogWarningSubscriber logs this once a log handler exists.
            $this->userCatalogError = $exception->getMessage();

            return $this->readBundledCatalog();
        }

        $this->userCatalogError = null;
        if (null === $user) {
            return $this->readBundledCatalog();
        }
        $this->warnIfBundledNewer($this->readBundledCatalogForComparison(), $user);

        return $user;
    }

    /** Why the last read of the effective catalog ignored the user copy, or null when it did not. */
    public function userCatalogError(): ?string
    {
        return $this->userCatalogError;
    }

    /**
     * @param array{version: int, providers: array<string, mixed>} $catalog
     */
    public function writeUserCatalog(array $catalog): void
    {
        $yaml = Yaml::dump([
            'version' => $catalog['version'],
            'providers' => $catalog['providers'],
        ], 6, 4);

        AtomicFileWriter::write($this->userCatalogPath(), $yaml, fileMode: 0o600, directoryMode: 0o700);
    }

    /**
     * A broken bundled catalog must not take a valid user copy out of use.
     *
     * @return array{version: int, providers: array<string, mixed>}|null
     */
    private function readBundledCatalogForComparison(): ?array
    {
        try {
            return $this->readBundledCatalog();
        } catch (InvalidAiCatalogException $exception) {
            $this->logger?->warning('Cannot compare your AI catalog with the bundled one: '.$exception->getMessage(), [
                'component' => 'ai_catalog',
                'event_type' => 'ai_catalog.bundled_invalid',
            ]);

            return null;
        }
    }

    /**
     * @return array{version: int, providers: array<string, mixed>}|null null when the file does not exist
     *
     * @throws InvalidAiCatalogException when the file exists but holds no usable catalog
     */
    private function readCatalogFile(string $path): ?array
    {
        if (!file_exists($path)) {
            return null;
        }

        // @: Symfony's debug ErrorHandler would convert the warning into an ErrorException.
        error_clear_last();
        $content = @file_get_contents($path);
        if (false === $content) {
            throw self::invalid($path, error_get_last()['message'] ?? 'the file cannot be read');
        }
        if ('' === trim($content)) {
            throw self::invalid($path, 'the file is empty');
        }

        try {
            $data = Yaml::parse($content);
        } catch (ParseException $exception) {
            throw self::invalid($path, $exception->getMessage(), $exception);
        }

        if (!\is_array($data)) {
            throw self::invalid($path, 'the document is not a mapping');
        }

        $providers = $data['providers'] ?? null;
        if (!\is_array($providers)) {
            throw self::invalid($path, '"providers" is missing or not a mapping');
        }

        $version = $data['version'] ?? 0;
        if (!is_numeric($version)) {
            $version = 0;
        }

        return [
            'version' => (int) $version,
            'providers' => $providers,
        ];
    }

    private static function invalid(string $path, string $reason, ?\Throwable $previous = null): InvalidAiCatalogException
    {
        return new InvalidAiCatalogException(\sprintf('%s is broken: %s', $path, $reason), previous: $previous);
    }

    /**
     * @param array{version: int, providers: array<string, mixed>}|null $bundled
     * @param array{version: int, providers: array<string, mixed>}      $user
     */
    private function warnIfBundledNewer(?array $bundled, array $user): void
    {
        if (null === $bundled || $bundled['version'] <= $user['version']) {
            return;
        }

        $this->logger?->warning(\sprintf(
            'AI catalog default version %d is newer than your copy (%d). Run `hatfield providers:update` to refresh %s.',
            $bundled['version'],
            $user['version'],
            $this->userCatalogPath(),
        ));
    }
}
