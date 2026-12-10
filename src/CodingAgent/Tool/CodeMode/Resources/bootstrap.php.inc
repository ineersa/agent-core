<?php

declare(strict_types=1);

/**
 * Minimal code-mode script bootstrap.
 *
 * Boots the configured Messenger services in the session-owned PHP process.
 *
 * Side effects run only when this file is the CLI entrypoint. Accidental includes
 * (for example packaging/DI class scans) must stay inert.
 *
 * Stored as `.php.inc` so Symfony DI class discovery (`*.php`) never loads it.
 * The host materializes a real filesystem copy before spawning PHP CLI.
 */

if (!class_exists('ToolError', false)) {
    /** A failed tool call, with the hint and retry advice a direct call's failure carries. */
    final class ToolError extends RuntimeException
    {
        public function __construct(
            string $message,
            public readonly ?string $hint = null,
            public readonly bool $retryable = false,
        ) {
            parent::__construct($message);
        }
    }
}

/** @param array<string, mixed> $arguments */
function hatfield_code_mode_broker_call(string $operation, string $name, array $arguments): mixed
{
    global $broker, $requests, $invocationId, $replyPayloads;
    static $mutex;
    $mutex ??= new \Amp\Sync\LocalMutex();
    // The transport and reply queue are shared by all Fibers in this script.
    $lock = $mutex->acquire();
    try {
        $id = bin2hex(random_bytes(8));
        $requests->send(new \Symfony\Component\Messenger\Envelope(
            new \Ineersa\CodingAgent\Tool\CodeMode\DTO\CodeModeCallRequestDTO($invocationId, $id, $name, $arguments, $operation, $invocationId, getenv('HATFIELD_CODE_MODE_RUN')),
        ));
        while (true) {
            foreach ($broker->get() as $delivery) {
                $message = $delivery->getMessage();
                if (!$message instanceof \Ineersa\CodingAgent\Tool\CodeMode\DTO\CodeModeReplyDTO) {
                    $broker->ack($delivery);
                    continue;
                }
                $payload = $message->payload;
                if ('result' !== $payload->kind || $payload->runId !== getenv('HATFIELD_CODE_MODE_RUN') || 1 !== preg_match('/^code-mode-[a-f0-9]{64}$/D', $payload->toolCallId)) {
                    throw new RuntimeException('Invalid code-mode reply reference.');
                }
                $result = $message->callId === $id ? $replyPayloads->read($payload) : null;
                $broker->ack($delivery);
                $replyPayloads->deleteCall($payload->runId, $payload->toolCallId);
                if ($message->callId !== $id) {
                    continue;
                }
                if (!$result instanceof \Ineersa\AgentCore\Domain\Message\ToolCallResult || !\is_array($result->result)) {
                    throw new RuntimeException('Invalid code-mode reply payload.');
                }
                $reply = $result->result;
                if (true === ($reply['ok'] ?? false)) {
                    $value = $reply['result'] ?? null;
                    if ('describe_tool' === $operation && \is_array($value) && \is_string($value['outputSchema'] ?? null)) {
                        $schema = json_decode($value['outputSchema'], false, flags: JSON_THROW_ON_ERROR);
                        $fields = (array) $schema;
                        // Preserve ordinary schema indexing; retain the object when an array
                        // would encode as a list instead of the schema's JSON map.
                        $value['outputSchema'] = array_is_list($fields) ? $schema : $fields;
                    }

                    return $value;
                }
                throw new ToolError(
                    \is_string($reply['error'] ?? null) ? $reply['error'] : 'Code-mode call failed.',
                    \is_string($reply['hint'] ?? null) ? $reply['hint'] : null,
                    true === ($reply['retryable'] ?? null),
                );
            }
            $broker->wait(1000, new \Amp\NullCancellation());
        }
    } finally {
        $lock->release();
    }
}

/** @param array<string, mixed> $frame */
function hatfield_code_mode_terminal(array $frame): void
{
    global $invocationId, $runId, $payloads;
    $identity = \Ineersa\CodingAgent\Tool\CodeMode\CodeModeTerminalIdentity::forInvocation($runId, $invocationId);
    $id = $identity->toolCallId;
    $payloads->publishFirstResult(new \Ineersa\AgentCore\Domain\Message\ToolCallResult(
        $runId, 0, $id, 0, $id, $id, 0, $frame, true !== $frame['ok'],
    ), $identity);

}

