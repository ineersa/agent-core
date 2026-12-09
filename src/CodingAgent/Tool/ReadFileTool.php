<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tool;

use Ineersa\AgentCore\Application\Tool\StackToolExecutionContextAccessor;
use Ineersa\AgentCore\Contract\Tool\Exception\MalformedToolResultException;
use Ineersa\AgentCore\Contract\Tool\ToolCallException;
use Ineersa\AgentCore\Contract\Tool\ToolPayloadStoreInterface;
use Ineersa\AgentCore\Domain\Tool\ToolExecutionMode;
use Ineersa\CodingAgent\Tool\Arguments\ReadFileArgumentsDTO;
use Ineersa\CodingAgent\Tool\CodeMode\CodeModeReplyTransportFactory;
use Ineersa\Hatfield\ExtensionApi\Path\PathResolver;
use Symfony\AI\Agent\Toolbox\Attribute\MapToolArguments;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;

/**
 * Read a text file as plain UTF-8 content.
 *
 * Implements both HatfieldToolProviderInterface for automatic registration
 * as a permanent tool and the Symfony AI native tool contract (typed DTO arguments).
 * The provider schema is generated natively from ReadFileArgumentsDTO.
 *
 * Target preconditions (safety blocks, existence, readability, MIME/binary/
 * UTF-8/extension inspection, offset-past-EOF) are enforced before execution
 * by the {@see ReadFileTarget} class-level DTO constraint via
 * ValidateToolCallArgumentsListener. The handler also validates every selected
 * byte before artifact publication, beyond the target validator's sample.
 * It resolves, reads, slices, and appends the continuation hint. An open/read
 * failure is an operational/race error, not a validation result.
 *
 * Features:
 * - Output is plain file text (no line-number prefix).
 * - Offset and limit are 1-indexed (DTO-validated).
 * - Output passes through OutputCap for character capping and byte-safe capture.
 * - Model-facing reads use a default 2000-line window.
 * - Continuation hint appended when truncation occurs.
 * - Cancellation checkpoints wrap the read path.
 * - Unselected prefix/suffix lines are skipped in bounded chunks so a small
 *   selected range does not retain the rest of the file.
 */
final class ReadFileTool implements HatfieldToolProviderInterface
{
    public const string NAME = 'read';

    public const string DESCRIPTION = 'Read a text file and return plain content. Supports offset (starting line) and limit (max lines) for reading specific sections. Binary files, image files, PDFs, and device paths are rejected.';

    /** Default maximum lines for an unrestricted read. */
    private const int DEFAULT_LINE_LIMIT = 2000;

    /** Max bytes retained from any selected or unselected line at once. */
    private const int READ_CHUNK_BYTES = 8192;

    public function __construct(
        private readonly ToolRuntime $toolRuntime,
        private readonly OutputCap $outputCap,
        private readonly StackToolExecutionContextAccessor $contextAccessor,
        #[AutowireServiceClosure(ToolPayloadStoreInterface::class)] private readonly \Closure $payloads,
    ) {
    }

    /**
     * Execute the read tool.
     *
     * Target validation (blocked paths, existence, readability, MIME/binary/
     * UTF-8/extension, offset-past-EOF) is enforced by the ReadFileTarget
     * DTO constraint before this handler runs; failures surface as
     * deterministic fault-tolerant results.
     *
     * @return string|array{output_cap: array{saved_path: string, byte_count: int}} Plain content or a bounded artifact envelope
     *
     * @throws ToolCallException on operational file read failures
     * @throws \RuntimeException on cancellation or timeout (runtime concerns)
     */
    public function __invoke(
        #[MapToolArguments]
        ReadFileArgumentsDTO $arguments,
    ): string|array {
        return $this->toolRuntime->run(function () use ($arguments): string|array {
            $path = $arguments->path;
            $offset = $arguments->offset;
            $limit = $arguments->limit;

            // Resolve the path to an absolute, normalized form
            $resolvedPath = PathResolver::resolve($path);

            // Pre-execution target validation moved to the ReadFileTarget
            // DTO constraint (ValidateToolCallArgumentsListener).
            $context = $this->contextAccessor->current();

            $programmatic = $context?->programmaticOutput() ?? false;
            $chunks = $this->validatedChunks($this->readSelectedContent($resolvedPath, $offset, $limit, $programmatic));
            if ($programmatic) {
                $result = '';
                $bytes = \strlen(CodeModeReplyTransportFactory::encode(['ok' => true, 'result' => '']));
                foreach ($chunks as $chunk) {
                    // Validated chunks end at UTF-8 boundaries; JSON string
                    // payload lengths are additive after removing each pair of quotes.
                    $bytes += CodeModeReplyTransportFactory::stringPayloadBytes($chunk);
                    if ($bytes > CodeModeReplyTransportFactory::MAX_REPLY_BYTES) {
                        throw new ToolCallException('Code-mode read result exceeds 8388608 bytes; use offset and limit or read a smaller file.', retryable: false);
                    }
                    $result .= $chunk;
                }

                return $result;
            }

            return $this->outputCap->capture(
                $chunks,
                $context?->runId(),
                $context?->retainOutput() ? fn (callable $write): string => ($this->payloads)()->saveAttachment($context->runId(), $context->attachmentOwnerToolCallId(), $write) : null,
            );
        });
    }

