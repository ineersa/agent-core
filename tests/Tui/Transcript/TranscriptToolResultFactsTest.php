<?php

declare(strict_types=1);

namespace Ineersa\Tui\Tests\Transcript;

use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlock;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlockKindEnum;
use Ineersa\CodingAgent\Tool\BashTool;
use Ineersa\Tui\Transcript\TranscriptToolResultFacts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Behavior proof for {@see TranscriptToolResultFacts}: result-body presentation
 * facts consumed by the pairing policy's scoring and the tool renderer.
 */
final class TranscriptToolResultFactsTest extends TestCase
{
    private TranscriptToolResultFacts $facts;

    protected function setUp(): void
    {
        $this->facts = new TranscriptToolResultFacts();
    }

    #[Test]
    public function structuredBodySupersedesContentEvenForNullAndFalse(): void
    {
        $base = ['result' => 'unstructured fallback'];
        foreach ([[], ['value' => 'answer'], [1, false], false, null, 0, ['content' => 'native', 'isError' => false, 'structuredContent' => null]] as $value) {
            $block = new TranscriptBlock(id: 'r', kind: TranscriptBlockKindEnum::ToolResult, runId: 'run', seq: 1, meta: ['result' => $value]);
            $this->assertSame($value, Yaml::parse($this->facts->toolResultBodyText($block)));
        }
        $block = new TranscriptBlock(id: 'r', kind: TranscriptBlockKindEnum::ToolResult, runId: 'run', seq: 1, meta: $base);
        $this->assertSame('unstructured fallback', $this->facts->toolResultBodyText($block));
    }

    #[Test]
    public function rendersRecoveryWithoutReplacingDiagnosticContent(): void
    {
        $block = new TranscriptBlock(id: 'r', kind: TranscriptBlockKindEnum::ToolResult, runId: 'run', seq: 1, meta: [
            'result' => [['type' => 'text', 'text' => 'Original diagnostic']],
            'result_is_content' => true,
            'is_error' => true,
            'recovery' => ['hint' => 'Check the path.', 'retryable' => true],
        ]);
        $this->assertSame("Original diagnostic\nHint: Check the path.\nRetryable: yes", $this->facts->toolResultBodyText($block));
    }

    #[Test]
    public function successfulEditResultBodyIsCompactedBeforeFileContextMarker(): void
    {
        $block = new TranscriptBlock(
            id: 'r-1',
            kind: TranscriptBlockKindEnum::ToolResult,
            runId: 'run1',
            seq: 1,
            meta: [
                'tool_name' => 'edit',
                'result' => "Applied patch to target.txt (1 addition, 1 deletion)\n\nUpdated file context:\n@@ -1 +1 @@\n-before\n+after",
            ],
        );

        $this->assertSame(
            'Applied patch to target.txt (1 addition, 1 deletion)',
            $this->facts->toolResultBodyText($block),
        );
    }

    #[Test]
    public function failedEditResultKeepsFileContextMarker(): void
    {
        $block = new TranscriptBlock(
            id: 'r-1',
            kind: TranscriptBlockKindEnum::ToolResult,
            runId: 'run1',
            seq: 1,
            meta: [
                'tool_name' => 'edit',
                'is_error' => true,
                'result' => "Applied patch to target.txt\n\nUpdated file context:\n@@ -1 +1 @@\n-before\n+after",
            ],
        );

        $this->assertStringContainsString('Updated file context:', $this->facts->toolResultBodyText($block));
    }

    #[Test]
    public function nonEditToolResultIsNotCompactedAtMarker(): void
    {
        $block = new TranscriptBlock(
            id: 'r-1',
            kind: TranscriptBlockKindEnum::ToolResult,
            runId: 'run1',
            seq: 1,
            meta: [
                'tool_name' => 'write',
                'result' => "Wrote target.txt\n\nUpdated file context:\n@@ -1 +1 @@\n-before\n+after",
            ],
        );

        $this->assertSame(
            "Wrote target.txt\n\nUpdated file context:\n@@ -1 +1 @@\n-before\n+after",
            $this->facts->toolResultBodyText($block),
        );
    }

    #[Test]
    public function toolResultBodyTextFallsBackToTextForUnknownBody(): void
    {
        $block = new TranscriptBlock(
            id: 'r-1',
            kind: TranscriptBlockKindEnum::ToolResult,
            runId: 'run1',
            seq: 1,
            text: 'Tool result',
        );

        $this->assertSame('', $this->facts->toolResultBodyText($block));
    }

