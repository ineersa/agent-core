<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Session;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Ineersa\AgentCore\Contract\CommandStoreInterface;
use Ineersa\AgentCore\Contract\Tool\ToolBatchStoreInterface;
use Ineersa\AgentCore\Domain\Command\PendingCommand;
use Ineersa\AgentCore\Domain\Coordination\DTO\VerifiedTransitionDTO;
use Ineersa\AgentCore\Domain\Coordination\RegisterToolBatchDTO;
use Ineersa\AgentCore\Domain\Message\ExecuteToolCall;
use Ineersa\CodingAgent\Agent\Artifact\AgentArtifactRegistry;
use Ineersa\CodingAgent\Agent\Artifact\AgentChildRunDirectory;
use Ineersa\CodingAgent\Config\AppConfig;
use Ineersa\CodingAgent\Entity\DeferredSubagentBatch;
use Ineersa\CodingAgent\Entity\DeferredSubagentChild;
use Ineersa\CodingAgent\Entity\ToolBatchSchedule;
use Ineersa\CodingAgent\Session\Event\ControllerSessionShutdownEvent;
use Ineersa\CodingAgent\Session\Event\SessionDeletedEvent;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Session\SessionToolPayloadStore;
use Ineersa\CodingAgent\Session\ToolBatchRunStoragePathsInterface;
use Ineersa\CodingAgent\Tests\Support\ChildRunFixture;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use Ineersa\CodingAgent\Tool\OutputCap;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

final class HatfieldSessionStoreTest extends IsolatedKernelTestCase
{
    private HatfieldSessionStore $store;

    protected function setUp(): void
    {
        parent::setUp();

        /** @var HatfieldSessionStore $store */
        $store = self::getContainer()->get(HatfieldSessionStore::class);
        $this->store = $store;
    }

    public function testDraftDiscardDoesNotNotifyPublicDeletionSubscribers(): void
    {
        $draft = $this->store->createSession(draft: true);
        $ordinary = $this->store->createSession('ordinary');
        $dispatcher = self::getContainer()->get('event_dispatcher');
        $seen = [];
        $listener = static function (SessionDeletedEvent $event) use (&$seen): void { $seen[] = $event->runId; };
        $dispatcher->addListener(SessionDeletedEvent::class, $listener);
        try {
            $this->store->deleteDraft($draft);
            $this->assertNull($this->store->findSession($draft));
            $this->assertSame([], $seen);
            $this->store->deleteSession($ordinary);
            $this->assertSame([$ordinary], $seen);
        } finally {
            $dispatcher->removeListener(SessionDeletedEvent::class, $listener);
        }
    }

    public function testDeletionPublishesFreshIdentityOnlyAfterLocalRemoval(): void
    {
        $id = $this->store->createSession('Delete hook');
        $entity = $this->store->findSession($id);
        $this->assertNotNull($entity);
        $entity->cwd = '/stale/target';
        $entity->parentId = null;
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->flush();
        // Simulate another process committing identity changes while the TUI
        // retains its managed copy; deletion must capture the committed row.
        $entityManager->getConnection()->executeStatement(
            'UPDATE hatfield_session SET cwd = ?, parent_id = ? WHERE id = ?',
            ['/captured/target', 'parent', (int) $id],
        );
        $this->assertSame('/stale/target', $entity->cwd);
        $this->assertNull($entity->parentId);
        $directory = $this->store->resolveSessionsBasePath().'/'.$id;
        $seen = new \ArrayObject();
        $listener = function (SessionDeletedEvent $event) use ($directory, $seen): void {
            self::assertFalse($this->store->exists($event->runId));
            self::assertDirectoryDoesNotExist($directory);
            $seen[] = [$event->runId, $event->cwd, $event->parentRunId];
        };
        $dispatcher = self::getContainer()->get(EventDispatcherInterface::class);
        $dispatcher->addListener(SessionDeletedEvent::class, $listener);
        try {
            $dispatcher->dispatch(new ControllerSessionShutdownEvent($id));
            $this->assertCount(0, $seen);
            $this->store->deleteSession('00'.$id);
            $this->assertSame([[$id, '/captured/target', 'parent']], $seen->getArrayCopy());
            try {
                $this->store->deleteSession($id);
                $this->fail('Missing deletion must fail');
            } catch (\RuntimeException) {
                $this->assertCount(1, $seen);
            }
        } finally {
            $dispatcher->removeListener(SessionDeletedEvent::class, $listener);
        }
    }

    public function testTheDeletionOfAnIsolatedSessionIsToldToNoExtensionButShutsItsSessionDown(): void
    {
        $id = $this->store->createSession('Isolated', temporary: true);
        // Written by another process, as the ACP process writes it: the flag is read from the committed row.
        self::getContainer()->get(EntityManagerInterface::class)->getConnection()->executeStatement(
            'UPDATE hatfield_session SET client_system_prompt = ?, client_system_prompt_override = 1 WHERE id = ?',
            ['Alone.', (int) $id],
        );
        $seen = new \ArrayObject();
        $deleted = static function (SessionDeletedEvent $event) use ($seen): void {
            $seen[] = 'deleted '.$event->runId;
        };
        $shutdown = static function (ControllerSessionShutdownEvent $event) use ($seen): void {
            $seen[] = 'shutdown '.$event->sessionId;
        };
        $dispatcher = self::getContainer()->get(EventDispatcherInterface::class);
        $dispatcher->addListener(SessionDeletedEvent::class, $deleted);
        $dispatcher->addListener(ControllerSessionShutdownEvent::class, $shutdown);
        try {
            $this->store->deleteSession($id);
        } finally {
            $dispatcher->removeListener(SessionDeletedEvent::class, $deleted);
            $dispatcher->removeListener(ControllerSessionShutdownEvent::class, $shutdown);
        }

        $this->assertFalse($this->store->exists($id));
        $this->assertDirectoryDoesNotExist($this->store->resolveSessionsBasePath().'/'.$id);
        $this->assertSame(['shutdown '.$id], $seen->getArrayCopy());
    }

