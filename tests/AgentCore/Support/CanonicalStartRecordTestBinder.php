<?php

declare(strict_types=1);

namespace Ineersa\AgentCore\Tests\Support;

use Ineersa\AgentCore\Contract\CanonicalStartRecordBoundEffectInterface;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Symfony\Component\Messenger\Envelope;

/**
 * Binds start-record effects in test stores the way the canonical journal does:
 * to the persisted record they match, with the end offset of that record in a
 * notional archive of JSON lines.
 */
final class CanonicalStartRecordTestBinder
{
    /**
     * @param array<string, mixed> $work
     * @param list<RunEvent>       $persisted
     *
     * @return array<string, mixed>
     */
    public static function bind(array $work, array $persisted, int $archiveBytes = 0): array
    {
        foreach (['effects', 'post_commit_effects'] as $list) {
            foreach ($work[$list] ?? [] as $index => $effect) {
                $message = $effect instanceof Envelope ? $effect->getMessage() : $effect;
                if (!$message instanceof CanonicalStartRecordBoundEffectInterface || $message->isBoundToCanonicalStartRecord()) {
                    continue;
                }
                $end = $archiveBytes;
                $bound = null;
                foreach ($persisted as $event) {
                    $record = ['run_id' => $event->runId, 'seq' => $event->seq, 'turn_no' => $event->turnNo, 'type' => $event->type, 'payload' => $event->payload];
                    $end += \strlen(json_encode($record, \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION)) + 1;
                    if ($message->isCanonicalStartRecord($record)) {
                        $bound = $message->bindCanonicalStartRecord($event->seq, $end);
                        break;
                    }
                }
                if (null === $bound) {
                    throw new \RuntimeException('Prepared effect has no matching staged start record.');
                }
                $work[$list][$index] = $effect instanceof Envelope ? new Envelope($bound, array_merge(...array_values($effect->all()))) : $bound;
            }
        }

        return $work;
    }
}
