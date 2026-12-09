<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tool;

use Ineersa\AgentCore\Application\Tool\StackToolExecutionContextAccessor;
use Ineersa\AgentCore\Contract\Tool\ToolCallException;
use Ineersa\AgentCore\Domain\Tool\ToolExecutionMode;
use Ineersa\AgentCore\Domain\Tool\ToolResult;
use Ineersa\CodingAgent\Tool\Arguments\ReplaceArgumentsDTO;
use Ineersa\CodingAgent\Tool\Edit\PatchApplier;
use Ineersa\Hatfield\ExtensionApi\Path\PathResolver;
use Symfony\AI\Agent\Toolbox\Attribute\MapToolArguments;

/**
 * Exact-text replacement for code mode scripts, registered twice: `replace`
 * (exactly one occurrence) and `replace_all` (every occurrence).
 *
 * Script-only: absent from provider tool schemas, reachable through the nested
 * toolbox, so hooks and approvals apply as for any tool call. The file is
 * rewritten under the same inode lock as the edit tool and left untouched on
 * any failure.
 */
final class ReplaceTool implements HatfieldToolProviderInterface
{
    public const string NAME = 'replace';

    public const string ALL_NAME = 'replace_all';

    public function __construct(
        private readonly ToolRuntime $toolRuntime,
        private readonly PatchApplier $applier,
        private readonly StackToolExecutionContextAccessor $contextAccessor,
        private readonly bool $all = false,
    ) {
    }

    public function __invoke(
        #[MapToolArguments]
        ReplaceArgumentsDTO $arguments,
    ): ToolResult {
        return $this->toolRuntime->run(function () use ($arguments): ToolResult {
            $targetPath = PathResolver::resolve($arguments->path);
            $offsets = [];
            $result = $this->applier->mutate($targetPath, function (string $content) use ($arguments, $targetPath, &$offsets): string {
                // replace() needs a unique match, so overlapping starts count; replace_all()
                // reports the non-overlapping occurrences str_replace() replaces.
                $step = $this->all ? \strlen($arguments->old) : 1;
                for ($at = strpos($content, $arguments->old); false !== $at; $at = strpos($content, $arguments->old, $at + $step)) {
                    $offsets[] = $at;
                }
                if ([] === $offsets) {
                    throw new ToolCallException(\sprintf('The text to replace was not found in "%s"; the file is unchanged. Matching is exact, including whitespace and line endings.', $targetPath), retryable: false);
                }
                if (!$this->all && \count($offsets) > 1) {
                    throw new ToolCallException(\sprintf('The text to replace was found %d times in "%s" (lines %s); the file is unchanged. Include more surrounding text to make it unique, or use replace_all().', \count($offsets), $targetPath, implode(', ', self::lines($content, $offsets))), retryable: false);
                }

                return str_replace($arguments->old, $arguments->new, $content);
            }, $this->toolRuntime->checkpoint(...));

            // Lines where each replacement starts in the updated file.
            // Equal $old and $new match as usual and leave the file as it was.
            $delta = \strlen($arguments->new) - \strlen($arguments->old);
            $lines = self::lines($result['content'], array_map(static fn (int $offset, int $index): int => $offset + $index * $delta, $offsets, array_keys($offsets)));
            $outcome = ['replacements' => \count($offsets), 'lines' => $lines];

            return new ToolResult(
                $this->contextAccessor->current()?->toolCallId() ?? '',
                $this->all ? self::ALL_NAME : self::NAME,
                [['type' => 'text', 'text' => $arguments->old === $arguments->new
                    ? \sprintf('No changes made: "old" and "new" are identical (%d occurrence(s) in %s at line(s) %s).', \count($offsets), $targetPath, implode(', ', $lines))
                    : \sprintf('Replaced %d occurrence(s) in %s at line(s) %s.', \count($offsets), $targetPath, implode(', ', $lines))]],
                structuredContent: $outcome,
            );
        });
    }

    public function definition(): ToolDefinitionDTO
    {
        return $this->all
            ? new ToolDefinitionDTO(
                name: self::ALL_NAME,
                description: 'Replace every exact occurrence of a text in a file.',
                handler: $this,
                executionMode: ToolExecutionMode::Sequential,
                scriptOnly: true,
                runtimeDefinition: <<<'PHP'
                    /**
                     * Replace every exact occurrence of $old in an existing file with $new, left to right
                     * without overlaps, as str_replace() does.
                     *
                     * Path comes first (unlike str_replace): replace_all(path: 'src/A.php', old: 'foo(', new: 'bar(').
                     * Exact match, no regex: whitespace and line endings must match as written.
                     * Throws if $old is not found; the file is then unchanged.
                     * Refused when $old is empty. When $new equals $old, nothing is written and the result says no changes were made.
                     *
                     * @return array{replacements: int, lines: list<int>} Number of replacements and the line in the updated file where each starts.
                     */
                    function replace_all(string $path, string $old, string $new)
                    PHP,
            )
            : new ToolDefinitionDTO(
                name: self::NAME,
                description: 'Replace one exact occurrence of a text in a file.',
                handler: $this,
                executionMode: ToolExecutionMode::Sequential,
                scriptOnly: true,
                runtimeDefinition: <<<'PHP'
                    /**
                     * Replace the single exact occurrence of $old in an existing file with $new.
                     *
                     * Path comes first (unlike str_replace): replace(path: 'src/A.php', old: 'return 1;', new: 'return 2;').
                     * Exact match, no regex: whitespace and line endings must match as written.
                     * Throws if $old is not found, or if it occurs more than once, overlapping occurrences
                     * included (the error lists the
                     * lines; add surrounding text to make it unique, or use replace_all()). The file is
                     * then unchanged. Refused when $old is empty. When $new equals $old, nothing is written and the result says no changes were made.
                     *
                     * @return array{replacements: 1, lines: list<int>} The line in the updated file where the replacement starts.
                     */
                    function replace(string $path, string $old, string $new)
                    PHP,
            );
    }

    /**
     * @param list<int> $offsets byte offsets into $content
     *
     * @return list<int> 1-based line numbers of the offsets
     */
    private static function lines(string $content, array $offsets): array
    {
        return array_map(static fn (int $offset): int => substr_count($content, "\n", 0, $offset) + 1, $offsets);
    }
}
