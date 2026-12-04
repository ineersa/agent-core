<?php

declare(strict_types=1);

return [
    Symfony\Bundle\FrameworkBundle\FrameworkBundle::class => ['all' => true],
    Symfony\Bundle\MonologBundle\MonologBundle::class => ['all' => true],
    Symfony\Component\Console\ConsoleBundle::class => ['all' => true],
    Doctrine\Bundle\DoctrineBundle\DoctrineBundle::class => ['all' => true],
    Doctrine\Bundle\MigrationsBundle\DoctrineMigrationsBundle::class => ['all' => true],
    // Keep generated config references identical across environments so dev/test debug containers cannot invalidate each other.
    DAMA\DoctrineTestBundle\DAMADoctrineTestBundle::class => ['test' => true, 'dev' => false, 'prod' => false],
    Ineersa\SqliteQueue\SqliteQueueBundle::class => ['all' => true],
];
