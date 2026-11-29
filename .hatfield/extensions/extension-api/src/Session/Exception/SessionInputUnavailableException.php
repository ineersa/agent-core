<?php

declare(strict_types=1);

namespace Ineersa\Hatfield\ExtensionApi\Session\Exception;

/**
 * The selected session cannot take a message now: none is selected, its agent
 * run has not started, or a cancellation is in progress. Retry after a later
 * session event.
 */
final class SessionInputUnavailableException extends \RuntimeException
{
}