/**
 * Body of every generated tool function: forwards the declared parameters by
 * name. A null argument means omitted, so the tool applies its own default.
 *
 * @param array<string, mixed> $arguments
 */
function hatfield_code_mode_function(string $name, array $arguments): mixed
{
    return hatfield_code_mode_broker_call('function', $name, array_filter($arguments, static fn (mixed $value): bool => null !== $value));
}

/**
 * Defines one function per declaration. Each loads on its own, so a taken name
 * or a broken declaration only loses that function, reported on stderr. A broken
 * declaration leaves a function of that name that throws the reason when called.
 * The function's name is the one its declaration gives; it forwards to the tool
 * name. A name PHP cannot declare, or one already taken, is skipped before any
 * file is written, since redefining a function is a fatal error.
 *
 * @param array<string, string> $declarations tool name => declaration without body
 */
function hatfield_code_mode_define_functions(array $declarations): void
{
    $index = 0;
    foreach ($declarations as $tool => $declaration) {
        $name = 1 === preg_match('/^\s*function\s+([A-Za-z_][A-Za-z0-9_]*)\s*\(/m', preg_replace('#/\*\*.*?\*/#s', '', $declaration) ?? '', $match) ? $match[1] : $tool;
        // Neither file may be written for a name PHP cannot parse: the stand-in would fail too.
        if (1 !== preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name)) {
            fwrite(\STDERR, \sprintf("Function %s() is not defined because its name is not a valid PHP function name.\n", $name));
            continue;
        }
        // Redefining a function is a fatal error no catch reaches, so a taken name is skipped first.
        if (\function_exists($name)) {
            fwrite(\STDERR, \sprintf("Function %s() is not defined because the name is already taken.\n", $name));
            continue;
        }
        $file = __DIR__.'/functions/'.$index++.'.php';
        if (!is_dir(\dirname($file))) {
            mkdir(\dirname($file));
        }
        // PHP silently drops arguments beyond the declared ones; refuse them before the call,
        // as mcp_tool() does. get_defined_vars() holds only the parameters at that point.
        file_put_contents($file, "<?php\ndeclare(strict_types=1);\n\n".$declaration."\n{\n"
            ."    if (\\func_num_args() > \\count(get_defined_vars())) {\n"
            ."        throw new \\ArgumentCountError(\\sprintf('%s() accepts at most %d arguments, %d given.', ".var_export($name, true).", \\count(get_defined_vars()), \\func_num_args()));\n"
            ."    }\n\n"
            ."    return hatfield_code_mode_function(".var_export($tool, true).", get_defined_vars());\n}\n");
        try {
            require $file;
        } catch (\Throwable $error) {
            $reason = \sprintf('Function %s() could not be defined: its declaration is invalid (%s).', $name, $error->getMessage());
            fwrite(\STDERR, $reason."\n");
            if (!\function_exists($name)) {
                $file = __DIR__.'/functions/'.$index++.'.php';
                file_put_contents($file, "<?php\ndeclare(strict_types=1);\n\nfunction ".$name."(mixed ...\$arguments): never\n{\n    throw new \\ToolError(".var_export($reason, true).");\n}\n");
                try {
                    require $file;
                } catch (\Throwable $fallbackError) {
                    // A name PHP cannot declare at all: the script runs without it, as the stderr line says.
                    fwrite(\STDERR, \sprintf("Function %s() is not defined: %s\n", $name, $fallbackError->getMessage()));
                }
            }
        }
    }
}

if (!\function_exists('notify_owner')) {
    /** @return array<string, mixed> Submission is not consumption or acknowledgement. */
    function notify_owner(string $message): array
    {
        // Refuse oversized and invalid UTF-8 payloads before dispatch.
        if (\strlen($message) > 8192 || 1 !== preg_match('//u', $message)) {
            return ['status' => 'refused', 'reason' => 'invalid_message'];
        }
        return hatfield_code_mode_broker_call('notice', 'notify_owner', ['message' => $message]);
    }
}

