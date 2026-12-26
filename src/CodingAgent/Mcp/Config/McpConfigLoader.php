<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Mcp\Config;

use Ineersa\CodingAgent\Config\SettingsPathResolver;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Serializer\Exception\ExtraAttributesException;
use Symfony\Component\Serializer\Exception\MissingConstructorArgumentsException;
use Symfony\Component\Serializer\Exception\NotNormalizableValueException;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Validator\ConstraintViolationInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Loads typed MCP configuration from global and project .hatfield/mcp.json files.
 *
 * Owns JSON/root shape, source-aware merge/disable semantics, env/header
 * interpolation, cwd resolution, and secret-safe exception translation.
 * Per-server field hydration/type validation uses Symfony Serializer + Validator
 * on {@see McpServerDefinitionDTO}.
 *
 * Merge semantics:
 *  - Project server definitions replace whole global definitions by server name.
 *  - A project server with only `{ "enabled": false }` disables an inherited server.
 *  - Non-inherited disable-only entries fail validation.
 *
 * Missing files contribute no servers. Read errors are reported with PHP's reason.
 */
final class McpConfigLoader
{
    /**
     * The variables a stdio child is given when a client sets others: those the MCP SDKs give by default, which
     * let it find its command and its home.
     */
    private const array DEFAULT_CHILD_ENVIRONMENT = ['HOME', 'LOGNAME', 'PATH', 'SHELL', 'TERM', 'USER'];

    public function __construct(
        private readonly SettingsPathResolver $pathResolver,
        private readonly string $projectCwd,
        private readonly DenormalizerInterface $denormalizer,
        private readonly ValidatorInterface $validator,
    ) {
    }

    /**
     * @throws \RuntimeException for validation or interpolation failures
     */
    public function load(): McpConfigDTO
    {
        $globalRaw = $this->loadJsonFile('~/.hatfield/mcp.json', $this->pathResolver->getHomeDir());
        $projectRaw = $this->loadJsonFile($this->projectCwd.'/.hatfield/mcp.json', $this->projectCwd);

        $globalServers = $this->extractServers($globalRaw, '~/.hatfield/mcp.json');
        if ([] !== $globalServers) {
            $globalServers = $this->validate($globalServers, null);
        }

        $projectServers = $this->extractServers($projectRaw, $this->projectCwd.'/.hatfield/mcp.json');
        if ([] !== $projectServers) {
            $projectServers = $this->validate($projectServers, $globalServers);
        }

        // Merge: project overrides global by whole-server replacement
        $mergedRaw = array_merge($globalServers, $projectServers);

        foreach ($mergedRaw as $name => $data) {
            if (\is_array($data) && ($data['enabled'] ?? true) === false) {
                unset($mergedRaw[$name]);
            }
        }

        $servers = [];
        foreach ($mergedRaw as $name => $data) {
            if (!\is_array($data) || !\is_string($name)) {
                continue;
            }

            // Drop transport-inapplicable fields before interpolation (historical ignore semantics).
            $data = $this->stripTransportInapplicableFields($data);

            // Interpolate env and headers BEFORE building DTO
            if (isset($data['env']) && \is_array($data['env'])) {
                /** @var array<string, string> $env */
                $env = $data['env'];
                $data['env'] = $this->interpolateMap($env, $name, 'env');
            }

            if (\is_string($data['oauth']['clientSecret'] ?? null)) {
                $data['oauth']['clientSecret'] = $this->interpolateValue($data['oauth']['clientSecret'], $name, 'oauth.clientSecret');
            }

            if (isset($data['headers']) && \is_array($data['headers'])) {
                /** @var array<string, string> $headers */
                $headers = $data['headers'];
                $data['headers'] = $this->interpolateMap($headers, $name, 'headers');
            }

            // Resolve relative cwd to project CWD
            if (isset($data['cwd']) && \is_string($data['cwd']) && '' !== $data['cwd']) {
                $data['cwd'] = $this->resolveCwd($data['cwd'], $name);
            }

            $servers[$name] = $this->hydrateServerDefinition($name, $data);
        }

        return new McpConfigDTO(servers: $servers);
    }

    /**
     * A server a client gave a session over its protocol, in the shape of one from the files and validated as one.
     * Its values are the client's: nothing is read for it from the environment of this process but the
     * environment a stdio child starts with, under the variables the client sets, which is how a configured
     * server without an env of its own starts as well.
     *
     * @param array<string, mixed> $data
     *
     * @throws \RuntimeException When the server cannot be taken, its reason said as a configured server's is
     */
    public function hydrateClientServer(string $name, array $data): McpServerDefinitionDTO
    {
        // Servers are kept by name, as the keys of an array, and PHP turns a key that is a whole number into an
        // integer. Such a name would not stay one, and the catalog of the whole run was lost over it once. Read
        // here, the refusal reaches the client as a notice and leaves the other servers alone.
        if (\is_int(array_keys([$name => true])[0])) {
            throw new \RuntimeException(\sprintf('MCP server "%s": a name that is a whole number cannot be taken: Hatfield keeps its servers by name. Name it otherwise.', $name));
        }

        if (\array_key_exists('command', $data) && \is_array($data['env'] ?? null)) {
            // A configured server's env is the whole environment of its child; the variables a client sets are
            // added, and win by name.
            $data['env'] = [...$this->defaultChildEnvironment(), ...$data['env']];
        }

        $server = $this->hydrateServerDefinition($name, $data);
        if (null === $server->transportType) {
            // The files are refused a server without one when they are validated, before any server is hydrated.
            throw new \RuntimeException(\sprintf('MCP server "%s": missing transport. Define "command" for a STDIO server or "url" for an HTTP server.', $name));
        }

        return $server;
    }

