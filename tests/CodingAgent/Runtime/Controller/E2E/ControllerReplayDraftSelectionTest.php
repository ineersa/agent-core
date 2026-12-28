<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Runtime\Controller\E2E;

use Ineersa\CodingAgent\Config\ModelResolver;
use Ineersa\CodingAgent\Config\ModelSelectionService;
use Ineersa\CodingAgent\Migrations\StartupDatabaseMigrator;
use Ineersa\CodingAgent\Runtime\Contract\StartRunRequest;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Tests\Runtime\Controller\E2E\Support\ControllerReplayFixtureKernel;
use Ineersa\Tui\Application\SessionInitializer;
use Ineersa\Tui\Listener\FooterStateInitializer;
use Ineersa\Tui\Picker\ModelPickerController;
use Ineersa\Tui\Theme\ThemeRegistry;
use Ineersa\Tui\Theme\TuiTheme;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Process\Process;

#[Group('controller-replay')]
final class ControllerReplayDraftSelectionTest extends ControllerReplayE2eTestCase
{
    private ?Process $signalProcess = null;

    protected function tearDown(): void
    {
        if (null !== $this->signalProcess && $this->signalProcess->isRunning()) {
            $this->signalProcess->stop();
        }
        parent::tearDown();
    }

    public function testControllerUsesTheDraftSelectionShownInThePickerInsteadOfTheDefault(): void
    {
        $draft = ControllerReplayFixtureKernel::withContainer($this->tempDir, $this->tempDir.'/app_test-replay-'.$this->sessionId.'.sqlite', static function (ContainerInterface $container): array {
            ($container->get(StartupDatabaseMigrator::class))();
            $state = $container->get(SessionInitializer::class)->initializeDraft(new StartRunRequest('', model: 'selected_provider/chosen', reasoning: 'high'));
            $store = $container->get(HatfieldSessionStore::class);
            $items = ModelPickerController::buildItemsStatic($container->get(ModelSelectionService::class), $container->get(ModelResolver::class), $state, new TuiTheme($container->get(ThemeRegistry::class)->getOrThrow('cyberpunk')));
            $container->get(FooterStateInitializer::class)->initialize($state);
            $reasoning = $store->findSession($state->sessionId)?->reasoning;
            $store->promoteDraft($state->sessionId, 'Check selection.');

            return ['id' => $state->sessionId, 'items' => array_column($items, 'label'), 'model' => $store->findSession($state->sessionId)?->model, 'reasoning' => $reasoning, 'footerReasoning' => $state->footerReasoning];
        });
        $this->runId = $draft['id'];
        $this->assertSame('selected_provider/chosen', $draft['model']);
        $this->assertSame('off', $draft['reasoning']);
        $this->assertSame($draft['reasoning'], $draft['footerReasoning']);
        $this->assertMatchesRegularExpression('/❯.*selected_provider\/chosen/', implode("\n", $draft['items']));
        $this->spawnController();
        $this->waitForEvent('runtime.ready', $this->controllerReadyTimeout());
        $this->writeCommand(['v' => 1, 'id' => 'draft-start', 'type' => 'start_run', 'runId' => $this->runId, 'payload' => ['prompt' => 'Check selection.']]);
        $events = $this->collectEventsUntil('run.completed', 8.0);
        $this->assertArrayHasKey('run.completed', $this->indexByType($events), $this->collectDiagnostics($events));
        $path = $this->tempDir.'/draft-provider-cassette.json';
        $this->assertFileExists($path);
        $recorded = json_decode((string) file_get_contents($path), true, 64, \JSON_THROW_ON_ERROR);
        $request = $recorded['interactions'][0]['request'];
        $this->assertSame('https://selected.invalid/v1/chat/completions', $request['url']);
        $body = \is_string($request['body']) ? json_decode($request['body'], true, 64, \JSON_THROW_ON_ERROR) : $request['body'];
        $this->assertSame('chosen', $body['model']);
        $this->assertArrayNotHasKey('reasoning_effort', $body);

        $byType = $this->indexByType($events);
        foreach (['assistant.message_started', 'assistant.message_completed'] as $type) {
            $this->assertArrayHasKey($type, $byType);
            $identity = $byType[$type][0]['payload'];
            $this->assertSame('selected_provider/'.$body['model'], $identity['model']);
            $this->assertSame($draft['reasoning'], $identity['reasoning']);
        }
    }

    #[TestWith(['SIGTERM'])]
    #[TestWith(['SIGINT'])]
    #[TestWith(['SIGHUP'])]
    public function testCatchableSignalDiscardsTheOwnedDraft(string $signal): void
    {
        $fixture = $this->runSignalFixture($signal);
        $this->assertStringContainsString('Draft discarded after signal.', $fixture->getOutput());
    }

    protected function replayExtraEnv(): array
    {
        return ['HATFIELD_REPLAY_SESSION_ID' => $this->runId, 'HATFIELD_TEST_DRAFT_CASSETTE' => $this->tempDir.'/draft-provider-cassette.json'];
    }

    protected function tempDirPrefix(): string
    {
        return 'test-controller-draft';
    }

    protected function extraSettingsYaml(): string
    {
        return <<<'YAML'
ai:
    providers:
        selected_provider:
            type: generic
            enabled: true
            base_url: https://selected.invalid/v1
            api: openai-completions
            api_key: dummy
            completions_path: /chat/completions
            supports_completions: true
            supports_thinking_levels: false
            models:
                chosen:
                    context_window: 32768
                    max_tokens: 256
                    input: [text]
                    tool_calling: false
                    reasoning: true
                    thinking_level_map: {high: high}
YAML;
    }

    private function runSignalFixture(string $signal): Process
    {
        $process = new Process([\PHP_BINARY, __DIR__.'/Support/DraftSignalProcess.php', $this->projectDir, $signal], $this->tempDir, array_merge($this->controllerSubprocessEnv(), [
            'APP_ENV' => 'test', 'APP_DEBUG' => '1', 'HATFIELD_CWD' => $this->tempDir, 'HOME' => $this->tempDir,
            'HATFIELD_SESSION_ID' => false, 'HATFIELD_CONTROLLER_TEST_DATABASE_PATH' => $this->tempDir.'/app_test-replay-'.$this->sessionId.'.sqlite',
        ]));
        // Real SIGTERM during postPersist and SIGINT in Revolt must prove persisted
        // draft cleanup in a child: no lower layer proves signal delivery. Child
        // exit synchronizes this test; only the lane's outer cap is a safety cap.
        $this->signalProcess = $process;
        $process->setTimeout(null);
        $process->mustRun();

        return $process;
    }
}
