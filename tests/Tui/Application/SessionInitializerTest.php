<?php

declare(strict_types=1);

namespace Ineersa\Tui\Tests\Application;

use Ineersa\CodingAgent\Runtime\Contract\StartRunRequest;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlockKindEnum;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use Ineersa\Tui\Application\SessionInitializer;
use Ineersa\Tui\Runtime\TuiSessionState;
use PHPUnit\Framework\Attributes\TestWith;

final class SessionInitializerTest extends IsolatedKernelTestCase
{
    private SessionInitializer $sessionInit;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sessionInit = self::getContainer()->get(SessionInitializer::class);
    }

    public function testResumeWaitsForOwnerTransferWithoutChangingTheDurableCursor(): void
    {
        $state = new TuiSessionState('42', true);
        $state->lastSeq = 7;
        $blocks = $this->sessionInit->buildInitialTranscript($state);
        $this->assertFalse($state->sessionReady);
        $this->assertSame(7, $state->lastSeq);
        $this->assertSame('Restoring session...', $blocks[0]->text);
        $this->assertSame(0, $blocks[0]->seq);
        $this->assertTrue($blocks[0]->streaming, 'The bootstrap placeholder must remain in the live region.');
    }

    public function testBuildInitialTranscriptFreshSessionReturnsWelcome(): void
    {
        // Fresh session does not call projector, but PHPUnit
        // expects mock expectations on setUp-managed mocks.

        $state = new TuiSessionState('test-fresh', false);
        $blocks = $this->sessionInit->buildInitialTranscript($state);

        $this->assertCount(1, $blocks);
        $this->assertSame(TranscriptBlockKindEnum::System, $blocks[0]->kind);
        $this->assertStringContainsString('Welcome to Hatfield', $blocks[0]->text);
    }

    public function testInitializeDraftAllocatesIdleSession(): void
    {
        $state = $this->sessionInit->initializeDraft();
        $this->assertTrue(ctype_digit($state->sessionId));
        $this->assertTrue($state->draft);
        $this->assertFalse($state->resuming);
        $this->assertNull($state->request);
        $this->assertNull($state->handle);
    }

    /** @param class-string<\Throwable> $exception */
    #[TestWith(['llama_cpp_test/missing', null, \RuntimeException::class, 'Model "llama_cpp_test/missing" is not available.'])]
    #[TestWith([null, 'invalid', \InvalidArgumentException::class, 'Invalid reasoning level "invalid". Valid levels: '])]
    public function testInvalidPromptSelectionFailsBeforeAllocatingASession(?string $model, ?string $reasoning, string $exception, string $message): void
    {
        $store = self::getContainer()->get(HatfieldSessionStore::class);
        $before = $store->listSessions();
        $this->expectException($exception);
        $this->expectExceptionMessage($message);
        try {
            $this->sessionInit->initialize(request: new StartRunRequest('hello', model: $model, reasoning: $reasoning));
        } finally {
            $this->assertSame($before, $store->listSessions());
        }
    }

    public function testVanishedResumeTargetDoesNotAllocateAnotherSession(): void
    {
        $store = self::getContainer()->get(HatfieldSessionStore::class);
        $id = $store->createSession('to delete');
        $store->deleteSession($id);
        $before = $store->listSessions();
        try {
            $this->sessionInit->initialize($id);
            $this->fail('Vanished session was accepted');
        } catch (\RuntimeException $e) {
            $this->assertSame('Session not found: '.$id, $e->getMessage());
        }
        $this->assertSame($before, $store->listSessions());
    }

    public function testDraftRetainsNonSelectionStartOptions(): void
    {
        $state = $this->sessionInit->initializeDraft(new StartRunRequest('', cwd: '/example', options: ['example' => true], reasoning: 'off'));
        $this->assertSame('/example', $state->request?->cwd);
        $this->assertSame(['example' => true], $state->request?->options);
        $this->assertNull($state->request?->reasoning);
    }

    public function testTemporaryIsFlaggedOnTheDraftStateAndItsRow(): void
    {
        $store = self::getContainer()->get(HatfieldSessionStore::class);

        $state = $this->sessionInit->initializeDraft(temporary: true);

        $this->assertTrue($state->temporary);
        $this->assertTrue($state->draft);
        $this->assertTrue($store->findSession($state->sessionId)->temporary);
        $this->assertFalse($this->sessionInit->initializeDraft()->temporary, 'An ordinary draft stays ordinary');
    }

    public function testTemporaryPromptStartCreatesTheSessionWithTheFlag(): void
    {
        $store = self::getContainer()->get(HatfieldSessionStore::class);

        $state = $this->sessionInit->initialize('', new StartRunRequest(prompt: 'do it'), temporary: true);

        $this->assertTrue($state->temporary);
        $this->assertSame($state->sessionId, $state->request?->runId);
        $this->assertTrue($store->findSession($state->sessionId)->temporary);
    }

    public function testTemporaryFlagIsIgnoredWhenResuming(): void
    {
        $store = self::getContainer()->get(HatfieldSessionStore::class);
        $id = $store->createSession('kept');

        $state = $this->sessionInit->initialize($id, temporary: true);

        $this->assertFalse($state->temporary, 'The flag belongs to the session, never to the caller');
    }

    public function testBuildInitialTranscriptForDraftReturnsWelcome(): void
    {
        // Draft sessions never enter the replay path, so projector is unused.

        $state = $this->sessionInit->initializeDraft();
        $blocks = $this->sessionInit->buildInitialTranscript($state);

        $this->assertCount(1, $blocks);
        $this->assertSame(TranscriptBlockKindEnum::System, $blocks[0]->kind);
        $this->assertStringContainsString('Welcome to Hatfield', $blocks[0]->text);
    }
}