if (!\function_exists('searchTools')) {
    function searchTools(string $query, ?string $server = null, int $limit = 20): array
    {
        return hatfield_code_mode_broker_call('search_tools', 'searchTools', ['query' => $query, 'server' => $server, 'limit' => $limit]);
    }
}

if (!\function_exists('describeTool')) {
    function describeTool(string $name): array
    {
        return hatfield_code_mode_broker_call('describe_tool', 'describeTool', ['name' => $name]);
    }
}

if (!\function_exists('describeServer')) {
    function describeServer(string $server, int $limit = 20): array
    {
        return hatfield_code_mode_broker_call('describe_server', 'describeServer', ['server' => $server, 'limit' => $limit]);
    }
}

if (!\function_exists('mcp_tool')) {
    /**
     * Invoke a permitted MCP tool through the host bridge. MCP tools only.
     *
     * @param array<string, mixed> $arguments
     */
    function mcp_tool(string $name, array $arguments = []): mixed
    {
        if (\func_num_args() > 2) {
            throw new InvalidArgumentException('mcp_tool() accepts at most two arguments: mcp_tool(string $name, array $arguments = []).');
        }

        if ('' === trim($name)) {
            throw new InvalidArgumentException('Tool name must be a non-empty string.');
        }

        $unsupported = /* @unsupported-tools@ */ [];
        if (in_array($name, $unsupported, true)) {
            throw new RuntimeException(sprintf(
                'Tool "%s" is not supported inside code_mode. Call it directly, outside the script.',
                $name,
            ));
        }

        return hatfield_code_mode_broker_call('tool', $name, $arguments);
    }
}

if (!function_exists('toon_encode')) {
    /**
     * Encode a PHP value to TOON text.
     */
    function toon_encode(mixed $value): string
    {
        $value = \Ineersa\CodingAgent\Tool\CodeMode\CodeModeValueCodec::assertEncodable($value, 'toon_encode() input');

        return \HelgeSverre\Toon\Toon::encode($value);
    }
}

if (!function_exists('toon_decode')) {
    /**
     * Decode TOON text to a PHP value.
     *
     * Valid scalar text stays a scalar. Malformed structured TOON still follows
     * the HelgeSverre decoder contract.
     */
    function toon_decode(string $toon): mixed
    {
        return \HelgeSverre\Toon\Toon::decode($toon);
    }
}

$scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
$self = realpath(__FILE__);
$main = \is_string($scriptFilename) && '' !== $scriptFilename ? realpath($scriptFilename) : false;

// Both realpaths must resolve successfully. Failed realpath comparisons must not
// treat accidental includes as the CLI entrypoint (`false === false`).
if (false === $self || false === $main || $self !== $main) {
    return;
}

$scriptPath = getenv('HATFIELD_CODE_MODE_SCRIPT');

if (!\is_string($scriptPath) || '' === $scriptPath) {
    fwrite(\STDERR, "HATFIELD_CODE_MODE_SCRIPT is required.\n");
    exit(2);
}

$memoryLimit = getenv('HATFIELD_CODE_MODE_MEMORY_LIMIT');
if (is_string($memoryLimit) && '' !== $memoryLimit) {
    ini_set('memory_limit', $memoryLimit);
}

// Host starts the child with display_errors=0. Keep that so warnings go to
// stderr once without an stdout mirror. Errors still report through STDERR.
ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
ini_set('html_errors', '0');
ini_set('log_errors', '1');
// Empty error_log sends logged warnings/errors to STDERR for the host drain.
ini_set('error_log', '');
error_reporting(E_ALL);

