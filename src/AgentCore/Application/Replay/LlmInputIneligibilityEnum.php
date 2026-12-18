<?php

declare(strict_types=1);

namespace Ineersa\AgentCore\Application\Replay;

/**
 * Why a prepared LLM input cannot be rebuilt exactly from canonical records.
 * Such input keeps its full ExecuteLlmStep delivery.
 */
enum LlmInputIneligibilityEnum: string
{
    /** Objects other than arrays (stdClass, enums, JsonSerializable) decode as arrays or strings. */
    case NonArrayObject = 'non_array_object';
    /** Canonical message timestamps keep whole seconds only. */
    case SubsecondTimestamp = 'subsecond_timestamp';
    /** Resources, closures and other values have no canonical encoding. */
    case UnsupportedValue = 'unsupported_value';
}
