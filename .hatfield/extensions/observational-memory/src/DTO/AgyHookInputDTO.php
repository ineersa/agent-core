<?php

declare(strict_types=1);

namespace Ineersa\HatfieldExt\ObservationalMemory\DTO;

use Symfony\Component\Validator\Constraints as Assert;

/** The camelCase fields of AGY's Stop hook input that the observe signal uses. */
final class AgyHookInputDTO
{
    #[Assert\NotBlank]
    #[Assert\Regex('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/')]
    public string $conversationId = '';

    #[Assert\NotBlank]
    #[Assert\Regex('#\A/#')]
    public string $transcriptPath = '';

    #[Assert\NotBlank]
    #[Assert\Regex('#\A/#')]
    public string $cwd = '';

    /** Non-empty and different from conversationId for subagent sessions. */
    public string $rootConversationId = '';
}
