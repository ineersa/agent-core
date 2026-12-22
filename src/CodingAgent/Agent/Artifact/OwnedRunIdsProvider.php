<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Agent\Artifact;

use Ineersa\CodingAgent\Entity\DeferredSubagentChildRepository;

/** A run and every child run below it. */
final readonly class OwnedRunIdsProvider
{
    public function __construct(private DeferredSubagentChildRepository $children)
    {
    }

    /** @return list<string> Includes the owner; duplicate and cyclic edges are visited once. */
    public function forOwner(string $owner): array
    {
        $runs = [$owner];
        for ($index = 0; $index < \count($runs); ++$index) {
            array_push($runs, ...array_diff($this->children->findChildRunIds($runs[$index]), $runs));
        }
        sort($runs, \SORT_STRING);

        return $runs;
    }
}
