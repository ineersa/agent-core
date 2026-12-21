<?php

declare(strict_types=1);

namespace Ineersa\Tui\Tests\Screen;

use Ineersa\AgentCore\Tests\Support\AttributeSerializerValidatorTestFactory;
use Ineersa\CodingAgent\Runtime\Projection\SubagentProgressDisplayFormatter;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlockKindEnum;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptProjectionState;
use Ineersa\CodingAgent\Runtime\ProjectionPipeline\AssistantStreamProjectionSubscriber;
use Ineersa\CodingAgent\Runtime\ProjectionPipeline\CancellationProjectionSubscriber;
use Ineersa\CodingAgent\Runtime\ProjectionPipeline\HitlProjectionSubscriber;
use Ineersa\CodingAgent\Runtime\ProjectionPipeline\ModelNotificationProjectionSubscriber;
use Ineersa\CodingAgent\Runtime\ProjectionPipeline\RunLifecycleProjectionSubscriber;
use Ineersa\CodingAgent\Runtime\ProjectionPipeline\ToolProjectionSubscriber;
use Ineersa\CodingAgent\Runtime\ProjectionPipeline\TranscriptProjector;
use Ineersa\CodingAgent\Runtime\ProjectionPipeline\UserMessageProjectionSubscriber;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEvent;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventTypeEnum;
use Ineersa\CodingAgent\Tests\Support\SubagentProgressSerializerTestSupport;
use Ineersa\Tui\Listener\FooterStateSegmentProvider;
use Ineersa\Tui\Runtime\TuiRuntimeEventApplier;
use Ineersa\Tui\Runtime\TuiSessionState;
use Ineersa\Tui\Tests\Support\VirtualTuiHarness;
use Ineersa\Tui\Theme\ThemeColorEnum;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * Deterministic model-replay assistant/footer proof without tmux.
 *
 * Test thesis: assistant text projected from replay-style runtime events
 * renders as a ◇ block with fixture text, session id appears in the footer,
 * cache telemetry renders ↻ 78%, and working spinner is absent after completion.
 *
 * Dispatch/poller coverage remains in SubmitListenerDispatchRuntimeTest and
 * RuntimeEventPollerTest; this test bridges transcript + usage + screen render.
 */
final class TuiModelInteractionVirtualTest extends TestCase
{
    private const string SESSION_ID = 'virtual-model-replay-session';
    private const string RUN_ID = 'virtual-model-replay-run';
    private const string ASSISTANT_TEXT = 'The sky is blue.';

    #[Test]
    public function testReplayStyleAssistantResponseRendersBlockFooterAndCacheHit(): void
    {
        $projector = $this->createTranscriptProjector();
        $this->projectAssistantTextResponse($projector);

        $blocks = $projector->blocks();
        $this->assertCount(1, $blocks);
        $this->assertSame(TranscriptBlockKindEnum::AssistantMessage, $blocks[0]->kind);
        $this->assertSame(self::ASSISTANT_TEXT, $blocks[0]->text);
        $this->assertFalse($blocks[0]->streaming);

        $state = new TuiSessionState(self::SESSION_ID);
        $state->footerModel = 'llama_cpp_test/test';
        $state->usage->accumulate($this->makeAssistantMessageCompletedWithCacheTelemetry());

        $harness = new VirtualTuiHarness(sessionId: self::SESSION_ID);
        $harness->screen()->setTranscriptBlocks($blocks);
        $harness->screen()->setFooterSegments((new FooterStateSegmentProvider($state))->getSegments(...));
        $harness->screen()->setWorkingVisible(false);
        $harness->screen()->setWorkingMessage(null);

        $screen = $harness->plainScreenText();

        $this->assertStringContainsString('◇', $screen, 'Assistant block glyph missing');
        $this->assertStringContainsString(self::ASSISTANT_TEXT, $screen, 'Fixture assistant text missing');
        $this->assertStringContainsString('session '.self::SESSION_ID, $screen, 'Session label missing in footer');
        $this->assertStringContainsString('↻ 78%', $screen, 'Cache-hit footer segment missing');
        $this->assertStringNotContainsString('◐ Working...', $screen, 'Working spinner should be hidden after completion');
    }

