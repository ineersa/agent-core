<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Config;

/**
 * Top-level Hatfield `prompts: []` settings.
 *
 * Holds a list of paths (files or directories) specified in the user's
 * Hatfield settings YAML. These paths are in addition to the built-in
 * auto-discovery directories (~/.hatfield/prompts/ and <cwd>/.hatfield/prompts/).
 *
 * Path resolution (tilde, %kernel.project_dir%, relative paths) is handled
 * by the declarative PATH_CONFIG entry in AppConfigLoader, not here.
 */
final readonly class PromptsConfig
{
    /** @param list<string> $paths */
    public function __construct(
        public array $paths = [],
    ) {
    }

    /**
     * Build from raw config data (e.g. a YAML-parsed array).
     *
     * Explicitly configured values are validated strictly: a malformed
     * section or entry fails configuration load. Omission (the key absent
     * from the merged config) is handled by the caller and yields the
     * default empty list.
     */
    public static function fromRaw(mixed $raw): self
    {
        return new self(self::strictPathList($raw, 'prompts'));
    }

    /**
     * Validate a configured path list: null, scalars, mappings and
     * non-string or blank entries are rejected, because a dropped path
     * would look configured but never load.
     *
     * Shared by `prompts`, `agents.paths` and AppConfigLoader's
     * strict-list path resolution so all three report the same errors.
     *
     * @return list<string>
     */
    public static function strictPathList(mixed $value, string $name): array
    {
        if (!\is_array($value)) {
            throw new \InvalidArgumentException(\sprintf('Invalid value for %s: expected list of strings, got %s.', $name, get_debug_type($value)));
        }

        if (!array_is_list($value)) {
            throw new \InvalidArgumentException(\sprintf('Invalid value for %s: expected list of strings, got associative array.', $name));
        }

        foreach ($value as $index => $item) {
            if (!\is_string($item)) {
                throw new \InvalidArgumentException(\sprintf('Invalid value for %s[%d]: expected a non-empty string, got %s.', $name, $index, get_debug_type($item)));
            }
            if ('' === trim($item)) {
                throw new \InvalidArgumentException(\sprintf('Invalid value for %s[%d]: expected a non-empty string, got blank string.', $name, $index));
            }
        }

        return $value;
    }

    public static function fromAppConfig(AppConfig $appConfig): self
    {
        return $appConfig->prompts;
    }
}