    /**
     * Return the tool definition for automatic provider registration.
     */
    public function definition(): ToolDefinitionDTO
    {
        return new ToolDefinitionDTO(
            name: self::NAME,
            description: self::DESCRIPTION,
            handler: $this,
            executionMode: ToolExecutionMode::Parallel,
            runtimeDefinition: <<<'PHP'
                /**
                 * Read a text file, or part of it, as plain content.
                 *
                 * $offset is the first line (1-based) and $limit the number of lines; without $limit, every
                 * line from $offset to the end. Each selected line ends with "\n" (a CRLF ending becomes
                 * "\n"); there is no continuation marker and nothing is saved to a file. The call throws
                 * when the result exceeds 8 MiB; $offset and $limit read a large file in parts.
                 * Binary files, images (the direct view_image tool shows those), PDFs, device paths and
                 * /proc/<pid>/fd paths are rejected (the call throws).
                 *
                 * @return string The file content.
                 */
                function read(string $path, ?int $offset = null, ?int $limit = null)
                PHP,
            promptLine: 'read path [offset=N] [limit=N] — read all or part of a text file as plain content; use view_image for images',
            promptGuidelines: [
                'Use offset and limit together for follow-up reads after large or capped output — avoid reading huge files wholesale.',
                'Binary files, image files, and PDFs are rejected — use view_image for images.',
                'Output may be capped by character limit and saved to a temporary file. Use read with offset and limit to inspect saved output in smaller chunks.',
                'Device paths (/dev/*) and /proc/*/fd/* paths are rejected for safety.',
            ],
        );
    }

    /**
     * The artifact envelope hides its bytes from executor text validation.
     * Validate before capture can publish it, retaining at most three bytes
     * across chunk boundaries so split UTF-8 characters remain valid.
     *
     * @param iterable<string> $chunks
     *
     * @return \Generator<string>
     */
    private function validatedChunks(iterable $chunks): \Generator
    {
        $pending = '';
        foreach ($chunks as $chunk) {
            $text = $pending.$chunk;
            $pending = '';
            if (preg_match('/[\xC2-\xF4][\x80-\xBF]{0,2}$/D', $text, $match)) {
                $pending = $match[0];
                $text = substr($text, 0, -\strlen($pending));
            }
            if (!mb_check_encoding($text, 'UTF-8')) {
                throw new MalformedToolResultException();
            }
            yield $text;
        }
        if (!mb_check_encoding($pending, 'UTF-8')) {
            throw new MalformedToolResultException();
        }
        yield $pending;
    }