    public function testSwitchDoesNotRelabelTheRunningOrCompletedRequest(): void
    {
        $state = new TuiSessionState(self::SESSION_ID);
        $state->footerModel = 'one/sol';
        $state->footerReasoning = 'high';
        $applier = new TuiRuntimeEventApplier($this->createTranscriptProjector(), AttributeSerializerValidatorTestFactory::denormalizer(), null);
        $harness = new VirtualTuiHarness(sessionId: self::SESSION_ID);
        $footer = new FooterStateSegmentProvider($state);
        $harness->screen()->setFooterSegments($footer->getSegments(...));
        $first = ['model' => 'one/sol', 'reasoning' => 'high'];
        $applier->apply($state, new RuntimeEvent('assistant.message_started', self::SESSION_ID, 0, $first));
        $state->footerModel = 'two/astra';
        $state->footerReasoning = 'low';
        $this->assertStringContainsString('◆ one/sol → two/astra', $harness->plainScreenText());
        $this->assertSame(ThemeColorEnum::ThinkingHigh, $footer->getSegments()[1]->color);
        $this->assertSame(ThemeColorEnum::ThinkingLow, $footer->getSegments()[2]->color);

        $applier->apply($state, new RuntimeEvent('assistant.message_completed', self::SESSION_ID, 1, $first));
        $harness->screen()->refreshFooter();
        $this->assertStringContainsString('◆ last: one/sol → two/astra', $harness->plainScreenText());
        $applier->apply($state, new RuntimeEvent('assistant.message_started', self::SESSION_ID, 0, ['model' => 'two/astra', 'reasoning' => 'low']));
        $harness->screen()->refreshFooter();
        $this->assertStringContainsString('◆ astra', $harness->plainScreenText());
        $this->assertStringNotContainsString('sol', $harness->plainScreenText());
        $this->assertSame(ThemeColorEnum::ThinkingLow, $footer->getSegments()[0]->color);
    }

    public function testDelayedStartDuringToolExecutionCannotReopenTheCompletedStep(): void
    {
        $state = new TuiSessionState(self::SESSION_ID);
        $state->footerModel = 'one/sol';
        $state->footerReasoning = 'high';
        $footer = new FooterStateSegmentProvider($state);
        $applier = new TuiRuntimeEventApplier($this->createTranscriptProjector(), AttributeSerializerValidatorTestFactory::denormalizer(), null);
        $identity = ['model' => 'one/sol', 'reasoning' => 'high'];
        $applier->apply($state, new RuntimeEvent('assistant.message_completed', self::SESSION_ID, 1, ['message_id' => 's1'] + $identity));
        $applier->apply($state, new RuntimeEvent('tool_execution.started', self::SESSION_ID, 2, ['tool_call_id' => 'call-1', 'tool_name' => 'bash']));
        $applier->apply($state, new RuntimeEvent('assistant.message_started', self::SESSION_ID, 0, ['step_id' => 's1'] + $identity));

        $this->assertSame('last: sol', $footer->getSegments()[1]->text);
        $this->assertTrue($state->footerInvocation?->completed);

        // Reusing the same model is normal; only the step identity distinguishes it.
        $applier->apply($state, new RuntimeEvent('assistant.message_started', self::SESSION_ID, 0, ['step_id' => 's2'] + $identity));
        $this->assertSame('sol', $footer->getSegments()[1]->text);
        $this->assertFalse($state->footerInvocation?->completed);
    }

    private function createTranscriptProjector(): TranscriptProjector
    {
        $dispatcher = new EventDispatcher();
        $state = new TranscriptProjectionState();

        $dispatcher->addSubscriber(new UserMessageProjectionSubscriber());
        $dispatcher->addSubscriber(new AssistantStreamProjectionSubscriber());
        $dispatcher->addSubscriber(new ToolProjectionSubscriber(new SubagentProgressDisplayFormatter(), SubagentProgressSerializerTestSupport::denormalizer()));
        $dispatcher->addSubscriber(new HitlProjectionSubscriber());
        $dispatcher->addSubscriber(new CancellationProjectionSubscriber());
        $dispatcher->addSubscriber(new RunLifecycleProjectionSubscriber());
        $dispatcher->addSubscriber(new ModelNotificationProjectionSubscriber(AttributeSerializerValidatorTestFactory::denormalizer()));

        return new TranscriptProjector($dispatcher, $state);
    }

    private function projectAssistantTextResponse(TranscriptProjector $projector): void
    {
        $seq = 0;
        $accept = static function (string $type, array $payload) use ($projector, &$seq): void {
            ++$seq;
            $projector->accept(new RuntimeEvent(
                type: $type,
                runId: self::RUN_ID,
                seq: $seq,
                payload: $payload,
            ));
        };

        $accept('assistant.text_started', [
            'message_id' => 'a1',
            'content_index' => 0,
            'block_id' => 'a1_t0',
        ]);
        $accept('assistant.text_delta', [
            'block_id' => 'a1_t0',
            'text' => self::ASSISTANT_TEXT,
        ]);
        $accept('assistant.text_completed', [
            'block_id' => 'a1_t0',
            'text' => self::ASSISTANT_TEXT,
        ]);
    }

    private function makeAssistantMessageCompletedWithCacheTelemetry(): RuntimeEvent
    {
        return new RuntimeEvent(
            type: RuntimeEventTypeEnum::AssistantMessageCompleted->value,
            runId: self::RUN_ID,
            seq: 4,
            payload: [
                'usage' => [
                    'input_tokens' => 100,
                    'output_tokens' => 541,
                    'cache_read_tokens' => 78,
                ],
            ],
        );
    }
}