    public function testFailedLocalDeletionNeverPublishesDeletion(): void
    {
        $id = $this->store->createSession('Rollback hook');
        $dispatcher = self::getContainer()->get(EventDispatcherInterface::class);
        $seen = [];
        $listener = static function (SessionDeletedEvent $event) use (&$seen): void { $seen[] = $event; };
        $failure = static function (): void { throw new \RuntimeException('rollback'); };
        $dispatcher->addListener(SessionDeletedEvent::class, $listener);
        $dispatcher->addListener(ControllerSessionShutdownEvent::class, $failure, -8192);
        try {
            foreach ([$id, 'invalid'] as $target) {
                try {
                    $this->store->deleteSession($target);
                    $this->fail('Deletion must fail');
                } catch (\RuntimeException) {
                    $this->assertSame([], $seen);
                }
            }
            $this->assertTrue($this->store->exists($id));
            $this->assertDirectoryExists($this->store->resolveSessionsBasePath().'/'.$id);
        } finally {
            $dispatcher->removeListener(SessionDeletedEvent::class, $listener);
            $dispatcher->removeListener(ControllerSessionShutdownEvent::class, $failure);
        }
    }

    public function testFilesystemRemovalFailureDoesNotPublishDeletion(): void
    {
        if (0 === posix_geteuid()) {
            $this->markTestSkipped('Root bypasses the filesystem permission contract.');
        }
        $id = $this->store->createSession('Filesystem failure');
        $directory = $this->store->resolveSessionsBasePath().'/'.$id;
        $this->assertSame($directory, realpath($directory));
        $this->assertFalse(is_link($directory));
        // Only this isolated session directory is made non-writable. A child
        // prevents rmdir from succeeding without unlink permission inside it.
        file_put_contents($directory.'/blocked', 'fixture');
        chmod($directory, 0o500);
        // Prevent Symfony's atomic top-level rename so the owned target remains
        // addressable for permission restoration even when unlink fails.
        $base = \dirname($directory);
        $baseMode = fileperms($base) & 0o777;
        chmod($base, 0o500);
        $dispatcher = self::getContainer()->get(EventDispatcherInterface::class);
        $seen = new \ArrayObject();
        $listener = static function (SessionDeletedEvent $event) use ($seen): void { $seen[] = $event; };
        $dispatcher->addListener(SessionDeletedEvent::class, $listener);
        try {
            try {
                $this->store->deleteSession($id);
                $this->fail('Filesystem deletion must fail.');
            } catch (IOException) {
                $this->assertCount(0, $seen);
            }
        } finally {
            chmod($base, $baseMode);
            chmod($directory, 0o700);
            $dispatcher->removeListener(SessionDeletedEvent::class, $listener);
        }
    }

    public function testCatalogAndExistenceReadsDoNotPopulateTheIdentityMap(): void
    {
        $id = $this->store->createSession('Snapshot catalog');
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        for ($round = 0; $round < 128; ++$round) {
            $sessions = $this->store->listSessions();
            $this->assertContains($id, array_column($sessions, 'sessionId'));
            $this->assertTrue($this->store->exists($id));
            $this->assertSame([], $entityManager->getUnitOfWork()->getIdentityMap());
        }
    }

    public function testDraftsStayHiddenUntilPromotedAndOnlyDraftsCanBeDiscarded(): void
    {
        $discard = $this->store->createSession(draft: true);
        $promote = $this->store->createSession(draft: true);
        $this->assertTrue($this->store->findSession($discard)?->draft);
        $this->assertNotContains($discard, array_column($this->store->listSessions(), 'sessionId'));
        $this->assertNotContains($promote, array_column($this->store->listCompletionSessions($promote, 10), 'sessionId'));

        $this->store->deleteDraft($discard);
        $this->store->deleteDraft($discard);
        $this->assertNull($this->store->findSession($discard));
        $this->assertDirectoryDoesNotExist($this->store->resolveSessionsBasePath().'/'.$discard);

        $this->store->promoteDraft($promote, 'First prompt');
        $this->store->deleteDraft($promote);
        $this->assertFalse($this->store->findSession($promote)?->draft);
        $this->assertContains($promote, array_column($this->store->listSessions(), 'sessionId'));
        $this->assertContains($promote, array_column($this->store->listCompletionSessions($promote, 10), 'sessionId'));
    }

    public function testTemporarySessionsAreMarkedHiddenAndNeverResumable(): void
    {
        $temporary = $this->store->createSession('secret', temporary: true);
        $kept = $this->store->createSession('kept');

        $this->assertTrue($this->store->findSession($temporary)->temporary);
        $this->assertFalse($this->store->findSession($kept)->temporary);
        $this->assertTrue($this->store->exists($temporary), 'A live temporary session still owns its row');
        $this->assertFalse($this->store->isResumable($temporary));
        $this->assertTrue($this->store->isResumable($kept));
        $this->assertSame([$kept], array_column($this->store->listSessions(), 'sessionId'));
        $this->assertSame([$kept], array_column($this->store->listCompletionSessions('', 10), 'sessionId'));
    }

    public function testTemporaryDraftStaysTemporaryAfterPromotion(): void
    {
        $temporary = $this->store->createSession(draft: true, temporary: true);

        $this->store->promoteDraft($temporary, 'First prompt');

        $session = $this->store->findSession($temporary);
        $this->assertFalse($session->draft);
        $this->assertTrue($session->temporary);
        $this->assertFalse($this->store->isResumable($temporary));
        $this->assertNotContains($temporary, array_column($this->store->listSessions(), 'sessionId'));
    }

    public function testChildInheritsTheTemporaryStatusOfItsParent(): void
    {
        $parent = $this->store->createSession('temporary parent', temporary: true);
        $child = $this->store->createSession('child');
        $keptParent = $this->store->createSession('kept parent');
        $keptChild = $this->store->createSession('kept child');

        $this->store->updateMetadata($child, ['parent_id' => $parent]);
        $this->store->updateMetadata($keptChild, ['parent_id' => $keptParent]);
        $this->store->updateMetadata($keptChild, ['name' => 'renamed']);

        $this->assertTrue($this->store->findSession($child)->temporary);
        $this->assertFalse($this->store->findSession($keptChild)->temporary);
    }

