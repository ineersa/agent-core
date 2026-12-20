<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Entity;

use Doctrine\ORM\Mapping as ORM;

/** Last SQLite commit decision. Unlike the operational projection this survives owner startup. */
#[ORM\Entity]
#[ORM\Table(name: 'run_transition')]
class RunTransition
{
    #[ORM\Id]
    #[ORM\Column(name: 'run_id', length: 255)]
    public string $runId;

    #[ORM\Column(name: 'transition_id', length: 64)]
    public string $transitionId;
}
