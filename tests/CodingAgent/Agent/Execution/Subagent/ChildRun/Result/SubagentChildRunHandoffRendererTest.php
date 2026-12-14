<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Agent\Execution\Subagent\ChildRun\Result;

use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\CodingAgent\Agent\Artifact\AgentArtifactStatusEnum;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Result\SubagentChildRunHandoffRenderer;
use Ineersa\CodingAgent\Session\History\RunPresentationDTO;
use PHPUnit\Framework\TestCase;

/**
 * Thesis: a terminally failed child after useful work must produce a usable
 * partial handoff from durable child state (session 37 fork handoff regression).
 *
 * @covers \Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Result\SubagentChildRunHandoffRenderer
 */
final class SubagentChildRunHandoffRendererTest extends TestCase
{
    public function testInlineHandoffLimitCountsCharactersIncludingTheEnvelope(): void
    {
        $renderer = new SubagentChildRunHandoffRenderer();
        $prefix = "Subagent scout completed.\nagent_id: otter-4821\nModel: zai/glm-5.3-flash (reasoning: high)\n\nHandoff:\n\n";
        $handoff = str_repeat('é', 50000 - \strlen($prefix));

        $this->assertSame($prefix.$handoff, $renderer->formatCompletedResult('scout', 'otter-4821', 'zai/glm-5.3-flash', 'high', $handoff));
        $short = $renderer->formatCompletedResult('scout', 'otter-4821', 'zai/glm-5.3-flash', 'high', $handoff.'x');
        $this->assertStringContainsString('exceeds 50,000 characters', $short);
        $this->assertStringContainsString('agent_id: otter-4821', $short);
        $this->assertStringContainsString('Use agent_retrieve with this agent_id', $short);
        $this->assertStringContainsString("Model: zai/glm-5.3-flash (reasoning: high)\n", $short);
        $this->assertStringContainsString('agent_retrieve', $short);
        $this->assertStringNotContainsString('é', $short);
        $this->assertLessThan(50000, \strlen($short));

        // The durable artifact remains complete even when inline delivery is short.
        $markdown = $renderer->buildHandoffMarkdown(AgentArtifactStatusEnum::Completed, $handoff.'x', null, null);
        $this->assertStringContainsString($handoff.'x', $markdown);
    }

    public function testOversizedFailureAndTimeoutKeepAgentIdReferences(): void
    {
        $renderer = new SubagentChildRunHandoffRenderer();
        $large = str_repeat('x', 50001);
        foreach ([
            $renderer->formatFailedResult('scout', 'otter-4821', 'zai/glm-5.3-flash', 'high', $large),
            $renderer->formatTimeoutResult('scout', 60, $large, 'otter-4821'),
        ] as $text) {
            $this->assertStringContainsString('Inline handoff omitted', $text);
            $this->assertStringContainsString('agent_id: otter-4821', $text);
            $this->assertStringNotContainsString($large, $text);
        }
    }

    public function testMessagesShowOnlyTheAgentIdAndOmitItBeforeReservation(): void
    {
        $renderer = new SubagentChildRunHandoffRenderer();

        $this->assertSame("Subagent scout timed out after 60 seconds. Task: inspect\nagent_id: otter-4821", $renderer->formatTimeoutResult('scout', 60, 'inspect', 'otter-4821'));
        $this->assertSame('Subagent scout timed out after 60 seconds. Task: inspect', $renderer->formatTimeoutResult('scout', 60, 'inspect', null));
        // A child cancelled before its reservation has no agent_id and nothing to retrieve.
        $this->assertSame("Subagent scout cancelled by parent run.\nStatus: cancelled", $renderer->formatParentCancelledSingleMessage('scout', null));
        $this->assertSame("Subagent scout cancelled by parent run.\nagent_id: otter-4821\nStatus: cancelled\nUse agent_retrieve (metadata/events/history) for partial child details.", $renderer->formatParentCancelledSingleMessage('scout', 'otter-4821'));
        $this->assertSame('Subagent timed out. Response exceeds 50,000 characters. Inline handoff omitted.', $renderer->formatTimeoutResult('scout', 60, str_repeat('x', 50001), null));
        $this->assertSame("Subagent scout was cancelled.\nagent_id: otter-4821\nStatus: cancelled\nUse agent_retrieve (metadata/events/history) for partial child details.", $renderer->formatChildCancelledMessage('scout', 'otter-4821'));
        $markdown = $renderer->buildHandoffMarkdown(AgentArtifactStatusEnum::Cancelled, 'stopped', null, null, agentId: 'otter-4821', agentName: 'scout');
        $this->assertStringContainsString("Agent: scout\nagent_id: otter-4821\n", $markdown);
        $this->assertStringNotContainsString('Artifact', $markdown);
        $this->assertStringNotContainsString('Agent run', $markdown);
    }

