<?php

declare(strict_types=1);

namespace Ineersa\Tui\Tests\Transcript;

use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlock;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlockKindEnum;
use Ineersa\Tui\Transcript\TranscriptToolResultFacts;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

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
    public function toolResultBodyTextIgnoresNonTextResultMetadata(): void
    {
        $block = new TranscriptBlock('call', TranscriptBlockKindEnum::ToolResult, 'run', 1, 'original display text', meta: [
            'result' => ['script_field' => 'do not display'],
        ]);
        $this->assertSame('original display text', $this->facts->toolResultBodyText($block));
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

    public function testRetainedLogPreviewUsesDisplayDetailsWithoutDependingOnToolName(): void
    {
        $block = new TranscriptBlock('call', TranscriptBlockKindEnum::ToolResult, 'run', 1, 'output retained elsewhere', meta: [
            'tool_name' => 'arbitrary_tool',
            'details' => ['retained_log' => ['path' => '/retained/log', 'tail' => 'last line', 'exit_code' => 7]],
        ]);
        $this->assertSame('output retained elsewhere', $this->facts->toolResultBodyText($block));
        $this->assertSame(['output' => 'last line', 'label' => "Command failed with exit code 7.\nRetained log (Ctrl+O)"], $this->facts->collapsedRetainedLog($block));
    }
}
