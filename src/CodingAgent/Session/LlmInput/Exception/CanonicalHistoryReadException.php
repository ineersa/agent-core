<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Session\LlmInput\Exception;

/**
 * Reading the committed archive failed, or it was replaced while an LLM input
 * was replayed. Transient: a retry of the same reference reads it again.
 */
final class CanonicalHistoryReadException extends \RuntimeException
{
}
