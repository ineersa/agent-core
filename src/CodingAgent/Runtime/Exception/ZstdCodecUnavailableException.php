<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Runtime\Exception;

use Symfony\Component\Messenger\Exception\RuntimeException;

/**
 * A queued llm delivery is zstd-compressed, but this PHP runtime lacks the zstd extension.
 *
 * Deliberately not a Messenger decoding failure: the delivery must stay queued, unsettled.
 */
final class ZstdCodecUnavailableException extends RuntimeException
{
    public const string MESSAGE = 'Queued model requests are zstd-compressed, but this PHP runtime lacks the zstd extension. They stay queued; resume this session with a PHP runtime that provides zstd, such as the native Hatfield build.';

    public function __construct()
    {
        parent::__construct(self::MESSAGE);
    }
}
