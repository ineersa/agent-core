<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Extension\Builtin\Scheduling;

use Ineersa\CodingAgent\Extension\Builtin\Scheduling\SchedulingExtension;
use Ineersa\CodingAgent\Extension\Builtin\Scheduling\SessionScheduleRepository;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\Hatfield\ExtensionApi\ExtensionApiInterface;
use Ineersa\Hatfield\ExtensionApi\Lifecycle\AfterSessionStartHookContextDTO;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolInvocationContextDTO;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolRegistrationDTO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * Thesis: the `schedule` tool stores a compact interval (`30s`, `1m`, `2h`) as the long form it
 * stands for, so its receipt, the shared store a reload reads, and the recurring job it yields are
 * those of the long form. Any other input, malformed or zero, reaches the interval validation
 * unchanged, and nothing is stored.
 */
final class SchedulingExtensionTest extends TestCase
{
    private const string RUN = 'schedule-run';

    private string $dir;
    private SchedulingExtension $extension;
    private ToolRegistrationDTO $tool;

    protected function setUp(): void
    {
        $this->dir = TestDirectoryIsolation::createProjectTempDir('scheduling-extension');
        $api = $this->createStub(ExtensionApiInterface::class);
        $api->method('getCwd')->willReturn($this->dir);
        $api->method('registerTool')->willReturnCallback(function (ToolRegistrationDTO $tool): void {
            $this->tool = $tool;
        });
        $this->extension = new SchedulingExtension();
        $this->extension->register($api);
        $this->extension->onAfterSessionStart(new AfterSessionStartHookContextDTO(self::RUN));
    }

    protected function tearDown(): void
    {
        TestDirectoryIsolation::removeDirectory($this->dir);
    }

    /** @return iterable<string, array{string, string, int}> */
    public static function compactIntervals(): iterable
    {
        yield 'seconds' => ['30s', '30 seconds', 30];
        yield 'one second' => ['1s', '1 second', 1];
        yield 'minutes' => ['5m', '5 minutes', 300];
        yield 'one minute' => ['1m', '1 minute', 60];
        yield 'hours' => ['2h', '2 hours', 7200];
        yield 'one hour' => ['1h', '1 hour', 3600];
    }

    #[DataProvider('compactIntervals')]
    public function testACompactIntervalIsStoredAndReportedAsItsLongForm(string $compact, string $long, int $seconds): void
    {
        // A lifetime of two intervals, so the first occurrence precedes expiry for every unit.
        $receipt = $this->create($compact, $seconds * 2);
        $this->assertCount(1, $receipt['schedules']);
        $schedule = $receipt['schedules'][0];
        $this->assertSame(['id', 'tool', 'arguments', 'every', 'next', 'expires_at'], array_keys($schedule));
        $this->assertSame($long, $schedule['every']);
        // As a reload or another reader finds it: in the shared store, not only in the receipt.
        $stored = $this->repository()->all(self::RUN);
        $this->assertSame([$schedule['id']], array_keys($stored));
        $this->assertSame($long, $stored[$schedule['id']]->every);
        $this->assertSame(['command' => 'echo tick'], $stored[$schedule['id']]->arguments);
        $this->assertSame($schedule['expires_at'], $stored[$schedule['id']]->expiresAt?->format(\DateTimeInterface::ATOM));
        // The first recurring occurrence: seconds, minutes or hours later, as the unit says, not months.
        $next = new \DateTimeImmutable($schedule['next']);
        $this->assertGreaterThan($stored[$schedule['id']]->createdAt->modify('+'.($seconds - 1).' seconds'), $next);
        $this->assertLessThanOrEqual($stored[$schedule['id']]->createdAt->modify('+'.($seconds + 1).' seconds'), $next);
        $jobs = iterator_to_array($this->extension->jobs(self::RUN), false);
        $this->assertCount(1, $jobs);
        $this->assertSame($long, $jobs[0]->every);
    }

    /** @return iterable<string, array{string, string}> */
    public static function zeroIntervals(): iterable
    {
        yield 'zero seconds' => ['0s', '0 seconds'];
        yield 'zero minutes, leading zeros' => ['00m', '00 minutes'];
    }

    #[DataProvider('zeroIntervals')]
    public function testAZeroCompactIntervalIsRejectedAsItsLongFormIs(string $compact, string $long): void
    {
        foreach ([$compact, $long] as $every) {
            try {
                $this->create($every);
                $this->fail('A zero interval must be refused.');
            } catch (ValidationFailedException $exception) {
                $this->assertCount(1, $exception->getViolations());
                $this->assertSame('[every]', $exception->getViolations()->get(0)->getPropertyPath());
                $this->assertSame('The "$interval" argument must be greater than zero.', $exception->getViolations()->get(0)->getMessage());
            }
        }
        $this->assertSame([], $this->repository()->all(self::RUN));
        $this->assertSame([], iterator_to_array($this->extension->jobs(self::RUN), false));
    }

    /** @return iterable<string, array{string}> */
    public static function malformedIntervals(): iterable
    {
        foreach (['1.5h', '1hr', '1M', '-1m', '1 s', '10 m', "1h\n", '1h30m', '1w', '1d', 'h', 's'] as $every) {
            yield $every => [$every];
        }
    }

    #[DataProvider('malformedIntervals')]
    public function testAMalformedCompactIntervalIsRejectedNotCoerced(string $every): void
    {
        try {
            $this->create($every);
            $this->fail('A malformed interval must be refused.');
        } catch (ValidationFailedException $exception) {
            $this->assertCount(1, $exception->getViolations());
            $this->assertSame('[every]', $exception->getViolations()->get(0)->getPropertyPath());
            // The interval parser's own message, with the input as given.
            $this->assertStringStartsWith('Invalid interval "'.$every.'": ', $exception->getViolations()->get(0)->getMessage());
        }
        $this->assertSame([], $this->repository()->all(self::RUN));
    }

    public function testAnOutOfRangeCompactIntervalBehavesAsItsLongForm(): void
    {
        // Beyond the trigger's horizon either way: accepted, with no next run, exactly as the long form.
        $compact = $this->create('999999999h')['schedules'][0];
        $long = $this->create('999999999 hours')['schedules'][1];
        $this->assertSame('999999999 hours', $compact['every']);
        $this->assertSame([null, null], [$compact['next'], $long['next']]);
    }

    public function testTheSchemaOffersTheCompactForm(): void
    {
        $this->assertSame('schedule', $this->tool->name);
        $this->assertSame('Duration: human-readable (5 minutes), ISO 8601 (PT5M) or compact (5m, 30s, 2h); required for create.', $this->tool->parametersJsonSchema['properties']['every']['description']);
        $this->assertSame('string', $this->tool->parametersJsonSchema['properties']['every']['type']);
    }

    /**
     * @return array{schedules: list<array{id: string, tool: string, arguments: array<string, mixed>, every: string, next: string|null, expires_at: string|null}>}
     */
    private function create(string $every, ?int $forSeconds = null): array
    {
        return ($this->extension)([
            'action' => 'create', 'tool' => 'bash', 'arguments' => ['command' => 'echo tick'], 'every' => $every,
            ...(null === $forSeconds ? [] : ['for_seconds' => $forSeconds]),
        ], new ToolInvocationContextDTO(self::RUN));
    }

    private function repository(): SessionScheduleRepository
    {
        return new SessionScheduleRepository(new FilesystemAdapter('session-schedules', 0, $this->dir.'/.hatfield/cache'), new LockFactory(new FlockStore()));
    }
}
