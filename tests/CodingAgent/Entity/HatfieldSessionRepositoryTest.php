<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Entity;

use Ineersa\CodingAgent\Entity\HatfieldSessionRepository;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;

final class HatfieldSessionRepositoryTest extends IsolatedKernelTestCase
{
    public function testCatalogPageLimitsRowsInNativeOrder(): void
    {
        $store = self::getContainer()->get(HatfieldSessionStore::class);
        $repository = self::getContainer()->get(HatfieldSessionRepository::class);
        $store->createSession('one');
        $store->createSession('two');
        $store->createSession('three');

        $all = $repository->findForCatalog();
        $this->assertCount(3, $all);
        $this->assertSame([$all[1]], $repository->findForCatalog(limit: 1, offset: 1));
    }

    public function testFractionalBoundsCompareAgainstWholeSecondActivity(): void
    {
        $store = self::getContainer()->get(HatfieldSessionStore::class);
        $repository = self::getContainer()->get(HatfieldSessionRepository::class);
        $at = new \DateTimeImmutable('2026-06-10 12:00:00');
        $originalClock = Clock::get();
        try {
            Clock::set(new MockClock($at));
            $id = $store->createSession('fractional bounds');
        } finally {
            Clock::set($originalClock);
        }

        $fractional = $at->modify('+1 microsecond');
        $this->assertSame([], $repository->findForCatalog(since: $fractional));
        $this->assertSame([(int) $id], array_column($repository->findForCatalog(until: $fractional), 'id'));
    }

    public function testTemporarySessionsStayOutOfListingsAndKeepTheirRelationship(): void
    {
        $store = self::getContainer()->get(HatfieldSessionStore::class);
        $repository = self::getContainer()->get(HatfieldSessionRepository::class);
        $kept = $store->createSession('kept');
        // Newest: it would lead the catalog if the temporary flag were ignored.
        $temporary = $store->createSession('hidden', temporary: true);

        $this->assertSame([(int) $kept], array_column($repository->findForCatalog(), 'id'));
        $this->assertSame([], array_column($repository->findForCompletion($temporary, 10), 'session_id'));
        $this->assertSame(['parent_run_id' => null, 'temporary' => true], $repository->findRelationship($temporary));
        $this->assertSame(['parent_run_id' => null, 'temporary' => false], $repository->findRelationship($kept));
        $this->assertNull($repository->findRelationship('not-a-session'));
    }

    public function testRetentionCandidatesAreOnlyTemporarySessionsUpdatedBeforeTheBound(): void
    {
        $store = self::getContainer()->get(HatfieldSessionStore::class);
        $repository = self::getContainer()->get(HatfieldSessionRepository::class);
        $at = new \DateTimeImmutable('2026-12-01 12:00:00');
        $originalClock = Clock::get();
        try {
            Clock::set(new MockClock($at->modify('-25 hours')));
            $expiredTemporary = $store->createSession('expired temporary', temporary: true);
            $expiredDraft = $store->createSession(draft: true, temporary: true);
            $store->createSession('expired kept');
            $expiredChild = $store->createSession('expired kept child');
            $store->updateMetadata($expiredChild, ['parent_id' => $expiredTemporary]);
            Clock::set(new MockClock($at->modify('-1 hour')));
            $store->createSession('fresh temporary', temporary: true);
        } finally {
            Clock::set($originalClock);
        }

        $ids = static fn (array $rows): array => array_map(static fn (array $row): string => (string) $row['id'], $rows);
        $cutoff = $at->modify('-1 day');

        $this->assertSame([$expiredTemporary, $expiredDraft, $expiredChild], $ids($repository->findTemporaryUpdatedBefore($cutoff, 10)));
        $this->assertSame([], $repository->findTemporaryUpdatedBefore($at->modify('-26 hours'), 10));
        $this->assertSame([$expiredTemporary], $ids($repository->findTemporaryUpdatedBefore($cutoff, 1)));

        // The deletion-boundary recheck answers with the same rule, for one session.
        $this->assertTrue($repository->isTemporaryUpdatedBefore((int) $expiredTemporary, $cutoff));
        $this->assertFalse($repository->isTemporaryUpdatedBefore((int) $expiredChild, $at->modify('-25 hours')));
        $this->assertFalse($repository->isTemporaryUpdatedBefore(999999999, $cutoff));
    }
}
