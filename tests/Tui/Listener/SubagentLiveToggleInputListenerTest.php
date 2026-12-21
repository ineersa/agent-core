<?php

declare(strict_types=1);

namespace Ineersa\Tui\Tests\Listener;

use Doctrine\ORM\EntityManagerInterface;
use Ineersa\AgentCore\Contract\EventStoreInterface;
use Ineersa\CodingAgent\Runtime\Contract\AgentSessionClient;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptProjectionState;
use Ineersa\CodingAgent\Runtime\ProjectionPipeline\TranscriptProjector;
use Ineersa\CodingAgent\Session\SessionAgentArtifactPathResolver;
use Ineersa\CodingAgent\Tests\Support\ExplicitSessionStoreFactory;
use Ineersa\CodingAgent\Tests\Support\SessionProviderTestFactory;
use Ineersa\CodingAgent\Tests\Support\SubagentProgressSerializerTestSupport;
use Ineersa\Tui\Listener\SubagentLiveToggleInputListener;
use Ineersa\Tui\Picker\SubagentLivePickerController;
use Ineersa\Tui\Question\QuestionController;
use Ineersa\Tui\Question\QuestionCoordinator;
use Ineersa\Tui\Runtime\SubagentLiveChildViewPoller;
use Ineersa\Tui\Runtime\TuiSessionState;
use Ineersa\Tui\Tests\Support\SessionEventsExportServiceFactory;
use Ineersa\Tui\Tests\Support\TuiRuntimeContextBuilderTrait;
use Ineersa\Tui\Tests\Support\VirtualTuiHarness;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;

final class SubagentLiveToggleInputListenerTest extends TestCase
{
    use TuiRuntimeContextBuilderTrait;

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function provideCtrlBackslashSequences(): iterable
    {
        yield 'legacy' => ["\x1c"];
        yield 'kitty' => ["\x1b[92;5u"];
    }

    #[Test]
    #[DataProvider('provideCtrlBackslashSequences')]
    public function testCtrlBackslashReturnsFromLiveView(string $sequence): void
    {
        $harness = new VirtualTuiHarness(sessionId: 'toggle-live');
        $state = new TuiSessionState('toggle-live');
        $state->subagentLiveView->active = true;

        $questionCoordinator = new QuestionCoordinator();
        $questionController = new QuestionController($questionCoordinator, $harness->screen());
        $picker = new SubagentLivePickerController(
            $harness->tui(),
            $harness->screen(),
            $state,
            $this->createStub(AgentSessionClient::class),
            new SubagentLiveChildViewPoller(new TranscriptProjector(new EventDispatcher(), new TranscriptProjectionState()), new NullLogger(), SubagentProgressSerializerTestSupport::denormalizer()),
            SessionProviderTestFactory::childSnapshots($this->createStub(EventStoreInterface::class)),
            new SessionAgentArtifactPathResolver(ExplicitSessionStoreFactory::create($this->createStub(EntityManagerInterface::class), '/tmp')),
            SessionEventsExportServiceFactory::create(),
            $questionCoordinator,
            $questionController,
        );

        $context = $this->buildTuiContext()
            ->withTui($harness->tui())
            ->withState($state)
            ->withScreen($harness->screen())
            ->withSessionServices($this->createSessionServices(
                tui: $harness->tui(),
                state: $state,
                screen: $harness->screen(),
                subagentLivePicker: $picker,
            ))
            ->build();

        (new SubagentLiveToggleInputListener())->register($context);
        $harness->startInputLoop();
        $harness->sendInput($sequence);

        $this->assertFalse($state->subagentLiveView->active);
    }
}
