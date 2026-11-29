<?php

declare(strict_types=1);

namespace Ineersa\HatfieldExt\Hatfield360\Exception;

use Ineersa\HatfieldExt\Hatfield360\MailErrorCodeEnum;

/** Hatfield 360 refused a mail request, or the tool refused it before sending. */
final class MailRefusedException extends \RuntimeException
{
    public function __construct(string $message, public readonly ?MailErrorCodeEnum $errorCode = null)
    {
        parent::__construct($message);
    }
}
