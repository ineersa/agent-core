<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tool\Validation\Subagent;

use Symfony\Component\Validator\Constraint;

/**
 * Refuses a "provider/model" reference that is not an enabled model of the configured catalog.
 */
#[\Attribute(\Attribute::TARGET_PROPERTY)]
final class EnabledModel extends Constraint
{
    public string $message = 'Model "{{ value }}" is not an enabled model. Use one of: {{ models }}.';
}
