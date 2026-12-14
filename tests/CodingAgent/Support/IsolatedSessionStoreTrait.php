<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Support;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;

/** For test cases: a store whose every numbered session reads as isolated, as its override flag is all a query returns. */
trait IsolatedSessionStoreTrait
{
    private function isolatingSessionStore(): HatfieldSessionStore
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchOne')->willReturn(1);
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($connection);

        return ExplicitSessionStoreFactory::create($entityManager, '/tmp');
    }
}
