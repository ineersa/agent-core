<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Agent\Artifact;

/**
 * Derives the model-facing `agent_id` of a child, such as `otter-4821`.
 *
 * The handle is a function of the parent run ID and the child's position in
 * that parent's append-only registry, so it is never stored. The position maps
 * to `(offset + STRIDE * position) mod capacity`, a bijection because STRIDE is
 * a prime that divides neither 10000 nor the animal count. Every position below
 * capacity therefore has its own handle within one parent, finished children
 * included. Handles are parent-local: another parent may use the same string.
 *
 * ANIMALS, its order, STRIDE and the offset derivation are frozen. Changing any
 * of them renames every existing child.
 */
final class AgentIdFactory
{
    public const string PATTERN = '/^[a-z]+-[0-9]{4}$/D';
    /** PATTERN for JSON Schema. Symfony derives none from a regex with modifiers and would emit `pattern: null`. */
    public const string SCHEMA_PATTERN = '^[a-z]+-[0-9]{4}$';
    public const string SCHEMA_DESCRIPTION = 'The child\'s agent_id from its launch, background or completion result, e.g. otter-4821.';
    public const string INVALID_MESSAGE = 'agent_id must be an animal name, a hyphen and four digits, e.g. otter-4821.';

    private const int STRIDE = 7919;
    private const int NUMBERS = 10_000;

    private const array ANIMALS = [
        'ant', 'badger', 'bat', 'bear', 'beaver', 'bison', 'boar', 'bobcat',
        'camel', 'caribou', 'cheetah', 'cobra', 'condor', 'cougar', 'coyote', 'crane',
        'crow', 'deer', 'dingo', 'dolphin', 'eagle', 'eel', 'elk', 'falcon',
        'ferret', 'finch', 'fox', 'gazelle', 'gecko', 'gibbon', 'goose', 'gopher',
        'heron', 'hippo', 'ibex', 'ibis', 'jackal', 'jaguar', 'koala', 'lemur',
        'leopard', 'lion', 'llama', 'lynx', 'magpie', 'marmot', 'mink', 'moose',
        'newt', 'ocelot', 'orca', 'osprey', 'otter', 'owl', 'panda', 'puffin',
        'quail', 'raven', 'salmon', 'seal', 'shark', 'sloth', 'swan', 'tiger',
    ];

    public function capacity(): int
    {
        return \count(self::ANIMALS) * self::NUMBERS;
    }

    public function forPosition(string $parentRunId, int $position): string
    {
        $capacity = $this->capacity();
        if ($position < 0 || $position >= $capacity) {
            throw new \OverflowException(\sprintf('Parent run "%s" has no agent_id left for child position %d.', $parentRunId, $position));
        }
        $offset = hexdec(substr(hash('sha256', $parentRunId), 0, 12)) % $capacity;
        $value = ($offset + self::STRIDE * $position) % $capacity;

        return \sprintf('%s-%04d', self::ANIMALS[intdiv($value, self::NUMBERS)], $value % self::NUMBERS);
    }

    /**
     * Index one parent's registry entries, in registry order, by their agent_id.
     *
     * @param list<AgentArtifactEntryDTO> $entries
     *
     * @return array<string, AgentArtifactEntryDTO>
     */
    public function index(string $parentRunId, array $entries): array
    {
        $index = [];
        foreach ($entries as $position => $entry) {
            $index[$this->forPosition($parentRunId, $position)] = $entry;
        }

        return $index;
    }
}
