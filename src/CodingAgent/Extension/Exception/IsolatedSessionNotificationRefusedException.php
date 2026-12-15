<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Extension\Exception;

/**
 * An extension asked to notify the owner of an isolated session (an ACP systemPrompt in override mode), whose model
 * receives the client's text and one prompt alone: nothing is delivered.
 */
final class IsolatedSessionNotificationRefusedException extends \RuntimeException
{
}
