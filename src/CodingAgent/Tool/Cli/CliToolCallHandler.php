<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tool\Cli;

use HelgeSverre\Toon\Toon;
use Ineersa\AgentCore\Application\Tool\StackToolExecutionContextAccessor;
use Ineersa\AgentCore\Application\Tool\ToolCallFailure;
use Ineersa\AgentCore\Application\Tool\ToolContext;
use Ineersa\AgentCore\Contract\Hook\CancellationTokenInterface;
use Ineersa\AgentCore\Contract\RunOperationalStatusReaderInterface;
use Ineersa\AgentCore\Contract\Tool\ActiveToolSet;
use Ineersa\AgentCore\Contract\Tool\ToolBatchStoreInterface;
use Ineersa\AgentCore\Contract\Tool\ToolSetResolverInterface;
use Ineersa\AgentCore\Domain\Message\MessageContentText;
use Ineersa\AgentCore\Domain\Tool\DeferredToolCompletionOutcome;
use Ineersa\AgentCore\Domain\Tool\ToolExecutionHumanInputSuspension;
use Ineersa\AgentCore\Domain\Tool\ToolExecutionRefusal;
use Ineersa\AgentCore\Domain\Tool\ToolResult;
use Ineersa\AgentCore\Infrastructure\SymfonyAi\RunCancellationToken;
use Ineersa\CodingAgent\Agent\Execution\RunStartedMetadataReader;
use Ineersa\CodingAgent\Mcp\Context\McpContextBuilder;
use Ineersa\CodingAgent\Mcp\Exception\McpDiscoveryNotAvailableException;
use Ineersa\CodingAgent\Mcp\Tool\McpDiscoveryService;
use Ineersa\CodingAgent\Mcp\Tool\McpToolHandler;
use Ineersa\CodingAgent\Tool\BackgroundProcessManager;
use Ineersa\CodingAgent\Tool\BashTool;
use Ineersa\CodingAgent\Tool\Cli\DTO\CliToolCallDTO;
use Ineersa\CodingAgent\Tool\Cli\DTO\CliToolCallReplyDTO;
use Ineersa\CodingAgent\Tool\NestedToolExecutor;
use Ineersa\CodingAgent\Tool\RegistryBackedToolbox;
use Ineersa\CodingAgent\Tool\ToolFilterRuntimeConfig;
use Ineersa\CodingAgent\Tool\ToolRegistryInterface;
use Ineersa\CodingAgent\Tool\ToolSurfaceModeEnum;
use Ineersa\CodingAgent\Tool\ToolSurfaceToolSetResolver;
use Ineersa\SqliteQueue\Messenger\TransportFactory;
use Psr\Log\LoggerInterface;
use Symfony\AI\Agent\Toolbox\Exception\InvalidToolCallArgumentsException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Runs one `hatfield` CLI request for the bash call that owns it.
 *
 * Every request proves its owner again: the bash invocation's wrapper must
 * still run (expiry is its exit) and, while its batch exists, the canonical
 * call must be that bash call. The reach rule follows: `hatfield mcp` reaches
 * MCP tools, `hatfield tools` every other tool of the run's allowlist except
 * the ones the model calls itself; any other name is unknown. The tool then runs through the nested
 * executor without human input: approval applied once, to the bash command.
 * A CLI call is not a canonical tool call; it is audited in the logs only.
 */