    /**
     * @return array<string, string>
     */
    private function defaultChildEnvironment(): array
    {
        $environment = [];
        foreach (self::DEFAULT_CHILD_ENVIRONMENT as $name) {
            $value = getenv($name);
            if (false !== $value) {
                $environment[$name] = $value;
            }
        }

        return $environment;
    }

    /**
     * @return array<string, mixed>
     */
    private function loadJsonFile(string $pathPattern, string $baseDir): array
    {
        $resolved = $this->pathResolver->resolve($pathPattern, $baseDir);

        try {
            $content = (new Filesystem())->readFile($resolved);
        } catch (IOException $e) {
            // A failed stat also means the directory might not be searchable.
            $parent = \dirname($resolved);
            if (!file_exists($resolved) && !is_link($resolved) && (!file_exists($parent) || is_executable($parent))) {
                return [];
            }

            throw new \RuntimeException($e->getMessage(), previous: $e);
        }

        $decoded = json_decode($content, true);

        if (\JSON_ERROR_NONE !== json_last_error()) {
            throw new \RuntimeException(\sprintf('MCP config file "%s" is not valid JSON: %s.', $resolved, json_last_error_msg()));
        }

        if (!\is_array($decoded)) {
            throw new \RuntimeException(\sprintf('MCP config file "%s" must contain a JSON object.', $resolved));
        }

        return $decoded;
    }

    /**
     * @param array<string, mixed> $raw
     *
     * @return array<string, mixed>
     */
    private function extractServers(array $raw, string $source): array
    {
        if (!\array_key_exists('mcpServers', $raw)) {
            return [];
        }

        $servers = $raw['mcpServers'];

        if (!\is_array($servers)) {
            throw new \RuntimeException(\sprintf('MCP config file "%s": "mcpServers" must be a JSON object, got %s.', $source, \gettype($servers)));
        }

        return $servers;
    }

    /**
     * @param array<string, mixed>      $rawServers
     * @param array<string, mixed>|null $globalServers
     *
     * @return array<string, mixed>
     */
    private function validate(array $rawServers, ?array $globalServers = null): array
    {
        foreach ($rawServers as $name => $data) {
            if (!\is_string($name) || '' === $name) {
                throw new \RuntimeException('MCP config: server name must be a non-empty string.');
            }

            if (!\is_array($data)) {
                throw new \RuntimeException(\sprintf('MCP server "%s": server definition must be an object.', $name));
            }

            $this->validateServer($name, $data, $globalServers);
        }

        return $rawServers;
    }

    /**
     * Hydrate/validate every raw server via Serializer+Validator first, then apply
     * source-aware no-transport rules using the typed DTO.
     *
     * A no-transport definition is allowed only as an inherited project disable
     * marker (`enabled: false`). All field/type/unknown-field checks run first,
     * including on disable markers.
     *
     * @param array<string, mixed>      $data
     * @param array<string, mixed>|null $globalServers
     */
    private function validateServer(string $name, array $data, ?array $globalServers): void
    {
        $dto = $this->hydrateServerDefinition($name, $data);

        if (null !== $dto->transportType) {
            return;
        }

        $isInherited = null !== $globalServers && \array_key_exists($name, $globalServers);

        if ($isInherited) {
            if (false === $dto->enabled) {
                return;
            }

            throw new \RuntimeException(\sprintf('MCP server "%s": missing transport (command or url). An inherited server override must define a transport or explicitly set "enabled": false.', $name));
        }

        if (false === $dto->enabled) {
            throw new \RuntimeException(\sprintf('MCP server "%s": cannot define a server with only "enabled": false and no transport. This server is not inherited from global config.', $name));
        }

        throw new \RuntimeException(\sprintf('MCP server "%s": missing transport. Define "command" for a STDIO server or "url" for an HTTP server.', $name));
    }

