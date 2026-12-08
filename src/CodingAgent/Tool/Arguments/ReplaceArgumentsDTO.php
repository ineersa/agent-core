<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tool\Arguments;

use Ineersa\CodingAgent\Tool\Validation\EditFile\EditFileTarget;
use Symfony\AI\Platform\Contract\JsonSchema\Attribute\Schema;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Validated arguments for the script-only replace and replace_all tools.
 *
 * Whether $old occurs in the file is execution-time state checked under the
 * file lock, not here.
 */
#[EditFileTarget]
#[Assert\Expression('this.old !== this.new', message: 'The "old" and "new" arguments are identical; nothing would change.')]
final class ReplaceArgumentsDTO
{
    public function __construct(
        #[Schema(description: 'File path to change (absolute, or relative to the working directory)')]
        #[Assert\NotBlank(normalizer: 'trim', message: 'The "path" argument is required and must be a non-empty string.')]
        public readonly string $path,
        #[Schema(description: 'Exact text to find; whitespace and line endings must match')]
        #[Assert\Length(min: 1, minMessage: 'The "old" argument must not be empty.')]
        public readonly string $old,
        #[Schema(description: 'Replacement text')]
        public readonly string $new,
    ) {
    }
}