    public function testFailedHandoffIncludesPartialContextFromChildState(): void
    {
        $renderer = new SubagentChildRunHandoffRenderer();
        $childPresentation = new RunPresentationDTO(RunStatus::Failed, 295, 297, 2, 2, 0, null, 'Found root cause in CodexWebSocketModelClient send path.', true, true, 1, []);

        $markdown = $renderer->buildHandoffMarkdown(
            status: AgentArtifactStatusEnum::Failed,
            summary: 'Codex WebSocket request frame could not be sent.',
            failureReason: 'Codex WebSocket request frame could not be sent.',
            needsClarification: null,
            agentId: 'otter-4821',
            agentName: 'fork',
            childPresentation: $childPresentation,
        );

        $this->assertStringContainsString('Status: failed', $markdown);
        $this->assertStringContainsString('Codex WebSocket request frame could not be sent.', $markdown);
        $this->assertStringContainsString('## Partial context', $markdown);
        $this->assertStringContainsString('turn_no: 295', $markdown);
        $this->assertStringContainsString('message_count: 2', $markdown);
        $this->assertStringContainsString('Found root cause in CodexWebSocketModelClient send path.', $markdown);
        $this->assertStringContainsString('Use agent_retrieve (metadata/events/history) for more child details.', $markdown);
    }

    public function testPartialContextTruncationKeepsValidUtf8(): void
    {
        $box = "\u{2500}";
        $this->assertTrue(mb_check_encoding($box, 'UTF-8'));
        $renderer = new SubagentChildRunHandoffRenderer();
        $excerpt = str_repeat($box, 900);
        $childPresentation = new RunPresentationDTO(RunStatus::Failed, 1, 1, 1, 1, 0, null, $excerpt, true, true, 1, []);

        $markdown = $renderer->buildHandoffMarkdown(
            status: AgentArtifactStatusEnum::Failed,
            summary: 'failed',
            failureReason: 'failed',
            needsClarification: null,
            agentId: 'otter-4821',
            agentName: 'scout',
            childPresentation: $childPresentation,
        );

        $this->assertTrue(mb_check_encoding($markdown, 'UTF-8'));
        $this->assertStringContainsString('...', $markdown);
        $this->assertStringContainsString($box, $markdown);
    }

    public function testPendingActivityAndExcerptDecisionUsePresentationScalars(): void
    {
        $presentation = new RunPresentationDTO(RunStatus::Cancelled, 3, 8, 8, 4, 1, str_repeat('p', 121), 'Cancelled text after leading whitespace', true, true, 1, []);
        $renderer = new SubagentChildRunHandoffRenderer();
        $markdown = $renderer->buildHandoffMarkdown(AgentArtifactStatusEnum::Cancelled, null, null, null, childPresentation: $presentation);
        $this->assertStringContainsString('pending tool_call: '.str_repeat('p', 117).'...', $markdown);
        $this->assertStringContainsString('## Last assistant excerpt', $markdown);
        $this->assertStringContainsString('Cancelled text after leading whitespace', $markdown);
        $this->assertStringContainsString('pending_tool_calls: 1', $markdown);

        $suppressed = new RunPresentationDTO(RunStatus::Cancelled, 3, 8, 8, 4, 0, null, 'nonempty suppressed excerpt', false, false, 1, []);
        $markdown = $renderer->buildHandoffMarkdown(AgentArtifactStatusEnum::Cancelled, null, null, null, childPresentation: $suppressed);
        $this->assertStringContainsString('last_known_activity: run status cancelled', $markdown);
        $this->assertStringNotContainsString('## Last assistant excerpt', $markdown);
    }
}