#[AsMessageHandler(fromTransport: 'tool')]
final readonly class CliToolCallHandler
{
    public const string REPLY_QUEUE_PREFIX = 'cli_reply.';

    private const int EXIT_FAILED = 1;

    private const int EXIT_USAGE = 2;

    private const int EXIT_REFUSED = 3;

    public function __construct(
        private ValidatorInterface $validator,
        private ToolBatchStoreInterface $batches,
        private BackgroundProcessManager $processes,
        private RunOperationalStatusReaderInterface $status,
        private StackToolExecutionContextAccessor $contexts,
        private NestedToolExecutor $executor,
        private ToolSetResolverInterface $toolSets,
        private ToolRegistryInterface $registry,
        private RegistryBackedToolbox $toolbox,
        private McpDiscoveryService $discovery,
        private McpContextBuilder $mcpScope,
        private RunStartedMetadataReader $runMetadata,
        private NormalizerInterface $normalizer,
        private ToolFilterRuntimeConfig $toolFilters,
        private TransportFactory $transports,
        #[Autowire(service: 'messenger.transport.native_php_serializer')] private SerializerInterface $serializer,
        private LoggerInterface $logger,
        #[Autowire('%env(HATFIELD_SQLITE_QUEUE_ENDPOINT)%')] private string $endpoint,
    ) {
    }

    public function __invoke(CliToolCallDTO $request): void
    {
        if (1 !== preg_match('/^[a-f0-9]{32}$/D', $request->requestId)) {
            // No reply queue can be named for it; the sender waits on its own valid ID.
            $this->logger->warning('cli_tool_call.unaddressable', [
                'component' => 'tool.cli', 'event_type' => 'cli_tool_call.unaddressable',
                'run_id' => $request->runId, 'session_id' => $request->runId,
            ]);

            return;
        }
        try {
            [$exitCode, $output] = $this->handle($request);
        } catch (\Throwable $error) {
            // Answered, not rethrown: a redelivered request would run its tool again.
            $this->logger->error('cli_tool_call.failed', [
                'component' => 'tool.cli', 'event_type' => 'cli_tool_call.failed',
                'run_id' => $request->runId, 'session_id' => $request->runId, 'exception' => $error,
            ]);
            [$exitCode, $output] = [self::EXIT_FAILED, self::failure($error)];
        }
        $this->logger->info('cli_tool_call.completed', [
            'component' => 'tool.cli', 'event_type' => 'cli_tool_call.completed',
            'run_id' => $request->runId, 'session_id' => $request->runId,
            'group' => $request->group, 'operation' => $request->operation,
            'tool_name' => 'call' === $request->operation ? $request->name : null,
            'exit_code' => $exitCode,
        ]);
        try {
            $transport = $this->transports->createTransport('sqlite-queue://'.self::REPLY_QUEUE_PREFIX.$request->requestId, ['endpoint' => $this->endpoint], $this->serializer);
            try {
                $transport->send(new Envelope(new CliToolCallReplyDTO($request->requestId, $exitCode, $output)));
            } finally {
                $transport->close();
            }
        } catch (\Throwable $error) {
            // Intentional degradation, not a retry: redelivery would run the tool again.
            // The CLI keeps waiting until its bash call ends.
            $this->logger->error('cli_tool_call.reply_failed', [
                'component' => 'tool.cli', 'event_type' => 'cli_tool_call.reply_failed',
                'run_id' => $request->runId, 'session_id' => $request->runId, 'exception' => $error,
            ]);
        }
    }

    /**
     * The call line of a tool: each top-level property a flag, optional ones in
     * brackets, enums inline, a list or object's JSON shape from its schema, and an
     * integer or number's inclusive bounds where its schema declares them.
     *
     * @param array<string, mixed>|null $parameters
     */
    public static function usage(string $group, string $name, ?array $parameters): string
    {
        $properties = \is_array($parameters['properties'] ?? null) ? $parameters['properties'] : [];
        $required = \is_array($parameters['required'] ?? null) ? $parameters['required'] : [];
        $parts = ['hatfield', $group, $name];
        foreach ($properties as $property => $schema) {
            $type = self::type($schema);
            $value = \in_array($type, ['array', 'object'], true) ? self::shape($schema) : (self::enum($schema) ?? $type ?? 'json');
            if (\is_array($schema) && \in_array($type, ['integer', 'number'], true) && null === self::enum($schema)) {
                // `min`/`max` are inclusive, as in the schema; zero is a bound like any other.
                foreach (['minimum' => 'min', 'maximum' => 'max'] as $keyword => $label) {
                    if (\is_int($schema[$keyword] ?? null) || \is_float($schema[$keyword] ?? null)) {
                        $value .= ' '.$label.'='.$schema[$keyword];
                    }
                }
            }
            $flag = '--'.$property.('boolean' === $type ? '' : ' <'.$value.'>');
            $parts[] = \in_array($property, $required, true) ? $flag : '['.$flag.']';
        }

        return implode(' ', $parts);
    }

    /**
     * The tools a group reaches in a tool set, as `hatfield tools` lists them and the
     * `<hatfield_cli>` system prompt section shows them: the schema-built usage line and the
     * description's first sentence.
     *
     * @param list<string> $allowList
     *
     * @return list<array{name: string, usage: string, summary: string}>
     */
    public function toolRows(string $group, array $allowList): array
    {
        $rows = [];
        foreach ($allowList as $name) {
            if (null === $this->reach($group, $name, $allowList)) {
                $rows[] = [
                    'name' => $name,
                    'usage' => self::usage($group, $name, $this->parameters($name)),
                    'summary' => self::firstSentence($this->registry->toolDefinition($name)->description ?? ''),
                ];
            }
        }

        return $rows;
    }

    /**
     * A JSON value's shape, TypeScript-like: `string[]`, `{priority?: low|high}`. Cut to
     * `…` past depth 2 or about 80 characters; a schema without one type (`anyOf`, no
     * type) is `json`.
     */
    private static function shape(mixed $schema, int $depth = 0): string
    {
        if ($depth > 2) {
            return '…';
        }
        $enum = self::enum($schema);
        if (null !== $enum) {
            return $enum;
        }
        $type = self::type($schema);
        if ('array' === $type) {
            $item = self::shape(\is_array($schema) ? ($schema['items'] ?? null) : null, $depth + 1);

            return (str_contains($item, '|') ? '('.$item.')' : $item).'[]';
        }
        if ('object' === $type) {
            $properties = \is_array($schema) && \is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
            if ([] === $properties) {
                return '{…}';
            }
            $required = \is_array($schema['required'] ?? null) ? $schema['required'] : [];
            $fields = [];
            foreach ($properties as $property => $field) {
                $fields[] = $property.(\in_array($property, $required, true) ? '' : '?').': '.self::shape($field, $depth + 1);
                if (mb_strlen(implode(', ', $fields)) > 80) {
                    array_pop($fields);
                    $fields[] = '…';
                    break;
                }
            }

            return '{'.implode(', ', $fields).'}';
        }

        return $type ?? 'json';
    }

    /** @return array{int, string} */
    private function handle(CliToolCallDTO $request): array
    {
        if (ToolSurfaceModeEnum::Cli !== $this->toolFilters->surface) {
            return self::refused('The hatfield CLI is not available in this session.');
        }
        if (0 !== $this->validator->validate($request)->count()) {
            return self::usageError('Invalid hatfield CLI request.');
        }
        $owner = json_decode($request->owner, true);
        if (!\is_array($owner) || !\is_int($owner[0] ?? null) || !\is_string($owner[1] ?? null) || !\is_string($owner[2] ?? null)) {
            return self::refused('No bash call owns this request: run hatfield from a bash tool call.');
        }
        [$turn, $stepId, $toolCallId] = $owner;
        $state = $this->processes->invocationState($request->runId, $request->owner);
        $call = $this->batches->loadCall($request->runId, $turn, $stepId, $toolCallId);
        // A settled batch is gone; only a backgrounded bash call outlives it.
        if (null === $state || !$state['running'] || (null === $call ? !$state['backgrounded'] : BashTool::NAME !== $call->toolName)) {
            return self::refused('The bash call that ran hatfield is no longer running.');
        }
        $parent = new RunCancellationToken($this->status, $request->runId);
        $token = new class($parent, fn (): ?array => $this->processes->invocationState($request->runId, $request->owner)) implements CancellationTokenInterface {
            private bool $backgrounded = false;

            public function __construct(private CancellationTokenInterface $parent, private \Closure $state)
            {
            }

            public function isCancellationRequested(): bool
            {
                $state = ($this->state)();
                if (true !== ($state['running'] ?? false)) {
                    return true;
                }
                // A backgrounded bash call outlives its turn, as its own job does. Read on every check, since bash
                // can be backgrounded while the call runs, and latched: a backgrounded call never rejoins its turn.
                $this->backgrounded = $this->backgrounded || $state['backgrounded'];

                return !$this->backgrounded && $this->parent->isCancellationRequested();
            }
        };
        if ($token->isCancellationRequested()) {
            return self::refused('The bash call that ran hatfield is no longer running.');
        }
        // All resolvers key on run and turn; a backgrounded call's batch may be gone.
        $active = $this->toolSets->resolve($call->toolsRef ?? 'registered', $turn, $request->runId);

        try {
            return match ($request->operation) {
                'servers' => [0, self::toon(['servers' => $this->discovery->serverStates($active, $request->runId, $this->mcpScope->servers($this->allowedMcpTools($request->runId)))])],
                'search' => $this->search($request, $active),
                'list' => [0, self::toon(['tools' => $this->toolRows($request->group, $active->allowListNames)])],
                'describe' => $this->describe($request, $active),
                default => $this->call($request, $active, $turn, $stepId, $toolCallId, $call?->parentModel, $token),
            };
        } catch (McpDiscoveryNotAvailableException $exception) {
            return self::usageError($exception->getMessage(), 'List them with: hatfield mcp servers, or hatfield mcp search <query>.');
        }
    }

    /** @return array{int, string} */
    private function search(CliToolCallDTO $request, ActiveToolSet $active): array
    {
        if ('' === trim($request->name)) {
            return self::usageError('Missing search query.', 'hatfield mcp search <query> [--server <name>] [--limit <1-100>]');
        }
        try {
            $flags = $this->typedFlags($request->flags, ['properties' => ['server' => ['type' => 'string'], 'limit' => ['type' => 'integer']]]);
        } catch (\InvalidArgumentException $exception) {
            return self::usageError($exception->getMessage(), 'hatfield mcp search <query> [--server <name>] [--limit <1-100>]');
        }
        $limit = $flags['limit'] ?? 20;
        if (!\is_int($limit) || $limit < 1 || $limit > 100) {
            return self::usageError('--limit must be between 1 and 100.');
        }
        $result = $this->discovery->searchTools($active, $request->runId, $request->name, $flags['server'] ?? null, $limit);

        return [0, self::toon($this->normalizer->normalize($result))];
    }

    /** @return array{int, string} */
    private function describe(CliToolCallDTO $request, ActiveToolSet $active): array
    {
        $target = trim($request->name);
        if ('mcp' === $request->group && '' !== $target && !str_contains($target, '/') && null === $this->registry->toolDefinition($target)) {
            $server = $this->discovery->describeServer($active, $request->runId, $target, 100);

            return [0, self::toon($this->normalizer->normalize($server))];
        }
        $name = $target;
        if ('mcp' === $request->group && str_contains($target, '/')) {
            // server/tool names the tool as its server does, or by its Hatfield name.
            [$server, $tool] = explode('/', $target, 2);
            $name = null;
            foreach ($this->discovery->availableServers($active, $request->runId)[$server]->tools ?? [] as $candidate) {
                if ($tool === $candidate->mcpName || $tool === $candidate->hatfieldName) {
                    $name = $candidate->hatfieldName;
                }
            }
            if (null === $name) {
                throw new McpDiscoveryNotAvailableException('MCP tool not available.');
            }
        }
        $refusal = $this->reach($request->group, $name, $active->allowListNames);
        if (null !== $refusal) {
            return $refusal;
        }
        $definition = $this->registry->toolDefinition($name);
        $parameters = $this->parameters($name);
        $arguments = [];
        foreach (\is_array($parameters['properties'] ?? null) ? $parameters['properties'] : [] as $property => $schema) {
            $type = self::type($schema);
            $json = \in_array($type, ['array', 'object'], true);
            $description = \is_array($schema) && \is_string($schema['description'] ?? null) ? trim($schema['description']) : '';
            $arguments[] = [
                'name' => (string) $property,
                'type' => $json ? self::shape($schema) : $type ?? 'json',
                'required' => \in_array($property, \is_array($parameters['required'] ?? null) ? $parameters['required'] : [], true),
                'description' => match (true) {
                    $json => ('' !== $description ? $description.' ' : '').'JSON '.('array' === $type ? 'array' : 'object').'.',
                    null === $type => ('' !== $description ? $description.' ' : '').'Any JSON value, or a plain string.',
                    default => $description,
                },
            ];
        }

        return [0, self::toon([
            'name' => $name,
            'usage' => self::usage($request->group, $name, $parameters),
            'description' => $definition->description ?? '',
            'arguments' => $arguments,
            'guidelines' => $definition->promptGuidelines ?? [],
        ])];
    }

    /** @return array{int, string} */
    private function call(CliToolCallDTO $request, ActiveToolSet $active, int $turn, string $stepId, string $ownerId, ?string $parentModel, CancellationTokenInterface $token): array
    {
        $refusal = $this->reach($request->group, $request->name, $active->allowListNames);
        if (null !== $refusal) {
            return $refusal;
        }
        $parameters = $this->parameters($request->name);
        $usage = self::usage($request->group, $request->name, $parameters);
        try {
            $arguments = $this->typedFlags($request->flags, $parameters);
        } catch (\InvalidArgumentException $exception) {
            return self::usageError($exception->getMessage(), 'Call it as '.$usage.'.');
        }
        $owner = new ToolContext($request->runId, $turn, $ownerId, BashTool::NAME, $token, null, 0, stepId: $stepId, parentModel: $parentModel, allowsHumanInput: false);
        $id = 'cli-'.$request->requestId;
        try {
            $value = $this->contexts->with($owner, fn (): mixed => $this->executor->execute($id, $request->name, $arguments, $owner, $token));
        } catch (InvalidToolCallArgumentsException $exception) {
            return [self::EXIT_USAGE, self::failure(ToolCallFailure::invalidArguments($exception, 'hatfield '.$request->group.' '.$request->name, $usage, $parameters))];
        } catch (\Throwable $error) {
            // The original error, as a direct call's failure carries it.
            return [self::EXIT_FAILED, self::failure($error)];
        }
        if ($value instanceof ToolExecutionRefusal) {
            // A hook stopped the call: its refusal, as a direct call reports it.
            return self::refused(ToolCallFailure::resultText($value->result));
        }
        if ($value instanceof DeferredToolCompletionOutcome || $value instanceof ToolExecutionHumanInputSuspension) {
            return [self::EXIT_FAILED, self::toon(['error' => 'Deferred or interactive results are not supported in hatfield CLI calls.', 'hint' => null, 'retryable' => false])];
        }
        if ($value instanceof ToolResult) {
            if ($this->registry->toolDefinition($request->name)?->handler instanceof McpToolHandler) {
                // An MCP tool's structured content is the server's whole result: print the server's
                // own structured content, else the mapped text, which keeps resources and image refs.
                $server = \is_array($value->structuredContent) && \array_key_exists('structuredContent', $value->structuredContent);

                return $server ? self::json($value->structuredContent['structuredContent'])
                    : [0, MessageContentText::join($value->content, textPartsOnly: true)];
            }

            // Structured content is data, a string included, so it keeps its JSON type; without it, the tool's text.
            return $this->executor->returnsStructuredContent($request->name, $value) ? self::json($value->structuredContent)
                : [0, MessageContentText::join($value->content, textPartsOnly: true)];
        }
        if (\is_string($value) || $value instanceof \Stringable) {
            // A tool's own text, unchanged.
            return [0, (string) $value];
        }

        return self::json($value);
    }

    /**
     * Data, as JSON for jq.
     *
     * @return array{int, string}
     */
    private static function json(mixed $value): array
    {
        try {
            return [0, json_encode($value, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_PRESERVE_ZERO_FRACTION | \JSON_THROW_ON_ERROR)."\n"];
        } catch (\JsonException $error) {
            return [self::EXIT_FAILED, self::failure($error)];
        }
    }

    /**
     * The MCP grant `<mcp_servers>` was built from: a child's scoped MCP tools, or null for a
     * top-level run's global scope.
     *
     * @return list<string>|null
     */
    private function allowedMcpTools(string $runId): ?array
    {
        $metadata = $this->runMetadata->readRunStartedMetadata($runId);
        $allowed = $metadata?->allowedToolsForChild();
        if (null === $allowed) {
            return null;
        }
        $mcpTools = $metadata->toolsScope?->mcp['tools'] ?? [];

        return array_values(array_intersect($allowed, \is_array($mcpTools) ? $mcpTools : []));
    }

    /**
     * The reach rule, enforced here whatever the client sent.
     *
     * @param list<string> $allowList
     *
     * @return array{int, string}|null
     */
    private function reach(string $group, string $name, array $allowList): ?array
    {
        // A tool the model calls itself, or one outside the run, is unknown here: the CLI
        // never points the model at another way of calling a tool.
        $definition = $this->registry->toolDefinition($name);
        if (null === $definition || !\in_array($name, $allowList, true) || \in_array($name, ToolSurfaceToolSetResolver::CLI_DIRECT_TOOLS, true)) {
            return self::usageError(\sprintf('Unknown tool "%s".', $name), 'mcp' === $group ? 'Find it with: hatfield mcp search <query>.' : 'List them with: hatfield tools.');
        }
        $isMcp = $definition->handler instanceof McpToolHandler;
        if ('mcp' === $group && !$isMcp) {
            return self::refused(\sprintf('Tool "%s" is not an MCP tool.', $name), \sprintf('Run it with: hatfield tools %s.', $name));
        }
        if ('tools' === $group && $isMcp) {
            return self::refused(\sprintf('Tool "%s" is an MCP tool.', $name), \sprintf('Run it with: hatfield mcp %s.', $name));
        }

        return null;
    }

    /**
     * The tool's argument schema, read as arrays for usage lines and flag typing. An MCP
     * catalog keeps nested JSON objects (`properties` among them) as objects; the tool
     * itself still gets its schema unchanged.
     *
     * @return array<string, mixed>|null
     */
    private function parameters(string $name): ?array
    {
        foreach ($this->toolbox->getTools() as $tool) {
            if ($tool->getName() === $name) {
                $parameters = $tool->getParameters();

                return null === $parameters ? null : json_decode(json_encode($parameters, \JSON_THROW_ON_ERROR), true, flags: \JSON_THROW_ON_ERROR);
            }
        }

        return null;
    }

    /**
     * @param array<string, string|true|list<string>> $flags
     * @param array<string, mixed>|null               $parameters
     *
     * @return array<string, mixed>
     *
     * @throws \InvalidArgumentException a usage error, with the message the CLI prints
     */
    private function typedFlags(array $flags, ?array $parameters): array
    {
        $properties = \is_array($parameters['properties'] ?? null) ? $parameters['properties'] : [];
        $typed = [];
        foreach ($flags as $flag => $raw) {
            if (!\array_key_exists($flag, $properties)) {
                throw new \InvalidArgumentException(\sprintf('Unknown flag --%s.', $flag));
            }
            if (\is_array($raw)) {
                throw new \InvalidArgumentException(\sprintf('Flag --%s is given more than once.', $flag));
            }
            $type = self::type($properties[$flag]);
            $typed[$flag] = match ($type) {
                'boolean' => true === $raw || \in_array($raw, ['true', '1'], true) ? true
                    : (\in_array($raw, ['false', '0'], true) ? false : throw new \InvalidArgumentException(\sprintf('Flag --%s takes true or false.', $flag))),
                'integer' => \is_string($raw) && 1 === preg_match('/^-?\d+$/D', $raw) ? (int) $raw : throw new \InvalidArgumentException(\sprintf('Flag --%s takes an integer.', $flag)),
                'number' => \is_string($raw) && is_numeric($raw) ? $raw + 0 : throw new \InvalidArgumentException(\sprintf('Flag --%s takes a number.', $flag)),
                'array', 'object' => self::jsonFlag($flag, $type, $raw),
                // Any JSON value: valid JSON is decoded, anything else stays the string given.
                null => \is_string($raw) ? self::anyJson($raw) : throw new \InvalidArgumentException(\sprintf('Flag --%s takes a value.', $flag)),
                default => \is_string($raw) ? $raw : throw new \InvalidArgumentException(\sprintf('Flag --%s takes a value.', $flag)),
            };
        }

        return $typed;
    }

    /** An untyped flag's value: valid JSON decoded, as PHP arrays; anything else the plain string, so `--value abc` is "abc". */
    private static function anyJson(string $raw): mixed
    {
        return json_validate($raw) ? json_decode($raw, true) : $raw;
    }

    /**
     * A list or object flag's JSON value, decoded as PHP arrays as a direct call's
     * arguments arrive. Only invalid JSON is a usage error here; a value of the wrong
     * type is left to the tool's own argument validation.
     *
     * @throws \InvalidArgumentException a usage error, with the decoder's own message
     */
    private static function jsonFlag(string $flag, string $type, string|true $raw): mixed
    {
        try {
            return json_decode(\is_string($raw) ? $raw : '', true, flags: \JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new \InvalidArgumentException(\sprintf('Flag --%s takes a JSON %s, e.g. --%s %s (%s).', $flag, $type, $flag, 'array' === $type ? '\'["a"]\'' : '\'{"key": "value"}\'', $exception->getMessage()), previous: $exception);
        }
    }

    /** A schema's enum as `a|b`, or null without one. */
    private static function enum(mixed $schema): ?string
    {
        return \is_array($schema) && \is_array($schema['enum'] ?? null)
            ? implode('|', array_map(static fn (mixed $value): string => \is_scalar($value) ? (string) $value : '…', $schema['enum']))
            : null;
    }

    private static function type(mixed $schema): ?string
    {
        $type = \is_array($schema) ? ($schema['type'] ?? null) : null;
        if (\is_array($type)) {
            $type = array_values(array_filter($type, static fn (mixed $entry): bool => 'null' !== $entry))[0] ?? null;
        }

        return \is_string($type) ? $type : null;
    }

    private static function firstSentence(string $text): string
    {
        $line = trim(explode("\n", $text, 2)[0]);

        return 1 === preg_match('/^.*?[.!?](?=\s|$)/u', $line, $match) ? $match[0] : $line;
    }

    private static function failure(\Throwable $error): string
    {
        $failure = ToolCallFailure::describe($error);

        return self::toon(['error' => $failure['error'], 'hint' => $failure['hint'], 'retryable' => $failure['retryable']]);
    }

    /** @return array{int, string} */
    private static function refused(string $error, ?string $hint = null): array
    {
        return [self::EXIT_REFUSED, self::toon(['error' => $error, 'hint' => $hint])];
    }

    /** @return array{int, string} */
    private static function usageError(string $error, ?string $hint = null): array
    {
        return [self::EXIT_USAGE, self::toon(['error' => $error, 'hint' => $hint])];
    }

    private static function toon(mixed $value): string
    {
        return Toon::encode($value)."\n";
    }
}
