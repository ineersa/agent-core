<?php

declare(strict_types=1);

namespace Ineersa\AgentCore\Contract\Exception;

/**
 * The referenced LLM input cannot be rebuilt exactly: it is missing, altered,
 * ambiguous, corrupt or of an unsupported version. Retrying cannot help, so the
 * step fails without a provider call. Any other resolver exception is transient.
 */
final class LlmInputReferenceRefusedException extends \RuntimeException
{
}