    /**
     * Denormalize + validate one server definition.
     *
     * Strips transport-inapplicable fields and the non-user transportType key so
     * historical ignore-semantics and derived transport are preserved.
     *
     * @param array<string, mixed> $data
     */
    private function hydrateServerDefinition(string $name, array $data): McpServerDefinitionDTO
    {
        $payload = $this->prepareServerPayload($name, $data);

        try {
            /** @var McpServerDefinitionDTO $dto */
            $dto = $this->denormalizer->denormalize(
                $payload,
                McpServerDefinitionDTO::class,
                context: [
                    AbstractObjectNormalizer::ALLOW_EXTRA_ATTRIBUTES => false,
                ],
            );
        } catch (ExtraAttributesException $e) {
            $extra = $e->getExtraAttributes();
            $first = (string) reset($extra);

            throw new \RuntimeException(\sprintf('MCP server "%s": unknown field "%s".', $name, $first));
        } catch (MissingConstructorArgumentsException $e) {
            $missing = $e->getMissingConstructorArguments();
            $first = ltrim((string) reset($missing), '$');

            throw new \RuntimeException(\sprintf('MCP server "%s": "%s" is required.', $name, $first));
        } catch (NotNormalizableValueException $e) {
            $path = $e->getPath() ?? 'a field';
            $expected = $e->getExpectedTypes() ?? [];
            $typeHint = [] === $expected ? 'a valid value' : implode('|', $expected);

            throw new \RuntimeException(\sprintf('MCP server "%s": "%s" must be of type %s.', $name, $path, $typeHint));
        } catch (\TypeError $e) {
            $field = 'a field';
            if (preg_match('/Argument #\d+ \(\$(\w+)\)/', $e->getMessage(), $matches)) {
                $field = $matches[1];
            }

            throw new \RuntimeException(\sprintf('MCP server "%s": "%s" has an invalid type.', $name, $field));
        } catch (\ValueError $e) {
            // Backed enum construction failures (e.g. invalid availability).
            if (str_contains($e->getMessage(), 'McpServerAvailabilityEnum')) {
                throw new \RuntimeException(\sprintf('MCP server "%s": "availability" must be one of: all, specific.', $name));
            }

            throw new \RuntimeException(\sprintf('MCP server "%s": %s', $name, $e->getMessage()));
        }

        $violations = $this->validator->validate($dto);
        if (0 === $violations->count()) {
            return $dto;
        }

        /** @var ConstraintViolationInterface $violation */
        $violation = $violations->get(0);
        $propertyPath = $violation->getPropertyPath();
        $message = (string) $violation->getMessage();

        if ('' === $propertyPath) {
            throw new \RuntimeException(\sprintf('MCP server "%s": %s', $name, $message));
        }

        throw new \RuntimeException(\sprintf('MCP server "%s": "%s": %s', $name, $propertyPath, $message));
    }

    /**
     * Inject server name, drop non-user transportType and the removed discovery setting, ignore
     * transport-inapplicable fields.
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private function prepareServerPayload(string $name, array $data): array
    {
        $payload = $this->stripTransportInapplicableFields($data);
        $payload['name'] = $name;
        // `discovery` is a removed setting: a file that still has it loads, and the value is ignored.
        unset($payload['transportType'], $payload['discovery']);

        return $payload;
    }

    /**
     * Preserve historical behavior: transport-inapplicable fields are ignored, not rejected.
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private function stripTransportInapplicableFields(array $data): array
    {
        $hasCommand = isset($data['command']);
        $hasUrl = isset($data['url']);

        if (!$hasCommand) {
            unset($data['args'], $data['env'], $data['cwd']);
        }
        if (!$hasUrl) {
            unset($data['headers'], $data['oauth']);
        }

        return $data;
    }

    /**
     * @param array<string, string> $map
     *
     * @return array<string, string>
     */
    private function interpolateMap(array $map, string $server, string $field): array
    {
        $result = [];

        foreach ($map as $key => $value) {
            $result[$key] = $this->interpolateValue($value, $server, \sprintf('%s.%s', $field, $key));
        }

        return $result;
    }

    private function interpolateValue(string $value, string $server, string $context): string
    {
        if (!str_contains($value, '${')) {
            return $value;
        }

        return preg_replace_callback(
            '/\$\{([A-Za-z_][A-Za-z0-9_]*)\}/',
            static function (array $matches) use ($server, $context): string {
                $varName = $matches[1];
                $resolved = getenv($varName);

                if (false === $resolved) {
                    throw new \RuntimeException(\sprintf('MCP server "%s": environment variable "%s" referenced in "%s" is not set.', $server, $varName, $context));
                }

                if ('' === $resolved) {
                    throw new \RuntimeException(\sprintf('MCP server "%s": environment variable "%s" referenced in "%s" is empty. Set the variable or remove the interpolation reference.', $server, $varName, $context));
                }

                return $resolved;
            },
            $value,
        );
    }

    private function resolveCwd(string $cwd, string $server): string
    {
        if (str_starts_with($cwd, '/')) {
            return $cwd;
        }

        try {
            return $this->pathResolver->resolve($cwd, $this->projectCwd);
        } catch (\InvalidArgumentException $exception) {
            // Callers degrade on the RuntimeException of every other configuration error.
            throw new \RuntimeException(\sprintf('MCP server "%s": "cwd": %s', $server, $exception->getMessage()), previous: $exception);
        }
    }
}
