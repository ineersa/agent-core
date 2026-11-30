<?php

declare(strict_types=1);

namespace Ineersa\AgentCore\Infrastructure\Serialization;

use Symfony\Component\Serializer\Exception\NotNormalizableValueException;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Validation;

final class ToolResponseSchemaValidator
{
    /**
     * @param array<array-key, mixed>    $data
     * @param array<string, string|null> $fields
     */
    public static function requireFields(array $data, array $fields, string $label): void
    {
        $constraints = [];
        foreach ($fields as $field => $type) {
            $constraints[$field] = new Assert\Required(match (true) {
                null === $type => [],
                str_starts_with($type, '?') => [new Assert\Type(substr($type, 1))],
                default => [new Assert\NotNull(), new Assert\Type($type)],
            });
        }
        $violations = Validation::createValidator()->validate($data, new Assert\Collection(fields: $constraints, allowExtraFields: true));
        if (0 !== \count($violations)) {
            $violation = $violations[0];
            throw new NotNormalizableValueException($label.' '.$violation->getPropertyPath().': '.$violation->getMessage());
        }
    }
}