    public function testDeletingATemporarySessionTakesTheOrdinaryDeletionPath(): void
    {
        $temporary = $this->store->createSession('secret', temporary: true);
        $dispatcher = self::getContainer()->get('event_dispatcher');
        $seen = [];
        $listener = static function (SessionDeletedEvent $event) use (&$seen): void { $seen[] = $event->runId; };
        $dispatcher->addListener(SessionDeletedEvent::class, $listener);
        try {
            $this->store->deleteSession($temporary);

            $this->assertSame([$temporary], $seen, 'Other extensions hold per-session data and must be told');
        } finally {
            $dispatcher->removeListener(SessionDeletedEvent::class, $listener);
        }
        $this->assertNull($this->store->findSession($temporary));
        $this->assertDirectoryDoesNotExist($this->store->resolveSessionsBasePath().'/'.$temporary);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testOnlyDeletingATemporarySessionRemovesItsScratchDirectory(bool $temporary): void
    {
        $id = $this->store->createSession('scratch', temporary: $temporary);
        $scratch = $this->store->resolveScratchDirectory($id);
        // The QA run's TMPDIR scope, never the user's temp directory.
        $this->assertStringStartsWith((string) getenv('HATFIELD_QA_RUN_ID').'-', basename(\dirname($scratch)));
        (new Filesystem())->dumpFile($scratch.'/kept.txt', 'kept');
        try {
            $this->store->deleteSession($id);

            $this->assertSame(!$temporary, is_file($scratch.'/kept.txt'));
        } finally {
            (new Filesystem())->remove($scratch);
        }
    }

    public function testReadOnlyScratchContentsDoNotBlockTemporarySessionDeletion(): void
    {
        $id = $this->store->createSession('read-only scratch', temporary: true);
        $scratch = $this->store->resolveScratchDirectory($id);
        $outside = TestDirectoryIsolation::createProjectTempDir('scratch-outside', 0o750);
        (new Filesystem())->dumpFile($scratch.'/locked/inner/file.txt', 'kept');
        symlink($outside, $scratch.'/locked/outside');
        chmod($scratch.'/locked/inner', 0o500);
        chmod($scratch.'/locked', 0o500);
        try {
            $this->store->deleteSession($id);

            $this->assertNull($this->store->findSession($id));
            $this->assertFileDoesNotExist($scratch);
            $this->assertSame(0o750, fileperms($outside) & 0o777, 'A link inside the scratch directory is not followed');
        } finally {
            if (is_dir($scratch)) {
                (new Filesystem())->chmod($scratch, 0o700, 0o000, true);
                (new Filesystem())->remove($scratch);
            }
            TestDirectoryIsolation::removeDirectory($outside);
        }
    }

    public function testATemporarySessionLeavesARefusedScratchPathAlone(): void
    {
        $id = $this->store->createSession('scratch link', temporary: true);
        $scratch = $this->store->resolveScratchDirectory($id);
        $target = TestDirectoryIsolation::createProjectTempDir('scratch-link-target');
        try {
            symlink($target, $scratch);

            $this->store->deleteSession($id);

            $this->assertNull($this->store->findSession($id));
            $this->assertTrue(is_link($scratch));
            $this->assertDirectoryExists($target);
        } finally {
            (new Filesystem())->remove($scratch);
            TestDirectoryIsolation::removeDirectory($target);
        }
    }

    public function testTemporarySessionFilesGoBeforeItsRowSoAFailedRemovalKeepsTheRow(): void
    {
        if (0 === posix_geteuid()) {
            $this->markTestSkipped('Root bypasses the filesystem permission contract.');
        }
        $id = $this->store->createSession('Temporary', temporary: true);
        $directory = $this->store->resolveSessionsBasePath().'/'.$id;
        // Same permission contract as the kept-session case above.
        file_put_contents($directory.'/blocked', 'fixture');
        chmod($directory, 0o500);
        $base = \dirname($directory);
        $baseMode = fileperms($base) & 0o777;
        chmod($base, 0o500);
        try {
            try {
                $this->store->deleteSession($id);
                $this->fail('Filesystem deletion must fail.');
            } catch (IOException) {
                // The row is the only record that this session is temporary.
                $this->assertTrue($this->store->exists($id), 'A failed removal keeps the row for the retention to retry');
            }
        } finally {
            chmod($base, $baseMode);
            chmod($directory, 0o700);
        }
    }

    public function testDiscardingAPromotedTemporaryDraftKeepsItsRowAndFiles(): void
    {
        $id = $this->store->createSession(draft: true, temporary: true);
        $this->store->promoteDraft($id, 'First prompt');
        $directory = $this->store->resolveSessionsBasePath().'/'.$id;

        $this->store->deleteDraft($id);

        $this->assertFileExists($directory.'/events.jsonl', 'A stale draft discard must not touch a promoted session');
        $this->assertTrue($this->store->findSession($id)->temporary);
    }

    public function testCreateSessionCreatesDirectoryAndMetadata(): void
    {
        $sessionId = $this->store->createSession('Hello');

        // ID is a numeric string from DB auto-increment.
        $this->assertNotEmpty($sessionId);
        $this->assertMatchesRegularExpression('/^\d+$/', $sessionId);

        // Directory exists
        $sessionPath = $this->store->resolveSessionsBasePath().'/'.$sessionId;
        $this->assertDirectoryExists($sessionPath);

        // Metadata lives in the DB, not as metadata.yaml
        $this->assertFileDoesNotExist($sessionPath.'/metadata.yaml');
        $session = $this->store->findSession($sessionId);
        $this->assertNotNull($session);
        $this->assertSame($sessionId, (string) $session->id, 'public session_id and run_id both derive from DB auto-increment id');
        $this->assertNull($session->parentId, 'parent_id must be null for new sessions');
        $this->assertNull($session->rootId, 'root_id must be null for new sessions');
        $this->assertSame('Hello', $session->prompt);
        $this->assertInstanceOf(\DateTimeImmutable::class, $session->createdAt);
        // Name is always present as a non-empty string.

        $this->assertSame('Hello', $session->name);

        $this->assertTrue(Uuid::isValid($session->providerCacheKey));
        $this->assertInstanceOf(UuidV7::class, Uuid::fromString($session->providerCacheKey));

        $sessionAgain = $this->store->findSession($sessionId);
        $this->assertNotNull($sessionAgain);
        $this->assertSame($session->providerCacheKey, $sessionAgain->providerCacheKey);

        // Core files created (no metadata.yaml)
        $this->assertFileDoesNotExist($sessionPath.'/state.json');
        $this->assertFileExists($sessionPath.'/events.jsonl');
        $this->assertFileDoesNotExist($sessionPath.'/transcript.jsonl');
        $this->assertFileDoesNotExist($sessionPath.'/idempotency.jsonl');
    }

    public function testModelMetadataSnapshotsStayFreshWithoutManagedAliases(): void
    {
        $id = $this->store->createSession('Model metadata snapshot');
        $this->store->updateMetadata($id, ['model' => 'test/model', 'reasoning' => 'medium']);
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        for ($round = 0; $round < 300; ++$round) {
            $metadata = $this->store->findModelMetadata($id);
            $this->assertNotNull($metadata);
            $this->assertSame('test/model', $metadata->model);
            $this->assertSame('medium', $metadata->reasoning);
            $this->assertNotEmpty($metadata->providerCacheKey);
            $this->assertSame([], $entityManager->getUnitOfWork()->getIdentityMap());
        }
        $alias = $this->store->findSession($id);
        $entityManager->getConnection()->executeStatement('UPDATE hatfield_session SET reasoning = ? WHERE id = ?', ['high', (int) $id]);
        $this->assertSame('high', $this->store->findModelMetadata($id)?->reasoning);
        $this->assertSame('medium', $alias?->reasoning);
        $this->assertNull($this->store->findModelMetadata('child-run'));
        $this->assertNull($this->store->findModelMetadata('2147483647'));
    }

    public function testClientSystemPromptIsStoredByMetadataAndReadOutsideTheIdentityMap(): void
    {
        $id = $this->store->createSession('Client system prompt');
        $this->assertNull($this->store->findClientSystemPrompt($id));

        $this->store->updateMetadata($id, ['client_system_prompt' => "Answer in French.\nKeep it short."]);

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();

        $alias = $this->store->findSession($id);
        $this->assertSame("Answer in French.\nKeep it short.", $this->store->findClientSystemPrompt($id));
        $this->assertNotSame([], $entityManager->getUnitOfWork()->getIdentityMap(), 'The alias is managed; the finder must not depend on it.');
        $entityManager->clear();
        $this->assertSame("Answer in French.\nKeep it short.", $this->store->findClientSystemPrompt($id));
        $this->assertSame([], $entityManager->getUnitOfWork()->getIdentityMap());

        // Another process's write, made behind a managed alias, is what the controller reads when it attaches.
        $entityManager->getConnection()->executeStatement(
            'UPDATE hatfield_session SET client_system_prompt = NULL WHERE id = ?',
            [(int) $id],
        );
        $this->assertNull($this->store->findClientSystemPrompt($id));
        $this->assertSame("Answer in French.\nKeep it short.", $alias?->clientSystemPrompt);
        $this->assertSame([], $entityManager->getUnitOfWork()->getIdentityMap());

        // The empty string is no client text.
        $this->store->updateMetadata($id, ['client_system_prompt' => '']);
        $this->assertNull($this->store->findClientSystemPrompt($id));
        $this->assertNull($this->store->findClientSystemPrompt('child-run'));
    }

    public function testASessionIsIsolatedOnlyWhenItsClientTextWasStoredInOverrideModeAndTheFlagIsReadOutsideTheIdentityMap(): void
    {
        $appended = $this->store->createSession('Appended');
        $this->store->updateMetadata($appended, ['client_system_prompt' => 'After the agent prompt.', 'client_system_prompt_override' => false]);
        $isolated = $this->store->createSession('Isolated');
        $this->store->updateMetadata($isolated, ['client_system_prompt' => 'Alone.', 'client_system_prompt_override' => true]);

        $plain = $this->store->createSession('Plain');

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        $this->assertFalse($this->store->isIsolated($plain));
        $this->assertFalse($this->store->isIsolated($appended));
        $this->assertTrue($this->store->isIsolated($isolated));
        $this->assertSame('Alone.', $this->store->findClientSystemPrompt($isolated));
        $this->assertSame([], $entityManager->getUnitOfWork()->getIdentityMap());
        // A child run and an unknown session are not isolated sessions.
        $this->assertFalse($this->store->isIsolated('child-run'));
        $this->assertFalse($this->store->isIsolated('2147483647'));
    }

    public function testExistsReturnsFalseForMissingSession(): void
    {
        $this->assertFalse($this->store->exists('nonexistent-session-id'));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testDeleteSessionRemovesDbRowAndDirectory(bool $temporary): void
    {
        // A temporary root's files go before its row, so the permanent-deletion
        // dispatch must still find the child registry inside those files.
        $sessionId = $this->store->createSession('delete-me', temporary: $temporary);
        $sessionPath = $this->store->resolveSessionsBasePath().'/'.$sessionId;
        $this->assertTrue($this->store->exists($sessionId));
        $this->assertDirectoryExists($sessionPath);

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $commands = self::getContainer()->get(CommandStoreInterface::class);
        $childRunId = 'delete-child-'.$sessionId;
        $grandchildRunId = 'delete-grandchild-'.$sessionId;
        $forkRunId = 'delete-fork-'.$sessionId;
        $nestedForkRunId = 'delete-nested-fork-'.$sessionId;
        $nestedDeferredRunId = 'delete-nested-deferred-'.$sessionId;
        $artifacts = self::getContainer()->get(AgentArtifactRegistry::class);
        $artifacts->create($sessionId, 'ordinary-fork', $forkRunId, 'fork');
        $artifacts->create($childRunId, 'nested-fork', $nestedForkRunId, 'fork');
        foreach ([[$sessionId, $childRunId], [$childRunId, $grandchildRunId], [$forkRunId, $nestedDeferredRunId]] as [$parentRunId, $childId]) {
            $batch = new DeferredSubagentBatch();
            $batch->lifecycleId = Uuid::v7()->toRfc4122();
            $batch->parentRunId = $parentRunId;
            $batch->parentToolCallId = 'delete-tool';
            $entityManager->persist($batch);
            $child = new DeferredSubagentChild();
            $child->batchLifecycleId = $batch->lifecycleId;
            $child->childRunId = $childId;
            $child->launchModel = 'test/model';
            $child->launchReasoning = 'none';
            $entityManager->persist($child);
        }
        $runs = [$sessionId, $childRunId, $grandchildRunId, $forkRunId, $nestedForkRunId, $nestedDeferredRunId, 'foreign-run'];
        foreach ($runs as $runId) {
            $commands->enqueue(new PendingCommand($runId, 'continue', 'pending'));
            $schedule = new ToolBatchSchedule();
            $schedule->runId = $runId;
            $schedule->stepId = 'pending-step';
            $entityManager->persist($schedule);
        }
        $entityManager->flush();

        // Ordinary shutdown retains pending work, including nested child runs.
        self::getContainer()->get(EventDispatcherInterface::class)->dispatch(new ControllerSessionShutdownEvent($sessionId));
        foreach ($runs as $runId) {
            $this->assertSame(1, $commands->countPending($runId));
            $this->assertSame(1, $entityManager->getRepository(ToolBatchSchedule::class)->count(['runId' => $runId]));
        }

        $this->store->deleteSession('00'.$sessionId);

        $this->assertFalse($this->store->exists($sessionId));
        $this->assertNull($this->store->findSession($sessionId));
        $this->assertDirectoryDoesNotExist($sessionPath);
        foreach ($runs as $runId) {
            $expected = 'foreign-run' === $runId ? 1 : 0;
            $this->assertSame($expected, $commands->countPending($runId));
            $this->assertSame($expected, $entityManager->getRepository(ToolBatchSchedule::class)->count(['runId' => $runId]));
        }
    }

    public function testPublicationBlocksDeletionBeforeItsSqlTransaction(): void
    {
        $container = self::getContainer();
        $run = $this->store->createSession('storage barrier');
        $connection = $container->get(Connection::class);
        $depth = $connection->getTransactionNestingLevel();
        $realFactory = $container->get(LockFactory::class);
        $factory = $this->createMock(LockFactory::class);
        $factory->expects($this->once())->method('createLock')->willReturnCallback(function (string $resource, ?float $ttl, bool $autoRelease) use ($realFactory, $connection, $depth): never {
            $this->assertSame($depth, $connection->getTransactionNestingLevel(), 'Deletion acquires storage before beginning its SQL transaction.');
            $this->assertFalse($realFactory->createLock($resource, $ttl, $autoRelease)->acquire(false), 'An independent deletion owner sees the actual publication lock.');
            throw new \RuntimeException('publication barrier');
        });
        $deleter = new HatfieldSessionStore($container->get(AppConfig::class), $container->get(EntityManagerInterface::class), $container->get(EventDispatcherInterface::class), $factory);
        $payloads = $container->get(SessionToolPayloadStore::class);
        $payloads->withStorage($run, function () use ($run, $payloads, $deleter): void {
            $payloads->publish(new ExecuteToolCall($run, 1, 'step', 1, 'key', 'call', 'bash', [], 0));
            try {
                $deleter->deleteSession($run);
                $this->fail('Deletion cannot cross a live publication guard.');
            } catch (\RuntimeException $exception) {
                $this->assertSame('publication barrier', $exception->getMessage());
            }
        });
        $this->assertTrue($this->store->exists($run));
        $this->store->deleteSession($run);
        $this->assertDirectoryDoesNotExist($this->store->resolveSessionsBasePath().'/'.$run);
    }

    public function testHeldPublicationAuthoritySurvivesRollbackButNotCommittedReentrantDeletion(): void
    {
        $run = $this->store->createSession('reentrant deletion');
        $payloads = self::getContainer()->get(SessionToolPayloadStore::class);
        $dispatcher = self::getContainer()->get(EventDispatcherInterface::class);
        $failure = static function (): void { throw new \RuntimeException('rollback deletion'); };
        $payloads->withStorage($run, function () use ($run, $payloads, $dispatcher, $failure): void {
            $dispatcher->addListener(ControllerSessionShutdownEvent::class, $failure, -8192);
            try {
                $this->store->deleteSession($run);
                $this->fail('Deletion must roll back.');
            } catch (\RuntimeException $exception) {
                $this->assertSame('rollback deletion', $exception->getMessage());
            } finally {
                $dispatcher->removeListener(ControllerSessionShutdownEvent::class, $failure);
            }
            $call = new ExecuteToolCall($run, 1, 'step', 1, 'key', 'call', 'echo', [], 0);
            $this->assertSame('call', $payloads->publish($call)->toolCallId);
            $this->store->deleteSession($run);
            try {
                $payloads->publish($call);
                $this->fail('Committed deletion must invalidate the held publication scope.');
            } catch (\RuntimeException $exception) {
                $this->assertStringContainsString('not found', $exception->getMessage());
            }
        });
        $this->assertDirectoryDoesNotExist($this->store->resolveSessionsBasePath().'/'.$run);
    }

    public function testSqlDeletionFailureRetainsParentAndChildPayloadsUntilSuccessfulDeletion(): void
    {
        $container = self::getContainer();
        $connection = $container->get(Connection::class);
        $owner = $this->store->createSession('rollback owner');
        $foreign = $this->store->createSession('foreign owner');
        $child = 'payload-child-'.$owner;
        $grandchild = 'payload-grandchild-'.$owner;
        $entry = ChildRunFixture::create($container, $owner, 'payload-child', $child, 'fork');
        $container->get(AgentChildRunDirectory::class)->register($entry);
        $nested = ChildRunFixture::create($container, $child, 'payload-grandchild', $grandchild, 'fork');
        $container->get(AgentChildRunDirectory::class)->register($nested);
        $batches = $container->get(ToolBatchStoreInterface::class);
        $payloads = $container->get(SessionToolPayloadStore::class);
        $paths = $container->get(ToolBatchRunStoragePathsInterface::class);
        $files = [];
        $scoped = [];
        $calls = [];
        foreach ([$owner, $child, $grandchild, $foreign] as $run) {
            $call = new ExecuteToolCall($run, 1, 'tools', 1, 'key', 'call', 'echo', ['text' => $run], 0);
            $scoped[$run] = $payloads->forRun($run);
            $calls[$run] = $call;
            $register = new RegisterToolBatchDTO($run, 1, 'tools', [$call], ['call' => 0], [], ['call' => true]);
            $apply = $batches->prepareChanges([$register], new VerifiedTransitionDTO('register', $run));
            $connection->transactional($apply);
            $connection->insert('run_transition', ['run_id' => $run, 'transition_id' => 'last']);
            $reference = $payloads->publish($call);
            $files[$run] = \dirname($paths->resolveToolBatchesDirectory($run)).'/tool-payloads/'.hash('sha256', 'call').'/'.$reference->sha256.'.json';
            $this->assertFileExists($files[$run]);
        }
        $ownerDirectory = $this->store->resolveSessionsBasePath().'/'.$owner;
        $this->assertStringStartsWith($ownerDirectory.'/artifacts/agents/payload-child/', $files[$child]);
        // Nested artifact registries are parent-run scoped, not all beneath the
        // numeric owner directory. Removing only that tree misses this body.
        $this->assertStringStartsWith($this->store->resolveSessionsBasePath().'/'.$child.'/artifacts/agents/payload-grandchild/', $files[$grandchild]);
        $dispatcher = $container->get(EventDispatcherInterface::class);
        $failure = function (ControllerSessionShutdownEvent $event) use ($connection, $owner, $child, $grandchild, $foreign): void {
            if (!$event->permanentDeletion || $event->sessionId !== $owner) {
                return;
            }
            // The high-priority listener has already deleted these scopes. A
            // genuine later SQL constraint failure must roll those deletes back.
            foreach ([$owner, $child, $grandchild] as $run) {
                $this->assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM tool_batch WHERE run_id = ?', [$run]));
            }
            $connection->executeStatement('INSERT INTO tool_batch SELECT * FROM tool_batch WHERE run_id = ?', [$foreign]);
        };
        $dispatcher->addListener(ControllerSessionShutdownEvent::class, $failure, -8192);
        try {
            $this->store->deleteSession($owner);
            $this->fail('Later SQL failure must abort permanent deletion.');
        } catch (UniqueConstraintViolationException $exception) {
            $this->assertStringContainsString('UNIQUE', $exception->getMessage());
        } finally {
            $dispatcher->removeListener(ControllerSessionShutdownEvent::class, $failure);
        }
        $this->assertTrue($this->store->exists($owner));
        foreach ($files as $run => $file) {
            $this->assertFileExists($file);
            $this->assertSame('last', $connection->fetchOne('SELECT transition_id FROM run_transition WHERE run_id = ?', [$run]));
            $this->assertSame((string) $run, $scoped[$run]->read($scoped[$run]->publish($calls[$run]))->runId(), 'Rollback retains cached writer authority.');
            $this->assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM tool_batch WHERE run_id = ?', [(string) $run]));
            $this->assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM tool_batch_call WHERE run_id = ?', [(string) $run]));
        }
        $this->store->deleteSession($owner);
        $this->assertFalse($this->store->exists($owner));
        foreach ([$owner, $child, $grandchild] as $run) {
            $this->assertFalse($connection->fetchOne('SELECT transition_id FROM run_transition WHERE run_id = ?', [$run]));
            foreach ([static fn () => $scoped[$run]->publish($calls[$run]), static fn () => $scoped[$run]->saveAttachment($run, 'call', static fn ($handle) => fwrite($handle, 'late'))] as $write) {
                try {
                    $write();
                    $this->fail('Deleted owner must refuse cached root and descendant writers.');
                } catch (\RuntimeException $exception) {
                    $this->assertStringContainsString('not found', $exception->getMessage());
                }
            }
            $this->assertFileDoesNotExist($files[$run]);
        }
        $this->assertDirectoryDoesNotExist($ownerDirectory);
        $this->assertFileDoesNotExist($files[$owner]);
        $this->assertFileDoesNotExist($files[$child]);
        $this->assertFileDoesNotExist($files[$grandchild]);
        $this->assertFileExists($files[$foreign]);
        $this->assertTrue($this->store->exists($foreign));
        foreach ([$owner, $child, $grandchild] as $run) {
            $this->assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM tool_batch_call WHERE run_id = ?', [$run]));
        }
        $this->assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM tool_batch_call WHERE run_id = ?', [$foreign]));
    }

    public function testDeleteSessionCleansParentAndChildOutputCapScopesThroughTheContainerLifecycleListener(): void
    {
        $sessionId = $this->store->createSession('delete-output-cap');
        $childRunId = 'child-output-cap-'.$sessionId;
        ChildRunFixture::create(static::getContainer(),
            $sessionId,
            'output-cap-child-'.$sessionId,
            $childRunId,
            'scout',
        );
        $outputCap = static::getContainer()->get(OutputCap::class);
        $parentPath = $outputCap->persist('parent output', $sessionId);
        $childPath = $outputCap->persist('child output', $childRunId);

        $this->store->deleteSession($sessionId);

        $this->assertFileDoesNotExist($parentPath);
        $this->assertFileDoesNotExist($childPath);
    }

    public function testDeleteSessionThrowsForMissingSessionWithoutCleaningForeignOutputCapScope(): void
    {
        $outputCap = static::getContainer()->get(OutputCap::class);
        $foreignPath = $outputCap->persist('foreign output', 'foreign-run');

        try {
            $this->store->deleteSession('999999999');
            $this->fail('Expected missing session deletion to throw.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Session "999999999" not found.', $exception->getMessage());
        }

        $this->assertFileExists($foreignPath);
    }

    public function testFindSessionReturnsNullForMissingSession(): void
    {
        $this->assertNull($this->store->findSession('nonexistent-session-id'));
    }

    public function testFindSessionDoesNotCoerceUuidPrefixToNumericSessionId(): void
    {
        $sessionId = $this->store->createSession('seed-uuid-coercion');
        // A UUID-like string that begins with the real session digits would
        // coerce via (int) to that same primary key. The store must reject it.
        $uuidWithNumericPrefix = $sessionId.'d451a76-e371-5ece-b9ca-8769167d85e4';
        $this->assertSame((int) $sessionId, (int) $uuidWithNumericPrefix);
        $this->assertNull($this->store->findSession($uuidWithNumericPrefix));
        $this->assertFalse($this->store->exists($uuidWithNumericPrefix));
    }

    public function testUpdateMetadataMergesFields(): void
    {
        $sessionId = $this->store->createSession();

        $this->store->updateMetadata($sessionId, [
            'run_id' => 'run-456', // ignored — run_id always equals session_id
            'model' => 'deepseek-v4',
        ]);

        $session = $this->store->findSession($sessionId);
        $this->assertNotNull($session);
        $this->assertSame($sessionId, (string) $session->id, 'run_id always equals session_id (id from DB)');
        $this->assertSame('deepseek-v4', $session->model);

        $this->assertInstanceOf(\DateTimeImmutable::class, $session->updatedAt);
    }

    public function testCreateSessionReturnsAutoIncrementIds(): void
    {
        // Creates two sessions; DB auto-increment ensures distinct numeric IDs.
        $id1 = $this->store->createSession('session one');
        $id2 = $this->store->createSession('session two');

        $this->assertNotSame($id1, $id2);
        $this->assertMatchesRegularExpression('/^\d+$/', $id1);
        $this->assertMatchesRegularExpression('/^\d+$/', $id2);

        $this->assertDirectoryExists($this->store->resolveSessionsBasePath().'/'.$id1);
        $this->assertDirectoryExists($this->store->resolveSessionsBasePath().'/'.$id2);

        $session1 = $this->store->findSession($id1);
        $this->assertNotNull($session1);
        $this->assertSame('session one', $session1->prompt);
        // Name is derived from prompt
        $this->assertSame('session one', $session1->name);

        $session2 = $this->store->findSession($id2);
        $this->assertNotNull($session2);
        $this->assertSame('session two', $session2->prompt);
        $this->assertSame('session two', $session2->name);
    }

    public function testResolveSessionsBasePath(): void
    {
        $basePath = $this->store->resolveSessionsBasePath();
        $this->assertNotEmpty($basePath);

        // The resolved base path must match what createSession uses
        $sessionId = $this->store->createSession();
        $expectedSessionDir = $basePath.'/'.$sessionId;
        $this->assertDirectoryExists($expectedSessionDir);
    }

    // ── Session name generation ───────────────────────────────────────────

    public function testCreateSessionGeneratesNameFromPrompt(): void
    {
        $sessionId = $this->store->createSession('Write a README');

        $session = $this->store->findSession($sessionId);
        $this->assertNotNull($session);

        $this->assertSame('Write a README', $session->name);
    }

    public function testCreateSessionGeneratesNameFromLongMultilinePrompt(): void
    {
        // Prompt with newlines, tabs, and excessive internal whitespace
        $prompt = "Write\ta comprehensive\n\nREADME   for the   project";
        $sessionId = $this->store->createSession($prompt);

        $session = $this->store->findSession($sessionId);
        $this->assertNotNull($session);
        // Internal whitespace collapsed to single spaces.
        $this->assertSame(
            'Write a comprehensive README for the project',
            $session->name,
        );
    }

    public function testCreateSessionTruncatesLongPromptName(): void
    {
        // 250 'x' chars — name must be ≤ 200. No ellipsis; plain truncation.
        $longPrompt = str_repeat('x', 250);
        $sessionId = $this->store->createSession($longPrompt);

        $session = $this->store->findSession($sessionId);
        $this->assertNotNull($session);
        $this->assertLessThanOrEqual(200, mb_strlen($session->name));
        $this->assertStringStartsWith('x', $session->name);
        // Truncated with no ellipsis — name is exactly 200 chars.
        $this->assertSame(200, mb_strlen($session->name));
    }

    public function testCreateSessionGeneratesFallbackNameForEmptyPrompt(): void
    {
        $sessionId = $this->store->createSession('');

        $session = $this->store->findSession($sessionId);
        $this->assertNotNull($session);
        $this->assertSame('Session', $session->name);
    }

    public function testCreateSessionGeneratesFallbackNameForWhitespaceOnlyPrompt(): void
    {
        $sessionId = $this->store->createSession("  \n\t  ");

        $session = $this->store->findSession($sessionId);
        $this->assertNotNull($session);
        $this->assertSame('Session', $session->name);
    }

    // ── Session name update (rename / clear) ──────────────────────────────

    public function testUpdateMetadataSetsAndReturnsName(): void
    {
        $sessionId = $this->store->createSession('test');

        $this->store->updateMetadata($sessionId, ['name' => 'My Session']);
        $session = $this->store->findSession($sessionId);
        $this->assertNotNull($session);
        $this->assertSame('My Session', $session->name);
    }

    public function testUpdateMetadataTrimsAndCollapsesName(): void
    {
        $sessionId = $this->store->createSession('test');

        $this->store->updateMetadata($sessionId, ['name' => "  Padded\n\tMultiline  Name  "]);
        $session = $this->store->findSession($sessionId);
        $this->assertNotNull($session);
        // Whitespace trimmed and internal whitespace collapsed to single spaces.
        $this->assertSame('Padded Multiline Name', $session->name);
    }

    public function testUpdateMetadataTruncatesLongName(): void
    {
        $sessionId = $this->store->createSession('test');
        $longName = str_repeat('y', 250);

        $this->store->updateMetadata($sessionId, ['name' => $longName]);
        $session = $this->store->findSession($sessionId);
        $this->assertNotNull($session);
        $this->assertSame(200, mb_strlen($session->name));
        $this->assertStringStartsWith('y', $session->name);
        // No ellipsis suffix.
        $this->assertStringEndsWith('y', $session->name);
    }

    public function testUpdateMetadataFallsBackForEmptyName(): void
    {
        $sessionId = $this->store->createSession('test');

        // Set a name first, then clear via empty string.
        $this->store->updateMetadata($sessionId, ['name' => 'Will Clear']);
        $session = $this->store->findSession($sessionId);
        $this->assertNotNull($session);
        $this->assertSame('Will Clear', $session->name);

        $this->store->updateMetadata($sessionId, ['name' => '']);
        $session = $this->store->findSession($sessionId);
        // Name stays non-null; falls back to deterministic 'Session'.
        $this->assertSame('Session', $session->name);
    }

    public function testUpdateMetadataFallsBackForNullName(): void
    {
        $sessionId = $this->store->createSession('test');

        $this->store->updateMetadata($sessionId, ['name' => 'To Be Nulled']);
        $session = $this->store->findSession($sessionId);
        $this->assertNotNull($session);
        $this->assertSame('To Be Nulled', $session->name);

        $this->store->updateMetadata($sessionId, ['name' => null]);
        $session = $this->store->findSession($sessionId);
        // Null → deterministic non-null fallback.
        $this->assertSame('Session', $session->name);
    }

    public function testUpdateMetadataFallsBackForNonStringName(): void
    {
        $sessionId = $this->store->createSession('test');

        $this->store->updateMetadata($sessionId, ['name' => 123]);
        $session = $this->store->findSession($sessionId);
        $this->assertNotNull($session);
        $this->assertSame('Session', $session->name);
    }

    public function testUpdateMetadataFallsBackForWhitespaceOnlyName(): void
    {
        $sessionId = $this->store->createSession('test');

        $this->store->updateMetadata($sessionId, ['name' => 'Named']);
        $session = $this->store->findSession($sessionId);
        $this->assertNotNull($session);
        $this->assertSame('Named', $session->name);

        $this->store->updateMetadata($sessionId, ['name' => '   ']);
        $session = $this->store->findSession($sessionId);
        // Whitespace-only → deterministic fallback, never null.
        $this->assertSame('Session', $session->name);
    }

    public function testUpdateMetadataIgnoresUnknownKeys(): void
    {
        $sessionId = $this->store->createSession('test');

        $this->store->updateMetadata($sessionId, ['random_unknown_key' => 'value']);
        $session = $this->store->findSession($sessionId);
        $this->assertNotNull($session);
        $this->assertFalse(property_exists($session, 'random_unknown_key'));
    }

    // ── Session listing / catalog ─────────────────────────────────────────

    public function testListSessionsReturnsAllSessionsDefaultOrder(): void
    {
        $originalClock = Clock::get();
        try {
            Clock::set(new MockClock(new \DateTimeImmutable('2026-06-10 12:00:00')));
            $id1 = $this->store->createSession('first session');

            Clock::set(new MockClock(new \DateTimeImmutable('2026-06-10 12:00:05')));
            $id2 = $this->store->createSession('second session');

            $list = $this->store->listSessions();
            $this->assertCount(2, $list);

            // All sessions returned, sorted by updated_at DESC — most recent first.
            $this->assertSame($id2, $list[0]['sessionId']);
            $this->assertSame($id1, $list[1]['sessionId']);
        } finally {
            Clock::set($originalClock);
        }
    }

    public function testListSessionsReturnsAllSessionsNoLimit(): void
    {
        // Create multiple sessions and verify all are returned;
        // the catalog query no longer applies a max-result cap.
        $ids = [];
        for ($i = 0; $i < 3; ++$i) {
            $ids[] = $this->store->createSession("session {$i}");
        }

        $list = $this->store->listSessions();
        $this->assertCount(3, $list);
        // Verify IDs match — all sessions returned.
        $returnedIds = array_column($list, 'sessionId');
        sort($ids);
        sort($returnedIds);
        $this->assertSame($ids, $returnedIds);
    }

    public function testListSessionsIncludesExpectedFields(): void
    {
        $this->store->createSession('Hello World');

        $list = $this->store->listSessions();
        $this->assertNotEmpty($list);

        $row = $list[0];

        $this->assertArrayHasKey('sessionId', $row);
        $this->assertArrayHasKey('name', $row);
        $this->assertArrayHasKey('displayTitle', $row);
        $this->assertArrayHasKey('cwd', $row);
        $this->assertArrayHasKey('prompt', $row);
        $this->assertArrayHasKey('promptPreview', $row);
        // Stable picker DTO: model fields are always present (nullable).
        $this->assertArrayHasKey('model', $row);
        $this->assertArrayHasKey('model_provider', $row);
        $this->assertArrayHasKey('model_name', $row);
        $this->assertArrayHasKey('reasoning', $row);
        $this->assertArrayHasKey('created_at', $row);
        $this->assertArrayHasKey('updated_at', $row);

        // Name is always a non-empty string, derived from the prompt.
        $this->assertIsString($row['name']);
        $this->assertSame('Hello World', $row['name']);
        $this->assertSame('Hello World', $row['displayTitle']);
        $this->assertNull($row['model']);
        $this->assertNull($row['model_provider']);
        $this->assertNull($row['model_name']);
        $this->assertNull($row['reasoning']);
        $this->assertSame('Hello World', $row['prompt']);
        $this->assertSame('Hello World', $row['promptPreview']);
    }

    public function testListSessionsEmptyWhenNoSessions(): void
    {
        $list = $this->store->listSessions();
        $this->assertIsArray($list);
        $this->assertEmpty($list);
    }

    // ── Display / catalog row shape ───────────────────────────────────────

    public function testDisplayTitleUsesNameWhenSet(): void
    {
        $sessionId = $this->store->createSession('original prompt');

        $this->store->updateMetadata($sessionId, ['name' => 'Renamed Session']);
        $list = $this->store->listSessions();
        $this->assertNotEmpty($list);

        $row = $this->findRow($list, $sessionId);
        $this->assertSame('Renamed Session', $row['name']);
        $this->assertSame('Renamed Session', $row['displayTitle']);
        $this->assertSame($row['displayTitle'], $this->store->findDisplayTitle($sessionId));
        $this->assertNull($this->store->findDisplayTitle('not-a-session-id'));
        $this->assertSame('original prompt', $row['prompt']);
    }

    public function testDisplayTitleEqualsGeneratedName(): void
    {
        // Name is derived from the prompt; displayTitle equals name since
        // name is guaranteed non-empty.
        $longPrompt = str_repeat('Write a comprehensive README ', 4);
        $this->assertGreaterThan(60, mb_strlen($longPrompt));

        $sessionId = $this->store->createSession($longPrompt);

        $list = $this->store->listSessions();
        $row = $this->findRow($list, $sessionId);

        // name is the prompt truncated to 200 chars (no ellipsis),
        // with whitespace collapsed.
        $this->assertStringStartsWith('Write a comprehensive', $row['name']);
        $this->assertSame($row['name'], $row['displayTitle']);
        // promptPreview is independently truncated to 60 chars + ellipsis.
        $this->assertStringEndsWith('...', $row['promptPreview'] ?? '');
        $this->assertLessThanOrEqual(63, mb_strlen($row['promptPreview'] ?? ''));
        // name is MUCH longer than promptPreview for a long prompt.
        $this->assertGreaterThan(100, mb_strlen($row['name']));
    }

    public function testDisplayTitleForFallbackName(): void
    {
        // Empty prompt → name = 'Session', displayTitle = 'Session'.
        $sessionId = $this->store->createSession('');

        $list = $this->store->listSessions();
        $row = $this->findRow($list, $sessionId);

        $this->assertSame('Session', $row['name']);
        $this->assertSame('Session', $row['displayTitle']);
        $this->assertNull($row['prompt']);
        $this->assertNull($row['promptPreview']);
    }

    public function testListSessionsDoesNotMutateDbName(): void
    {
        $sessionId = $this->store->createSession('test prompt');

        // Load metadata to capture the generated name.
        $session = $this->store->findSession($sessionId);
        $this->assertNotNull($session);
        $originalName = $session->name;

        // Calling listSessions must not change the persisted name.
        $this->store->listSessions();

        $sessionAfter = $this->store->findSession($sessionId);
        $this->assertNotNull($sessionAfter);
        $this->assertSame($originalName, $sessionAfter->name);
    }

    // ── Name with model metadata ──────────────────────────────────────────

    public function testListSessionsIncludesModelFieldsWhenSet(): void
    {
        $sessionId = $this->store->createSession('test');

        $this->store->updateMetadata($sessionId, [
            'model' => 'deepseek/deepseek-v4-pro',
            'model_provider' => 'deepseek',
            'model_name' => 'deepseek-v4-pro',
            'reasoning' => 'high',
        ]);

        $list = $this->store->listSessions();
        $row = $this->findRow($list, $sessionId);

        $this->assertSame('deepseek/deepseek-v4-pro', $row['model'] ?? null);
        $this->assertSame('deepseek', $row['model_provider'] ?? null);
        $this->assertSame('deepseek-v4-pro', $row['model_name'] ?? null);
        $this->assertSame('high', $row['reasoning'] ?? null);
    }

    // ── Helpers ───────────────────────────────────────────────────────────

    /**
     * @param list<array<string, mixed>> $list
     *
     * @return array<string, mixed>
     */
    private function findRow(array $list, string $sessionId): array
    {
        foreach ($list as $row) {
            if (($row['sessionId'] ?? '') === $sessionId) {
                return $row;
            }
        }

        $this->fail("Session {$sessionId} not found in list");
    }
}
