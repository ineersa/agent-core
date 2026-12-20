<?php

declare(strict_types=1);

namespace Ineersa\AgentCore\Contract;

/** Validates live coordination actions before staging. */
interface CoordinationActionValidatorInterface
{
    public function supports(object $action): bool;

    public function validate(object $action): void;
}
