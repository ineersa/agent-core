<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Runtime\Controller\E2E;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Process\Process;

#[Group('controller-replay')]
final class ControllerReplayDraftSelectionTest extends ControllerReplayE2eTestCase
{
    public function testControllerUsesTheDraftSelectionShownInThePickerInsteadOfTheDefault(): void
    {
        $seed = $this->runDraftFixture();
        $draft = json_decode(trim($seed->getOutput()), true, 32, \JSON_THROW_ON_ERROR);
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
    }

    #[TestWith(['SIGTERM'])]
    #[TestWith(['SIGINT'])]
    public function testCatchableSignalDiscardsTheOwnedDraft(string $signal): void
    {
        $fixture = $this->runDraftFixture($signal);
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

    private function runDraftFixture(string ...$args): Process
    {
        $seed = new Process([\PHP_BINARY, __DIR__.'/Support/DraftSessionSeed.php', $this->projectDir, ...$args], $this->tempDir, array_merge($this->controllerSubprocessEnv(), [
            'APP_ENV' => 'test', 'APP_DEBUG' => '1', 'HATFIELD_CWD' => $this->tempDir, 'HOME' => $this->tempDir,
            'HATFIELD_SESSION_ID' => false, 'HATFIELD_CONTROLLER_TEST_DATABASE_PATH' => $this->tempDir.'/app_test-replay-'.$this->sessionId.'.sqlite',
        ]));
        $seed->setTimeout(8);
        $seed->mustRun();

        return $seed;
    }
}