    #[Test]
    public function toolResultBodyTextSuppressesTextEqualToStringToolName(): void
    {
        $block = new TranscriptBlock(
            id: 'r-1',
            kind: TranscriptBlockKindEnum::ToolResult,
            runId: 'run1',
            seq: 1,
            text: 'read',
            meta: ['tool_name' => 'read'],
        );

        $this->assertSame('', $this->facts->toolResultBodyText($block));
    }

    #[Test]
    public function toolResultBodyTextPassesThroughScalarResult(): void
    {
        $block = new TranscriptBlock(
            id: 'r-1',
            kind: TranscriptBlockKindEnum::ToolResult,
            runId: 'run1',
            seq: 1,
            meta: ['result' => 42],
        );

        $this->assertSame('42', $this->facts->toolResultBodyText($block));
    }

    #[Test]
    public function toolResultBodyTextDumpsArrayResultAsJson(): void
    {
        $block = new TranscriptBlock(
            id: 'r-1',
            kind: TranscriptBlockKindEnum::ToolResult,
            runId: 'run1',
            seq: 1,
            meta: ['result' => ['a' => 'b']],
        );

        $this->assertSame(
            ['a' => 'b'],
            json_decode($this->facts->toolResultBodyText($block), true, flags: \JSON_THROW_ON_ERROR),
        );
    }

    #[Test]
    public function metaIsTruthyAcceptsBooleanAndStringOnes(): void
    {
        $this->assertTrue($this->facts->metaIsTruthy(true));
        $this->assertTrue($this->facts->metaIsTruthy(1));
        $this->assertTrue($this->facts->metaIsTruthy('1'));
        $this->assertFalse($this->facts->metaIsTruthy(false));
        $this->assertFalse($this->facts->metaIsTruthy(0));
        $this->assertFalse($this->facts->metaIsTruthy('yes'));
        $this->assertFalse($this->facts->metaIsTruthy(null));
    }

    #[Test]
    public function toolResultIsUnsuccessfulCoversErrorCancelAndTimeout(): void
    {
        foreach (['is_error', 'cancelled', 'timed_out'] as $flag) {
            $block = new TranscriptBlock(
                id: 'r-'.$flag,
                kind: TranscriptBlockKindEnum::ToolResult,
                runId: 'run1',
                seq: 1,
                meta: [$flag => true],
            );

            $this->assertTrue($this->facts->toolResultIsUnsuccessful($block), $flag.' should mark the result unsuccessful');
        }

        $ok = new TranscriptBlock(
            id: 'r-ok',
            kind: TranscriptBlockKindEnum::ToolResult,
            runId: 'run1',
            seq: 1,
            meta: ['is_error' => false],
        );
        $this->assertFalse($this->facts->toolResultIsUnsuccessful($ok));
    }

    /** @param array<string, mixed> $map */
    #[DataProvider('bashOutcomes')]
    public function testBashBodyRendersOnlyRelevantFacts(array $map, string $expected): void
    {
        $block = new TranscriptBlock('call', TranscriptBlockKindEnum::ToolResult, 'run', 1, 'bash', meta: [
            'tool_name' => BashTool::NAME,
            'result' => $map,
        ]);

        $this->assertSame($expected, $this->facts->toolResultBodyText($block));
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function bashOutcomes(): iterable
    {
        $completed = ['state' => 'completed', 'output' => '', 'exit_code' => 0, 'pid' => 42, 'output_truncated' => false, 'output_path' => null];
        yield 'empty' => [$completed, ''];
        yield 'success' => [[...$completed, 'output' => 'hello'], 'hello'];
        yield 'nonzero' => [[...$completed, 'exit_code' => 7, 'output' => 'diagnostic'], "Command failed with exit code 7.\n\nOutput:\ndiagnostic"];
        yield 'capped' => [[...$completed, 'output' => 'tail', 'output_truncated' => true, 'output_path' => '/retained/log'], "tail\n\n[Bash output truncated]\nRetained log: /retained/log"];
        yield 'backgrounded' => [['state' => 'backgrounded', 'pid' => 42], "Command moved to background.\nPID: 42"];
    }
}
