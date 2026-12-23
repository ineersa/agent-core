<?php

declare(strict_types=1);

namespace Ineersa\Tui\Tests\Listener;

use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEvent;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventTypeEnum;
use Ineersa\CodingAgent\Tests\Support\SubagentProgressSerializerTestSupport;
use Ineersa\Tui\Footer\FooterSegment;
use Ineersa\Tui\Listener\FooterStateSegmentProvider;
use Ineersa\Tui\Runtime\DTO\FooterInvocationDTO;
use Ineersa\Tui\Runtime\RunActivityStateEnum;
use Ineersa\Tui\Runtime\SubagentLiveChildDTO;
use Ineersa\Tui\Runtime\SubagentLiveStatusEnum;
use Ineersa\Tui\Runtime\TuiSessionState;
use Ineersa\Tui\Tests\Support\ChildContextStatisticsFixture;
use Ineersa\Tui\Theme\ThemeColorEnum;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class FooterStateSegmentProviderTest extends TestCase
{
    private TuiSessionState $state;

    protected function setUp(): void
    {
        parent::setUp();
        $this->state = new TuiSessionState('test-session');
    }

    #[Test]
    public function testThinkingColorReturnsDedicatedTokenForEachLevel(): void
    {
        // Set up a state that the provider can read.
        // We use reflection to verify the private thinkingColor() output
        // indirectly by checking that the ◆ segment uses the right token.
        $state = $this->state;
        $state->footerModel = 'deepseek-v4-pro';

        $provider = new FooterStateSegmentProvider($state);

        // off → ThinkingOff
        $state->footerReasoning = 'off';
        $segments = $provider->getSegments();
        $this->assertSame(ThemeColorEnum::ThinkingOff, $segments[0]->color);
        $this->assertSame('◆', $segments[0]->text);
        $this->assertSame(ThemeColorEnum::ThinkingOff, $segments[1]->color);

        // minimal → ThinkingMinimal
        $state->footerReasoning = 'minimal';
        $segments = $provider->getSegments();
        $this->assertSame(ThemeColorEnum::ThinkingMinimal, $segments[0]->color);
        $this->assertSame(ThemeColorEnum::ThinkingMinimal, $segments[1]->color);

        // low → ThinkingLow
        $state->footerReasoning = 'low';
        $segments = $provider->getSegments();
        $this->assertSame(ThemeColorEnum::ThinkingLow, $segments[0]->color);
        $this->assertSame(ThemeColorEnum::ThinkingLow, $segments[1]->color);

        // medium → ThinkingMedium
        $state->footerReasoning = 'medium';
        $segments = $provider->getSegments();
        $this->assertSame(ThemeColorEnum::ThinkingMedium, $segments[0]->color);
        $this->assertSame(ThemeColorEnum::ThinkingMedium, $segments[1]->color);

        // high → ThinkingHigh
        $state->footerReasoning = 'high';
        $segments = $provider->getSegments();
        $this->assertSame(ThemeColorEnum::ThinkingHigh, $segments[0]->color);
        $this->assertSame(ThemeColorEnum::ThinkingHigh, $segments[1]->color);

        // xhigh → ThinkingXhigh
        $state->footerReasoning = 'xhigh';
        $segments = $provider->getSegments();
        $this->assertSame(ThemeColorEnum::ThinkingXhigh, $segments[0]->color);
        $this->assertSame(ThemeColorEnum::ThinkingXhigh, $segments[1]->color, 'Model name should use same thinking colour as diamond');

        // max → ThinkingMax
        $state->footerReasoning = 'max';
        $segments = $provider->getSegments();
        $this->assertSame(ThemeColorEnum::ThinkingMax, $segments[0]->color);
        $this->assertSame(ThemeColorEnum::ThinkingMax, $segments[1]->color);

        // Unknown / empty → ThinkingText
        $state->footerReasoning = '';
        $segments = $provider->getSegments();
        $this->assertSame(ThemeColorEnum::ThinkingText, $segments[0]->color);
        $this->assertSame(ThemeColorEnum::ThinkingText, $segments[1]->color);
    }

    #[Test]
    public function testNoReasoningTextSegmentInMainFooter(): void
    {
        $state = $this->state;
        $state->footerModel = 'flash';
        $state->footerReasoning = 'medium';

        $provider = new FooterStateSegmentProvider($state);
        $segments = $provider->getSegments();

        $this->assertSame('flash', $segments[1]->text);
        $this->assertSame(ThemeColorEnum::ThinkingMedium, $segments[1]->color);
        foreach ($segments as $segment) {
            $this->assertStringNotContainsString('reasoning:', $segment->text);
        }
    }

    #[Test]
    public function testUnconfirmedSelectionAndSameNameSwitchesAreDistinct(): void
    {
        $state = $this->state;
        $state->activity = RunActivityStateEnum::Running;
        $state->footerModel = 'local/flash';
        $state->footerReasoning = 'low';
        $footer = new FooterStateSegmentProvider($state);
        $this->assertSame('selected: flash', $footer->getSegments()[1]->text);
        $state->footerInvocation = new FooterInvocationDTO('local/flash', 'low', true);
        $this->assertSame('last: flash', $footer->getSegments()[1]->text);
        $state->footerInvocation = new FooterInvocationDTO('other/flash', 'low', false);
        $this->assertSame('other/flash', $footer->getSegments()[1]->text);
        $this->assertSame('→ local/flash', $footer->getSegments()[2]->text);
        $state->footerInvocation = new FooterInvocationDTO('local/flash', 'high', false);
        $this->assertSame(ThemeColorEnum::ThinkingHigh, $footer->getSegments()[1]->color);
        $this->assertSame(ThemeColorEnum::ThinkingLow, $footer->getSegments()[2]->color);
    }

    #[Test]
    public function testCacheHitSegmentAppearsWhenTelemetryExists(): void
    {
        $state = $this->state;
        $state->footerModel = 'test-model';
        $state->contextWindow = 32768;

        // Simulate cache telemetry: 78 cache-read out of 100 input → 78%
        $state->usage->inputTokens = 100;
        $state->usage->cacheReadTokens = 78;
        $state->usage->hasCacheTelemetry = true;

        $provider = new FooterStateSegmentProvider($state);
        $segments = $provider->getSegments();

        // Find the cache segment (priority 12).
        $cacheSegments = array_filter(
            $segments,
            static fn (FooterSegment $s): bool => 12 === $s->priority,
        );
        $this->assertCount(1, $cacheSegments, 'Cache segment should exist when telemetry is present');

        $cacheSegment = array_values($cacheSegments)[0];
        $this->assertStringContainsString('↻', $cacheSegment->text, 'Cache segment should contain ↻ symbol');
        $this->assertStringContainsString('78%', $cacheSegment->text, 'Cache segment should show 78%');
        $this->assertSame(ThemeColorEnum::Success, $cacheSegment->color);
    }

    #[Test]
    public function testCacheHitSegmentAbsentWhenTelemetryIsAbsent(): void
    {
        $state = $this->state;
        $state->footerModel = 'test-model';
        $state->contextWindow = 32768;

        // No cache telemetry set.
        $this->assertFalse($state->usage->hasCacheTelemetry);
        $this->assertSame(0, $state->usage->cacheReadTokens);

        $provider = new FooterStateSegmentProvider($state);
        $segments = $provider->getSegments();

        // No segment with priority 12 should exist.
        $cacheSegments = array_filter(
            $segments,
            static fn (FooterSegment $s): bool => 12 === $s->priority,
        );
        $this->assertCount(0, $cacheSegments, 'Cache segment should NOT exist when telemetry is absent');
    }

    #[Test]
    public function testContextWindowSegmentOrderedAfterCacheSegment(): void
    {
        $state = $this->state;
        $state->footerModel = 'test-model';
        $state->contextWindow = 32768;
        $state->usage->latestInputTokens = 5000;

        // Enable cache telemetry so both cache and context segments appear.
        $state->usage->inputTokens = 100;
        $state->usage->cacheReadTokens = 50;
        $state->usage->hasCacheTelemetry = true;

        $provider = new FooterStateSegmentProvider($state);
        $segments = $provider->getSegments();

        // Find cache and context segments by their distinctive text.
        $cacheSegments = array_filter(
            $segments,
            static fn (FooterSegment $s): bool => str_starts_with($s->text, '↻'),
        );
        $ctxSegments = array_filter(
            $segments,
            static fn (FooterSegment $s): bool => str_contains($s->text, '/') && str_contains($s->text, '%'),
        );

        $this->assertCount(1, $cacheSegments, 'Cache segment should exist when telemetry is present');
        $this->assertCount(1, $ctxSegments, 'Context window segment should exist');

        $cacheSegment = array_values($cacheSegments)[0];
        $ctxSegment = array_values($ctxSegments)[0];

        // Cache segment must render before the context window segment.
        $this->assertLessThan(
            $ctxSegment->priority,
            $cacheSegment->priority,
            'Cache segment priority must be less than context window priority (cache renders first)',
        );
    }

    #[Test]
    public function testLiveViewSegmentsHideParentStats(): void
    {
        $state = $this->state;
        $state->footerModel = 'parent-model';
        $state->footerReasoning = 'high';
        $state->usage->inputTokens = 999;
        $state->subagentLiveView->active = true;
        $state->subagentLiveView->enter(new SubagentLiveChildDTO(
            agentRunId: 'child-1',
            artifactId: 'agent_a',
            agentName: 'scout',
            status: SubagentLiveStatusEnum::Running,
            taskSummary: 'Task',
            lastActivityAtMs: 1,
            model: 'deepseek/deepseek-v4-flash',
            reasoning: 'medium'));

        $segments = (new FooterStateSegmentProvider($state))->getSegments();
        $texts = array_map(static fn ($s) => $s->text, $segments);
        $this->assertContains('agents-live', $texts);
        $this->assertContains('scout [running]', $texts);
        $this->assertNotContains('parent-model', $texts);
    }

    #[Test]
    public function testElapsedFooterTimeUsesMinutePrecision(): void
    {
        $state = $this->state;
        $state->footerModel = 'm';
        $provider = new FooterStateSegmentProvider($state);

        $state->sessionStartTime = hrtime(true) / 1_000_000_000 - 30.0;
        $this->assertSame('⏱ 0m', $this->elapsedSegmentText($provider));

        $state->sessionStartTime = hrtime(true) / 1_000_000_000 - 125.0;
        $this->assertSame('⏱ 2m', $this->elapsedSegmentText($provider));

        $state->sessionStartTime = hrtime(true) / 1_000_000_000 - 3665.0;
        $this->assertSame('⏱ 1h1m', $this->elapsedSegmentText($provider));
    }

    #[Test]
    public function testFooterFingerprintChangesOnlyWhenElapsedMinuteChanges(): void
    {
        $state = $this->state;
        $state->footerModel = 'm';
        $provider = new FooterStateSegmentProvider($state);

        $state->sessionStartTime = hrtime(true) / 1_000_000_000 - 75.0;
        $first = $provider->footerFingerprint();

        $state->sessionStartTime = hrtime(true) / 1_000_000_000 - 105.0;
        $this->assertSame($first, $provider->footerFingerprint());

        $state->sessionStartTime = hrtime(true) / 1_000_000_000 - 125.0;
        $this->assertNotSame($first, $provider->footerFingerprint());
    }

    #[Test]
    public function testLiveViewFooterShowsChildContextUsageAndModel(): void
    {
        $state = $this->state;
        SubagentProgressSerializerTestSupport::ingestCatalogEvent($state->subagentLiveCatalog, new RuntimeEvent(
            type: RuntimeEventTypeEnum::ToolExecutionOutputDelta->value,
            runId: 'parent-run',
            seq: 1,
            payload: [
                'tool_call_id' => 'tc_subagent',
                'tool_name' => 'subagent',
                'delta' => '',
                'subagent_progress' => array_merge(
                    ChildContextStatisticsFixture::progressPayloadOverrides(),
                    [
                        'mode' => 'single',
                        'status' => 'completed',
                        'agent_name' => 'scout',
                        'artifact_id' => 'agent_ctx',
                        'agent_run_id' => 'child-run-ctx',
                        'task_summary' => 'Context stats',
                        'reasoning' => 'high',
                    ],
                ),
            ],
        ));

        $child = $state->subagentLiveCatalog->findByArtifactId('agent_ctx');
        $this->assertNotNull($child);
        $this->assertSame('high', $child->reasoning);
        $state->subagentLiveView->enter($child);

        $segments = (new FooterStateSegmentProvider($state))->getSegments();
        $texts = array_map(static fn (FooterSegment $s): string => $s->text, $segments);
        $joined = implode(' ', $texts);

        $this->assertStringContainsString(ChildContextStatisticsFixture::CONTEXT_DETAIL, $joined);
        $this->assertStringContainsString(ChildContextStatisticsFixture::MODEL_SHORT.' (reasoning: high)', $joined);

        $modelSegments = array_values(array_filter(
            $segments,
            static fn (FooterSegment $s): bool => 7 === $s->priority,
        ));
        $this->assertCount(1, $modelSegments);
        $this->assertSame(ThemeColorEnum::ThinkingHigh, $modelSegments[0]->color);
    }

    #[Test]
    public function testChildLiveFooterContextThresholdColorsMatchMainFooterSemantics(): void
    {
        $window = ChildContextStatisticsFixture::CONTEXT_WINDOW;
        $cases = [
            [(int) round($window * 0.50), ThemeColorEnum::Success],
            [(int) round($window * 0.51), ThemeColorEnum::Warning],
            [(int) round($window * 0.75), ThemeColorEnum::Warning],
            [(int) round($window * 0.76), ThemeColorEnum::Error],
        ];

        foreach ($cases as [$latestInput, $expectedColor]) {
            $state = new TuiSessionState('child-ctx-threshold-'.$latestInput);
            SubagentProgressSerializerTestSupport::ingestCatalogEvent($state->subagentLiveCatalog, new RuntimeEvent(
                type: RuntimeEventTypeEnum::ToolExecutionOutputDelta->value,
                runId: 'parent-run',
                seq: 1,
                payload: [
                    'tool_call_id' => 'tc_subagent',
                    'tool_name' => 'subagent',
                    'delta' => '',
                    'subagent_progress' => array_merge([
                        'mode' => 'single',
                        'status' => 'completed',
                        'agent_name' => 'scout',
                        'artifact_id' => 'agent_ctx_thr',
                        'agent_run_id' => 'child-run-ctx-thr',
                        'task_summary' => 'Threshold', 'model' => 'test/model', 'reasoning' => 'medium',
                    ], ChildContextStatisticsFixture::progressPayloadOverridesWithLatestInput($latestInput)),
                ],
            ));
            $child = $state->subagentLiveCatalog->findByArtifactId('agent_ctx_thr');
            $this->assertNotNull($child);
            $state->subagentLiveView->enter($child);

            $segments = (new FooterStateSegmentProvider($state))->getSegments();
            $ctxSegments = array_values(array_filter(
                $segments,
                static fn (FooterSegment $s): bool => str_contains($s->text, '%') && str_contains($s->text, '/'),
            ));
            $this->assertCount(1, $ctxSegments, 'Child live footer must expose one context segment for latestInput='.$latestInput);
            $this->assertSame($expectedColor, $ctxSegments[0]->color, 'Child context threshold color for latestInput='.$latestInput);
        }
    }

    private function elapsedSegmentText(FooterStateSegmentProvider $provider): string
    {
        $segments = array_values(array_filter(
            $provider->getSegments(),
            static fn (FooterSegment $segment): bool => 20 === $segment->priority,
        ));
        $this->assertCount(1, $segments);

        return $segments[0]->text;
    }
}