    /**
     * Stream only the requested line range and count the remainder.
     *
     * Unselected lines are discarded with bounded fgets chunks so their bodies
     * are not retained. Selected lines keep file(..., FILE_IGNORE_NEW_LINES)
     * semantics, including multiple CR bytes before LF and a final CR without LF.
     *
     * @return \Generator<string>
     */
    private function readSelectedContent(string $resolvedPath, ?int $offset, ?int $limit, bool $programmatic): \Generator
    {
        $handle = @fopen($resolvedPath, 'rb');
        if (false === $handle) {
            throw new ToolCallException(\sprintf('Failed to read file "%s".', $resolvedPath), retryable: true, hint: 'Check file permissions and disk health.');
        }

        try {
            $start = null !== $offset ? max(0, $offset - 1) : 0;
            $effectiveLimit = $limit ?? ($programmatic ? \PHP_INT_MAX : self::DEFAULT_LINE_LIMIT);
            $bytesUntilCheckpoint = 0;

            for ($skipped = 0; $skipped < $start; ++$skipped) {
                if (!$this->advancePastLine($handle, $resolvedPath, $bytesUntilCheckpoint)) {
                    return;
                }
            }

            $selected = 0;
            while ($selected < $effectiveLimit && !feof($handle)) {
                $consumed = false;
                $pending = '';
                while (false !== ($chunk = $this->readChunk($handle, $resolvedPath, $bytesUntilCheckpoint))) {
                    $consumed = true;
                    $lineEnded = str_ends_with($chunk, "\n");
                    $chunk = $pending.$chunk;
                    $pending = '';
                    if ($lineEnded) {
                        yield $this->stripFileIgnoreNewlines($chunk);
                        break;
                    }
                    // A CR at a chunk boundary might belong to the next LF.
                    // Retain just that byte, never an entire line or grapheme.
                    if (str_ends_with($chunk, "\r")) {
                        $pending = "\r";
                        $chunk = substr($chunk, 0, -1);
                    }
                    yield $chunk;
                }
                if (!$consumed) {
                    break;
                }
                yield $pending."\n";
                ++$selected;
            }

            if ($programmatic) {
                return;
            }

            $totalLines = $start + $selected;
            while ($this->advancePastLine($handle, $resolvedPath, $bytesUntilCheckpoint)) {
                ++$totalLines;
            }

            if ($selected > 0 && $totalLines > $start + $selected) {
                yield \sprintf("\n--- %d more lines (use read with offset=%d limit=200 to continue) ---\n", $totalLines - $start - $selected, $start + $selected + 1);
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * Discard one logical line without retaining its body.
     *
     * Uses length-limited fgets so a giant unselected line is released in
     * bounded chunks without seek-back rereads.
     *
     * @param resource $handle
     */
    private function advancePastLine($handle, string $resolvedPath, int &$bytesUntilCheckpoint): bool
    {
        $consumed = false;

        while (true) {
            $chunk = $this->readChunk($handle, $resolvedPath, $bytesUntilCheckpoint);
            if (false === $chunk) {
                return $consumed;
            }

            $consumed = true;
            if (str_ends_with($chunk, "\n") || feof($handle)) {
                return true;
            }
        }
    }

    /**
     * Match PHP file(..., FILE_IGNORE_NEW_LINES): strip a trailing LF and the
     * single CR immediately before it. Other CR bytes stay in the line body.
     */
    private function stripFileIgnoreNewlines(string $line): string
    {
        if (!str_ends_with($line, "\n")) {
            return $line;
        }

        $line = substr($line, 0, -1);
        if (str_ends_with($line, "\r")) {
            $line = substr($line, 0, -1);
        }

        return $line;
    }

    /** @param resource $handle */
    private function readChunk($handle, string $resolvedPath, int &$bytesUntilCheckpoint): string|false
    {
        // Cancellation polls can cross the database-helper IPC boundary. Bound
        // their frequency by bytes, not short logical lines, including skipped
        // suffix lines. The outer runtime also checks before and after the read.
        if (0 === $bytesUntilCheckpoint) {
            $bytesUntilCheckpoint = self::READ_CHUNK_BYTES;
            $chunk = $this->toolRuntime->run(static fn () => fgets($handle, self::READ_CHUNK_BYTES + 1));
        } else {
            $chunk = fgets($handle, $bytesUntilCheckpoint + 1);
        }
        if (false !== $chunk) {
            $bytesUntilCheckpoint -= \strlen($chunk);
        }
        if (false === $chunk && !feof($handle)) {
            throw new ToolCallException(\sprintf('Failed to read file "%s".', $resolvedPath), retryable: true, hint: 'Check file permissions and disk health.');
        }

        return $chunk;
    }
}
