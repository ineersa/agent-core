<?php

declare(strict_types=1);

namespace Ineersa\HatfieldExt\Hatfield360;

/** Error codes the app returns in a failed send result. */
enum MailErrorCodeEnum: string
{
    case UnknownRecipient = 'unknown-recipient';
    case Self = 'self';
    case MailboxFull = 'mailbox-full';
    case Invalid = 'invalid';

    public function description(): string
    {
        return match ($this) {
            self::UnknownRecipient => 'No open agent has that name. Run list_agents to see the names.',
            self::Self => 'That name is you.',
            self::MailboxFull => "That agent's mailbox is full: it has 100 unread messages.",
            self::Invalid => 'The message was refused: it must be non-empty text.',
        };
    }
}
