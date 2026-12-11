<?php

declare(strict_types=1);

namespace Ineersa\HatfieldExt\Hatfield360;

/** Error codes from failed app requests, with the app channel's explanations. */
enum MailErrorCodeEnum: string
{
    case UnknownRecipient = 'unknown-recipient';
    case Self = 'self';
    case MailboxFull = 'mailbox-full';
    case Invalid = 'invalid';
    case RateLimited = 'rate-limited';
    case LeadClosed = 'lead-closed';
    case NotALead = 'not-a-lead';
    case WorkersOff = 'workers-off';
    case CapReached = 'cap-reached';
    case NoSession = 'no-session';
    case UnknownProvider = 'unknown-provider';
    case UnknownFolder = 'unknown-folder';
    case UnknownWorker = 'unknown-worker';
    case NotYourWorker = 'not-your-worker';
    case NotWorking = 'not-working';
    case Pinned = 'pinned';
    case LaunchFailed = 'launch-failed';
    case UnknownSession = 'unknown-session';
    case SessionElsewhere = 'session-elsewhere';
    case SessionOpen = 'session-open';
    case SessionClosedWorker = 'session-closed-worker';
    case SessionOtherLead = 'session-other-lead';
    case OwnershipConflict = 'ownership-conflict';

    public function description(): string
    {
        return match ($this) {
            self::UnknownRecipient => 'No peer you can see has that name. Run list_peers to see the names.',
            self::Self => 'That name is you.',
            self::MailboxFull => "That peer's mailbox is full: it has 100 unread messages.",
            self::Invalid => 'The request was refused: text and prompts must be non-empty, and model and reasoning plain names.',
            self::RateLimited => 'Refused: you sent that peer more than 30 messages in 10 minutes. Stop and check whether you are in a loop.',
            self::LeadClosed => "Your lead's pane is closed, so the message can't be delivered or copied to it. It reaches the lead again once the user resumes the lead's conversation.",
            self::NotALead => 'Workers cannot start, resume, stop, close or read workers.',
            self::WorkersOff => 'Workers are turned off in Hatfield 360 Settings.',
            self::CapReached => 'You have as many open workers as Settings allows. Close one with close_worker first.',
            self::NoSession => "Your session hasn't reported to Hatfield 360 yet. Try again after your current turn.",
            self::UnknownProvider => 'The provider must be "claude", "hatfield" or "agy".',
            self::UnknownFolder => 'That is not a folder of the open workspace. Run list_peers to see the folders you can use.',
            self::UnknownWorker => 'You have no worker by that name. Run list_peers with show "all" to see your open and closed workers.',
            self::NotYourWorker => 'That peer is not one of your workers.',
            self::NotWorking => 'That worker is not working, so there is no turn to stop.',
            self::Pinned => 'The user pinned that worker, so it stays open.',
            self::LaunchFailed => 'Hatfield 360 could not open the worker pane.',
            self::UnknownSession => 'No saved conversation from the last 14 days has that session ID. Run list_peers with show "recent" to see the ones you can open.',
            self::SessionElsewhere => 'That conversation was saved with another provider or in another folder. Pass the provider and folder list_peers with show "recent" shows for it.',
            self::SessionOpen => "That conversation is open in a pane now, so it can't be opened as a worker. Message that peer instead, or ask the user to close its pane.",
            self::SessionClosedWorker => 'That conversation is one of your closed workers. Reopen it with resume_worker; list_peers with show "closed" shows its name.',
            self::SessionOtherLead => "That conversation is another lead's worker, so you can't open it.",
            self::OwnershipConflict => "This conversation's workers belong to another live lead. Your existing worker group remains owned by this pane; resume its conversation to use those tools.",
        };
    }
}
