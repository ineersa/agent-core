<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Acp;

use HelgeSverre\Toon\Toon;

/**
 * Whether a tool result is the refusal of the tool call it answers.
 *
 * A hook that refuses a call does not fail it: it answers the call with a result that says so in one field,
 * `denied`, which it writes as TOON or, where it set the result as an array, as JSON. The runtime reports such a
 * call as a completed execution. Over ACP its status is `failed`, while its content stays the refusal as written:
 * the reason and the message are the agent's to read, and are never replaced.
 *
 * The field alone is not a refusal. A call may well answer with a document that carries it, such as a file it read;
 * a refusal also says why, and every writer of the field writes the reason or the message beside it.
 */
final class AcpRefusedResultDetector
{
    private function __construct()
    {
    }

    public static function isRefused(string $result): bool
    {
        // Both writings of the field contain its name: nothing else needs decoding.
        if (!str_contains($result, 'denied')) {
            return false;
        }

        $decoded = json_decode($result, true);
        if (!\is_array($decoded) && Toon::validate($result)) {
            $decoded = Toon::decode($result);
        }

        if (!\is_array($decoded) || true !== ($decoded['denied'] ?? false)) {
            return false;
        }

        return \is_string($decoded['reason'] ?? null) || \is_string($decoded['message'] ?? null);
    }
}