require __DIR__.'/runtime/autoload.php';
$invocationId = getenv('HATFIELD_CODE_MODE_INVOCATION');
$runId = getenv('HATFIELD_CODE_MODE_RUN');
$batchDir = getenv('HATFIELD_CODE_MODE_BATCH_DIR');
$normalizer = new \Symfony\Component\Serializer\Normalizer\ObjectNormalizer(
    nameConverter: new \Symfony\Component\Serializer\NameConverter\CamelCaseToSnakeCaseNameConverter(),
    propertyTypeExtractor: new \Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor(),
);
$codec = new \Symfony\Component\Serializer\Serializer([$normalizer], [new \Symfony\Component\Serializer\Encoder\JsonEncoder()]);
$serializer = new \Symfony\Component\Messenger\Transport\Serialization\Serializer($codec);
$factory = new \Ineersa\SqliteQueue\Messenger\TransportFactory();
$endpoint = ['endpoint' => getenv('HATFIELD_SQLITE_QUEUE_ENDPOINT')];
$requests = $factory->createTransport('sqlite-queue://code_mode_requests', $endpoint, $serializer);
$broker = $factory->createTransport('sqlite-queue://code_mode_reply.'.$invocationId, $endpoint, $serializer);
$paths = new class($runId, $batchDir) implements \Ineersa\CodingAgent\Session\ToolBatchRunStoragePathsInterface {
    public function __construct(private string $runId, private string $path) {}

    public function resolveToolBatchesDirectory(string $runId): string
    {
        if ($runId !== $this->runId) {
            throw new RuntimeException('Unexpected code-mode payload run.');
        }

        return $this->path;
    }

    public function withStorage(string $runId, callable $write): mixed
    {
        $this->resolveToolBatchesDirectory($runId);

        return $write();
    }
};
$payloads = new \Ineersa\CodingAgent\Session\SessionToolPayloadStore(
    $paths, $codec, \Symfony\Component\Validator\Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator(),
    new \Symfony\Component\Filesystem\Filesystem(),
);
$replyPayloads = $payloads->forWorkspaceReplies($runId, __DIR__);
$admission = hatfield_code_mode_broker_call('admit', 'admit', []);
hatfield_code_mode_define_functions(\is_array($admission['functions'] ?? null) ? $admission['functions'] : []);

register_shutdown_function(static function (): void {
    $error = error_get_last();
    if (null === $error) {
        return;
    }

    $fatalTypes = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR];
    if (!\in_array($error['type'], $fatalTypes, true)) {
        return;
    }

    $message = (string) ($error['message'] ?? 'Fatal error');
    if ('' !== $message) {
        fwrite(\STDERR, $message."\n");
    }
});

try {
    $result = (static function () use ($scriptPath): mixed {
        return include $scriptPath;
    })();

    $result = \Ineersa\CodingAgent\Tool\CodeMode\CodeModeValueCodec::scriptResult($result);
    $frame = ['ok' => true, 'result' => $result];
} catch (Throwable $exception) {
    $message = $exception->getMessage();
    // Name only the script line that raised or called into the failure; host files
    // (bootstrap, generated functions, vendor code) are not the model's to read.
    $line = $exception->getFile() === $scriptPath ? $exception->getLine() : 0;
    foreach (0 === $line ? $exception->getTrace() : [] as $frame) {
        if (($frame['file'] ?? null) === $scriptPath && ($frame['line'] ?? 0) > 0) {
            $line = $frame['line'];
            break;
        }
    }
    if ($line > 0) {
        $message .= ' in '.\Ineersa\CodingAgent\Tool\CodeMode\CodeModeDiagnostics::scriptLocation($line);
    }
    if (!mb_check_encoding($message, 'UTF-8') || $exception->getMessage() === \Ineersa\CodingAgent\Tool\CodeMode\CodeModeValueCodec::MALFORMED_MESSAGE) {
        $message = \Ineersa\CodingAgent\Tool\CodeMode\CodeModeValueCodec::MALFORMED_MESSAGE;
    } elseif ($exception instanceof ToolError) {
        // Rendered as a direct call's failure is.
        $message = \Ineersa\AgentCore\Domain\Tool\ToolResultText::failure($message, $exception->hint, $exception->retryable);
    } elseif ($exception instanceof ParseError) {
        // Beside the parser's own message: the usual slips are other languages' syntax.
        $message = \Ineersa\AgentCore\Domain\Tool\ToolResultText::failure($message, "code_mode runs PHP: join strings with `.`; heredoc is `<<<'TAG'`.", false);
    }
    $frame = ['ok' => false, 'error' => $message];
}

// Register after the script so its shutdown callbacks run under supervision
// and finish writing their diagnostics before a worker can complete the call.
register_shutdown_function(static function () use ($frame): void {
    try {
        hatfield_code_mode_terminal($frame);
    } catch (Throwable $error) {
        fwrite(STDERR, "Code-mode failed to retain its terminal report: ".$error->getMessage()."\n");
    }
});
exit($frame['ok'] ? 0 : 1);
