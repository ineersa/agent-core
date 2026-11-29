<?php

declare(strict_types=1);

namespace Ineersa\HatfieldExt\Hatfield360\Exception;

/** The launch has no Hatfield 360 mail socket, or the app cannot be reached. */
final class MailUnavailableException extends \RuntimeException
{
}
