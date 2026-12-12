<?php

declare(strict_types=1);

namespace Ineersa\HatfieldExt\TaskWorkflow\Validation;

use Ineersa\HatfieldExt\TaskWorkflow\DTO\TaskInputDTO;
use Ineersa\HatfieldExt\TaskWorkflow\Exception\TaskInputException;
use Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor;
use Symfony\Component\Serializer\Exception\ExceptionInterface;
use Symfony\Component\Serializer\Exception\NotNormalizableValueException;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactory;
use Symfony\Component\Serializer\Mapping\Loader\AttributeLoader;
use Symfony\Component\Serializer\NameConverter\MetadataAwareNameConverter;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;
use Symfony\Component\Validator\Validation;

final class TaskInputMapper
{
    /** @param array<string,mixed> $arguments */
    public static function map(array $arguments, string $operation): TaskInputDTO
    {
        $allowed = match ($operation) {
            'create' => ['title', 'body', 'project'],
            'read' => ['task', 'artifact', 'project'],
            'update' => ['task', 'title', 'body', 'comment', 'artifact'],
            'list' => ['status', 'page', 'per_page', 'project'],
            'move' => ['task', 'to', 'from', 'adopt', 'pr', 'branch', 'accepted_head', 'pr_title', 'pr_body'],
            default => throw new TaskInputException([['path' => '', 'message' => 'Unknown task operation.']]),
        };
        $extra = array_diff(array_keys($arguments), $allowed);
        if ([] !== $extra) {
            throw new TaskInputException(array_map(static fn (string $key): array => ['path' => $key, 'message' => 'project' === $key ? 'Transitions and edits belong to a session working in that project.' : 'Unsupported task argument.'], array_values($extra)));
        }
        // Script functions declare int|string $task, so an issue number may arrive as an int.
        if (\is_int($arguments['task'] ?? null)) {
            $arguments['task'] = (string) $arguments['task'];
        }
        $metadata = new ClassMetadataFactory(new AttributeLoader());
        $names = new MetadataAwareNameConverter($metadata);
        $serializer = new Serializer([new ObjectNormalizer(
            classMetadataFactory: $metadata,
            nameConverter: $names,
            propertyTypeExtractor: new ReflectionExtractor(),
        )]);
        try {
            $input = $serializer->denormalize($arguments, TaskInputDTO::class, null, [AbstractNormalizer::ALLOW_EXTRA_ATTRIBUTES => false]);
        } catch (ExceptionInterface $exception) {
            $path = $exception instanceof NotNormalizableValueException
                ? $names->normalize($exception->getPath() ?? '', TaskInputDTO::class)
                : '';
            throw new TaskInputException([['path' => $path, 'message' => $exception->getMessage()]]);
        }
        $errors = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator()->validate($input, null, [$operation]);
        $result = [];
        foreach ($errors as $error) {
            $result[] = ['path' => $names->normalize($error->getPropertyPath(), TaskInputDTO::class), 'message' => (string) $error->getMessage()];
        }
        if ([] !== $result) {
            throw new TaskInputException($result);
        }
        // Reject nonlocal syntax before filesystem stat can invoke a stream wrapper.
        if (null !== $input->project && !is_dir($input->project)) {
            throw new TaskInputException([['path' => 'project', 'message' => 'Project must be an existing directory.']]);
        }

        return $input;
    }
}
