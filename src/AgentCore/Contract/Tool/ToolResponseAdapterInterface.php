<?php

declare(strict_types=1);

namespace Ineersa\AgentCore\Contract\Tool;

/** Registers one exact, externally owned tool response class. */
interface ToolResponseAdapterInterface
{
    public function responseType(): string;

    /** @return class-string<\JsonSerializable> */
    public function responseClass(): string;

    public function isError(\JsonSerializable $response): bool;

    /** @return array<string, mixed> */
    public function normalize(\JsonSerializable $response): array;

    /** @param array<string, mixed> $data */
    public function denormalize(array $data): \JsonSerializable;
}
