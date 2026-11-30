<?php

declare(strict_types=1);

namespace Ineersa\AgentCore\Application\Tool;

use Ineersa\AgentCore\Contract\Tool\ToolResponseAdapterInterface;
use Ineersa\AgentCore\Domain\Tool\ToolResult;
use Symfony\Component\Serializer\Encoder\JsonEncoder;

final class ToolResponseRegistry
{
    private const string NATIVE = 'native';

    /** @var array<class-string<\JsonSerializable>, ToolResponseAdapterInterface> */
    private array $adapters = [];

    /** @var array<string, class-string<ToolResult|\JsonSerializable>> */
    private array $classes = [self::NATIVE => ToolResult::class];

    /** @param iterable<ToolResponseAdapterInterface> $adapters */
    public function __construct(iterable $adapters)
    {
        foreach ($adapters as $adapter) {
            $type = $adapter->responseType();
            $class = $adapter->responseClass();
            if (isset($this->classes[$type]) || isset($this->adapters[$class])) {
                throw new \LogicException('Duplicate tool response registration: '.$type.' ('.$class.').');
            }
            $this->classes[$type] = $class;
            $this->adapters[$class] = $adapter;
        }
    }

    public function supports(mixed $response): bool
    {
        return $response instanceof ToolResult || ($response instanceof \JsonSerializable && isset($this->adapters[$response::class]));
    }

    /** @return array<string, class-string<ToolResult|\JsonSerializable>> */
    public function classes(): array
    {
        return $this->classes;
    }

    public function responseType(ToolResult|\JsonSerializable $response): string
    {
        return $response instanceof ToolResult ? self::NATIVE : $this->adapterFor($response)->responseType();
    }

    /** @return class-string<ToolResult|\JsonSerializable> */
    public function responseClass(string $type): string
    {
        return $this->classes[$type] ?? throw new \InvalidArgumentException('Unknown tool response type: '.$type.'.');
    }

    public function isError(ToolResult|\JsonSerializable $response): bool
    {
        return $response instanceof ToolResult ? $response->isError : $this->adapterFor($response)->isError($response);
    }

    public function equivalent(ToolResult|\JsonSerializable|null $left, ToolResult|\JsonSerializable|null $right): bool
    {
        if ($left === $right) {
            return true;
        }
        if (null === $left || null === $right || $left::class !== $right::class) {
            return false;
        }
        if ($left instanceof ToolResult && $right instanceof ToolResult) {
            return get_object_vars($left) === get_object_vars($right);
        }
        if (!$left instanceof \JsonSerializable || !$right instanceof \JsonSerializable) {
            return false;
        }
        $adapter = $this->adapterFor($left);

        // Compare the canonical JSON representation at durable redelivery,
        // not the identity of the just-hydrated SDK objects.
        $encoder = new JsonEncoder();
        $context = ['json_encode_options' => \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION];

        return $encoder->encode($adapter->normalize($left), 'json', $context)
            === $encoder->encode($adapter->normalize($right), 'json', $context);
    }

    public function adapterFor(\JsonSerializable $response): ToolResponseAdapterInterface
    {
        return $this->adapterForClass($response::class);
    }

    public function adapterForClass(string $class): ToolResponseAdapterInterface
    {
        return $this->adapters[$class] ?? throw new \InvalidArgumentException('Unregistered tool response class: '.$class.'.');
    }
}
