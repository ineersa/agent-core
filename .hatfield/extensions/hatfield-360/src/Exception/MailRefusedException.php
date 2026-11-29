<?php

declare(strict_types=1);

namespace Ineersa\HatfieldExt\Hatfield360\Exception;

/** Hatfield 360 refused a mail request, or the tool refused it before sending. */
final class MailRefusedException extends \RuntimeException
{
}
