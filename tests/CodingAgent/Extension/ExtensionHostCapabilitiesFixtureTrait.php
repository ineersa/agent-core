<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Extension;

use Doctrine\Persistence\ManagerRegistry;
use Ineersa\AgentCore\Application\Handler\ToolExecutionResultStore;
use Ineersa\AgentCore\Application\Tool\StackToolExecutionContextAccessor;
use Ineersa\AgentCore\Application\Tool\ToolResponseRegistry;
use Ineersa\AgentCore\Contract\EventStoreInterface;
use Ineersa\AgentCore\Contract\RunOperationalStatusReaderInterface;
use Ineersa\AgentCore\Contract\Tool\ToolPayloadStoreInterface;
use Ineersa\AgentCore\Contract\Tool\ToolSetResolverInterface;
use Ineersa\AgentCore\Infrastructure\Serialization\ToolResponseNormalizer;
use Ineersa\CodingAgent\Entity\HatfieldSessionRepository;
use Ineersa\CodingAgent\Extension\ExtensionToolInvoker;

/** Constructor wiring only; existing fixtures do not exercise standalone invocation. */
trait ExtensionHostCapabilitiesFixtureTrait
{
    private function emptySessionRepository(): HatfieldSessionRepository
    {
        return new HatfieldSessionRepository($this->createStub(ManagerRegistry::class));
    }

    private function unusedToolInvoker(): ExtensionToolInvoker
    {
        $responses = new ToolResponseRegistry([]);

        return new ExtensionToolInvoker(
            static fn () => throw new \LogicException('Unused fixture capability.'),
            new StackToolExecutionContextAccessor(),
            $this->createStub(RunOperationalStatusReaderInterface::class),
            $this->createStub(EventStoreInterface::class),
            new ToolExecutionResultStore(),
            $this->createStub(ToolPayloadStoreInterface::class),
            new ToolResponseNormalizer($responses),
            $responses,
            '',
            $this->createStub(ToolSetResolverInterface::class),
        );
    }
}
