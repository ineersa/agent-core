<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tool\Cli;

use Amp\NullCancellation;
use HelgeSverre\Toon\Toon;
use Ineersa\CodingAgent\Runtime\Process\RuntimeProcessConfig;
use Ineersa\CodingAgent\Tool\Cli\DTO\CliToolCallDTO;
use Ineersa\CodingAgent\Tool\Cli\DTO\CliToolCallReplyDTO;
use Ineersa\CodingAgent\Tool\ToolFilterRuntimeConfig;
use Ineersa\CodingAgent\Tool\ToolSurfaceModeEnum;
use Ineersa\SqliteQueue\Messenger\TransportFactory;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;

/**
 * The client behind the `mcp` and `tools` commands a bash tool call runs through
 * its per-session `hatfield` shim. It parses flags, sends one CliToolCallDTO over
 * the session broker on the existing `tool` transport and prints the host's reply.
 * The host checks the owner, applies the reach rule and types flags from the
 * tool's schema.
 *
 * Exit codes: 0 the tool returned, 1 the call failed, 2 usage, 3 refused. A
 * call prints the tool's data as JSON, or its text unchanged; the short help is
 * plain lines; everything else it prints is TOON, and only exit 0 writes to stdout.
 */
final readonly class HatfieldCliClient
{
    public const string ENV_RUN = 'HATFIELD_CLI_RUN';

    public const string ENV_OWNER = 'HATFIELD_CLI_OWNER';

    public const string ENV_SHIM = 'HATFIELD_CLI';

    /**
     * The instructions of the system prompt's CLI section on the `cli` surface: the same text for every run there.
     *
     * @var list<string>
     */
    public const array PROMPT_GUIDELINES = [
        '`hatfield` in bash runs the tools listed below and MCP tools: `hatfield tools` lists the tools, `hatfield tools <tool> --help` shows a tool\'s arguments, `hatfield tools <tool> --<arg> <value> …` calls it.',
        'MCP tools: `hatfield mcp servers` lists the servers with their state, `hatfield mcp search <query>` and `hatfield mcp describe <server>[/<tool>]` find tools; `hatfield mcp <tool> --<arg> <value> …` calls one.',
        'A list or object argument is JSON on its own flag: `--labels \'["ui"]\' --fields \'{"priority": "high"}\'`; the usage line shows its shape.',
        'For one long or multiline argument, use `--<arg>:stdin` with a file or quoted heredoc, e.g. `--body:stdin < issue.md` (UTF-8, up to 256 KiB).',
        'A call prints its result as JSON when the tool returns data, so you can pipe it to `jq`: `hatfield mcp list_issues --state open | jq \'.[].title\'`; errors go to stderr with a nonzero exit.',
        'hatfield exit codes: 0 the tool\'s output; 1 the call failed (error, hint, retryable); 2 usage, fix the command; 3 refused, such as a hook stopping the call.',
    ];

    /** The short help of both commands, plain lines; `--` keeps a tool's own flags away from Symfony Console. */
    public const string HELP = <<<'TEXT'
        hatfield mcp servers                     MCP servers in scope, with their state
        hatfield mcp search <query> [--server <name>] [--limit <n>]
        hatfield mcp describe <server>[/<tool>]  a server's tools, or one tool's arguments
        hatfield mcp <tool> --<arg> <value> …    call an MCP tool
        hatfield tools                           the other tools you can run here
        hatfield tools <tool> --help             a tool's arguments
        hatfield tools <tool> --<arg> <value> …  call a tool
        Lists and objects take JSON on their own flag: --labels '["ui"]' --fields '{"priority": "high"}'.
        One argument can read stdin: --body:stdin < issue.md or --body:stdin <<'EOF' (nonempty UTF-8, up to 256 KiB).
        Exit 0: the tool's output, JSON data or its text. On stderr: 1 the call failed, 2 usage, 3 refused.
        In a session's bash, hatfield passes a tool's flags through. Run by hand, put -- before them: hatfield tools -- bg_status --action list.
        TEXT;

    // Leave headroom for the other flags and Messenger envelope in the session broker.
    private const int STDIN_LIMIT = 262_144;
    private const string STDIN_SUFFIX = ':stdin';

    public function __construct(
        private TransportFactory $transports,
        #[Autowire(service: 'messenger.transport.native_php_serializer')] private SerializerInterface $serializer,
        private ToolFilterRuntimeConfig $toolFilters,
        private RuntimeProcessConfig $runtime,
        private LoggerInterface $logger,
        #[Autowire('%env(HATFIELD_SQLITE_QUEUE_ENDPOINT)%')] private string $endpoint,
    ) {
    }

    /**
     * Runs `hatfield mcp …` or `hatfield tools …`: the group, then the tokens after it.
     *
     * @param 'mcp'|'tools' $group
     * @param list<string>  $tokens
     */
    public function run(OutputInterface $output, string $group, array $tokens): int
    {
        $first = $tokens[0] ?? null;
        if (null === $first || 'servers' === $first && 'mcp' === $group || \in_array($first, ['--help', '-h', 'help'], true)) {
            if (null !== $first && 'servers' !== $first) {
                return $this->print($output, 0, self::HELP."\n");
            }

            return $this->send($output, $group, 'mcp' === $group ? 'servers' : 'list');
        }
        if ('mcp' === $group && \in_array($first, ['search', 'describe'], true)) {
            array_shift($tokens);
            $subject = [];
            while ([] !== $tokens && !str_starts_with($tokens[0], '--')) {
                $subject[] = array_shift($tokens);
            }
            [$flags, $error] = self::parseFlags($tokens);
            if (null !== $error || ('describe' === $first && 1 !== \count($subject))) {
                return $this->print($output, 2, self::toon(['error' => $error ?? 'Invalid arguments.', 'hint' => \sprintf('See: hatfield %s --help', $group)]));
            }

            return $this->send($output, $group, $first, implode(' ', $subject), flags: $flags);
        }
        $name = (string) array_shift($tokens);
        if (str_starts_with($name, '-')) {
            return $this->print($output, 2, self::toon(['error' => \sprintf('Expected a tool name, got "%s".', $name), 'hint' => \sprintf('See: hatfield %s --help', $group)]));
        }
        [$flags, $error] = self::parseFlags($tokens);
        if (null !== $error) {
            return $this->print($output, 2, self::toon(['error' => $error, 'hint' => \sprintf('See: hatfield %s %s --help', $group, $name)]));
        }
        if (\array_key_exists('help', $flags)) {
            return $this->send($output, $group, 'describe', $name);
        }

        return $this->send($output, $group, 'call', $name, $flags);
    }

    /**
     * Variables a top-level bash call of a model turn gets on the `cli` surface:
     * its owner identity, the session broker endpoint, and the `hatfield` shim
     * first on PATH. The shim runs this installation's own launch command; it
     * lives in the launch's private broker directory. All of them are
     * session-internal, so a nested Hatfield session drops them.
     *
     * @return array<string, string>
     */
    public function ownerEnvironment(string $runId, string $invocationKey): array
    {
        if (ToolSurfaceModeEnum::Cli !== $this->toolFilters->surface || '' === $this->endpoint) {
            return [];
        }
        $bin = \dirname($this->endpoint).'/bin';
        $shim = $bin.'/hatfield';
        try {
            if (!is_file($shim)) {
                if (!is_dir($bin) && !@mkdir($bin, 0700) && !is_dir($bin)) {
                    throw new \RuntimeException(\sprintf('Cannot create "%s".', $bin));
                }
                // `hatfield` in a session is always the session's own build. `mcp` and `tools` run in
                // the session's project without ANSI codes, with "--" after the command name: Symfony
                // Console answers --help/-h itself before any command runs, takes its own options
                // (--version, -q, -v, -n, --env, --no-debug, --profile, --ansi) anywhere in argv, and
                // rejects undeclared options, so a tool's own flags must follow "--". Anything else,
                // bare `hatfield`, --help and list included, runs the app unchanged.
                // Neither sets APP_ENV/APP_DEBUG: a PHAR launch boots its own kernel only.
                $launch = implode(' ', array_map(escapeshellarg(...), $this->runtime->executableCommand()));
                $script = "#!/bin/sh\ncase \"\$1\" in\n  mcp|tools) group=\$1; shift; exec ".$launch.' --no-ansi '.escapeshellarg('--cwd='.$this->runtime->runtimeCwd())." \"\$group\" -- \"\$@\" ;;\nesac\nexec ".$launch." \"\$@\"\n";
                $temporary = $shim.'.'.bin2hex(random_bytes(4));
                if (false === @file_put_contents($temporary, $script) || !@chmod($temporary, 0700) || !@rename($temporary, $shim)) {
                    @unlink($temporary);
                    throw new \RuntimeException(\sprintf('Cannot write "%s".', $shim));
                }
            }
        } catch (\RuntimeException $exception) {
            // Intentional degradation: the bash call still runs, without the CLI.
            $this->logger->warning('cli_tool_call.shim_unavailable', [
                'component' => 'tool.cli', 'event_type' => 'cli_tool_call.shim_unavailable',
                'run_id' => $runId, 'session_id' => $runId, 'exception' => $exception,
            ]);

            return [];
        }
        $environment = [
            self::ENV_RUN => $runId,
            self::ENV_OWNER => $invocationKey,
            self::ENV_SHIM => $shim,
            'HATFIELD_SQLITE_QUEUE_ENDPOINT' => $this->endpoint,
        ];
        $path = getenv('PATH');
        // Without a PATH the shell searches its default one; a PATH of only the shim's
        // directory would hide every other command, the bash wrapper's own included.
        // `$HATFIELD_CLI` still names the shim.
        if (false !== $path && '' !== $path) {
            $environment['PATH'] = $bin.':'.$path;
        }

        return $environment;
    }

    /**
     * @param array<string, string|true|list<string>> $flags
     */
    private function send(OutputInterface $output, string $group, string $operation, string $name = '', array $flags = []): int
    {
        $runId = getenv(self::ENV_RUN);
        $owner = getenv(self::ENV_OWNER);
        if (!\is_string($runId) || '' === $runId || !\is_string($owner) || '' === $owner || '' === $this->endpoint) {
            return $this->print($output, 3, self::toon(['error' => 'No bash call owns this command: hatfield runs inside a bash tool call of a Hatfield session.', 'hint' => null]));
        }
        // Resolve stdin only for an owned call, never for help or discovery. Keep
        // the value out of argv and let the host type it like any other flag.
        if ('call' === $operation) {
            [$flags, $error] = self::readStdinFlag($flags);
            if (null !== $error) {
                return $this->print($output, 2, self::toon(['error' => $error, 'hint' => \sprintf('See: hatfield %s --help', $group)]));
            }
        }
        $id = bin2hex(random_bytes(16));
        $replies = $this->transports->createTransport('sqlite-queue://'.CliToolCallHandler::REPLY_QUEUE_PREFIX.$id, ['endpoint' => $this->endpoint], $this->serializer);
        $requests = $this->transports->createTransport('sqlite-queue://tool', ['endpoint' => $this->endpoint], $this->serializer);
        try {
            $requests->send(new Envelope(new CliToolCallDTO($id, $runId, $owner, $group, $operation, $name, $flags)));
            // The host always replies; bash's timeout or the session's end stops a wait that outlives it.
            while (true) {
                foreach ($replies->get() as $delivery) {
                    $replies->ack($delivery);
                    $reply = $delivery->getMessage();
                    if ($reply instanceof CliToolCallReplyDTO && $reply->requestId === $id) {
                        return $this->print($output, $reply->exitCode, $reply->output);
                    }
                }
                $replies->wait(1000, new NullCancellation());
            }
        } finally {
            $requests->close();
            $replies->close();
        }
    }

    /**
     * --name value, --name=value, or --name alone (true). The host types each value
     * from the tool's schema; a list or object is JSON on its own flag. There are no
     * positional arguments.
     *
     * @param list<string> $tokens
     *
     * @return array{array<string, string|true|list<string>>, ?string}
     */
    private static function parseFlags(array $tokens): array
    {
        $flags = [];
        while ([] !== $tokens) {
            $token = array_shift($tokens);
            if (!str_starts_with($token, '--') || '--' === $token) {
                return [[], \sprintf('Unexpected argument "%s": pass every argument as --name value.', $token)];
            }
            [$flag, $value] = str_contains($token, '=') ? explode('=', substr($token, 2), 2) : [substr($token, 2), null];
            if (null === $value && [] !== $tokens && !str_starts_with($tokens[0], '--')) {
                $value = array_shift($tokens);
            }
            $value ??= true;
            // Kept as a list so the host refuses a repeated flag.
            if (\array_key_exists($flag, $flags)) {
                $previous = $flags[$flag];
                $flags[$flag] = [...(\is_array($previous) ? $previous : [(string) $previous]), (string) $value];
                continue;
            }
            $flags[$flag] = $value;
        }

        return [$flags, null];
    }

    /**
     * @param array<string, string|true|list<string>> $flags
     *
     * @return array{array<string, string|true|list<string>>, ?string}
     */
    private static function readStdinFlag(array $flags): array
    {
        $name = null;
        foreach ($flags as $flag => $value) {
            if (!str_ends_with((string) $flag, self::STDIN_SUFFIX)) {
                continue;
            }
            if (null !== $name) {
                return [[], 'Only one flag can read stdin.'];
            }
            $name = substr($flag, 0, -\strlen(self::STDIN_SUFFIX));
            if ('' === $name) {
                return [[], 'Missing argument name before :stdin.'];
            }
            if (\is_array($value) || \array_key_exists($name, $flags)) {
                return [[], \sprintf('Flag --%s is given more than once.', $name)];
            }
            if (true !== $value) {
                return [[], 'Use --<arg>:stdin without a value.'];
            }
            unset($flags[$flag]);
        }
        if (null === $name) {
            return [$flags, null];
        }
        if (stream_isatty(\STDIN)) {
            return [[], 'Redirect stdin from a file, pipe or heredoc.'];
        }
        $input = stream_get_contents(\STDIN, self::STDIN_LIMIT + 1);
        if (false === $input) {
            return [[], 'Failed to read stdin.'];
        }
        if ('' === $input) {
            return [[], 'Stdin is empty. Redirect a file, pipe or heredoc.'];
        }
        if (\strlen($input) > self::STDIN_LIMIT) {
            return [[], \sprintf('Stdin exceeds %d bytes.', self::STDIN_LIMIT)];
        }
        if (!feof(\STDIN)) {
            return [[], 'Failed to read stdin to completion.'];
        }
        if (!mb_check_encoding($input, 'UTF-8')) {
            return [[], 'Stdin must be valid UTF-8.'];
        }
        $flags[$name] = $input;

        return [$flags, null];
    }

    /** Only a success writes to stdout, so `| jq` never reads an error; the bash wrapper merges stderr for the model. */
    private function print(OutputInterface $output, int $exitCode, string $text): int
    {
        (0 !== $exitCode && $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output)->write($text, false, OutputInterface::OUTPUT_RAW);

        return $exitCode;
    }

    private static function toon(mixed $value): string
    {
        return Toon::encode($value)."\n";
    }
}
