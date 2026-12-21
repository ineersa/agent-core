<?php

declare(strict_types=1);

namespace Ineersa\HatfieldExt\Hatfield360\Validator;

use Ineersa\HatfieldExt\Hatfield360\DTO\MailFrameDTO;
use Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validation;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Validates the app's tagged NDJSON frames before the client consumes them.
 * Unknown fields are ignored so a newer app can add them.
 */
final readonly class MailFrameValidator
{
    private Serializer $serializer;
    private ValidatorInterface $validator;

    public function __construct()
    {
        $this->serializer = new Serializer([new ObjectNormalizer(propertyTypeExtractor: new ReflectionExtractor())], [new JsonEncoder()]);
        $this->validator = Validation::createValidator();
    }

    public function decode(string $line): MailFrameDTO
    {
        $frame = $this->serializer->decode($line, 'json');
        if (!\is_array($frame)) {
            throw new \UnexpectedValueException('Hatfield 360 mail frame must be a JSON object.');
        }
        $string = new Assert\Type('string');
        $bool = new Assert\Type('bool');
        $fields = match ($frame['type'] ?? null) {
            'hello' => ['ok' => $bool, ...(true === ($frame['ok'] ?? null) ? ['name' => $string, 'worker' => $bool] : ['error' => $string])],
            'result' => ['id' => new Assert\Type('int'), 'ok' => $bool, ...match (true) {
                true !== ($frame['ok'] ?? null) => ['error' => $string],
                \array_key_exists('agents', $frame) => [
                    'recent' => new Assert\Optional([new Assert\NotNull(), new Assert\Type('list'), new Assert\All([new Assert\NotNull(), new Assert\Collection(allowExtraFields: true, fields: [
                        'session' => [$string, new Assert\NotNull()],
                        'provider' => [new Assert\Choice(choices: ['hatfield', 'claude', 'agy']), new Assert\NotNull()],
                        'folder' => [$string, new Assert\NotNull()],
                        'title' => $string,
                        'lastActivity' => [$string, new Assert\NotNull()],
                    ])])]),
                    'closed' => new Assert\Optional([new Assert\NotNull(), new Assert\Type('list'), new Assert\All([new Assert\NotNull(), new Assert\Collection(allowExtraFields: true, fields: [
                        'name' => [$string, new Assert\NotNull()],
                        'provider' => [new Assert\Choice(choices: ['hatfield', 'claude', 'agy']), new Assert\NotNull()],
                        'folder' => [$string, new Assert\NotNull()],
                    ])])]),
                    'folders' => new Assert\Optional([new Assert\NotNull(), new Assert\Type('list'), new Assert\All([$string, new Assert\NotNull()])]),
                    'agents' => [new Assert\Type('list'), new Assert\All(constraints: [new Assert\Collection(allowExtraFields: true, fields: [
                        'name' => [$string, new Assert\NotNull()],
                        'provider' => new Assert\Choice(choices: ['hatfield', 'claude', 'agy', null]),
                        'project' => $string,
                        'cwd' => [$string, new Assert\NotNull()],
                        'title' => $string,
                        'state' => [new Assert\Choice(choices: ['starting', 'working', 'idle', 'needs-input']), new Assert\NotNull()],
                        'receiving' => [$bool, new Assert\NotNull()],
                        'you' => [$bool, new Assert\NotNull()],
                        'worker' => [$bool, new Assert\NotNull()],
                        'lead' => $string,
                        'yours' => [$bool, new Assert\NotNull()],
                    ])])],
                ],
                \array_key_exists('reading', $frame) => ['worker' => $string, 'reading' => new Assert\Collection(allowExtraFields: true, fields: [
                    'view' => [new Assert\Choice(choices: ['status', 'reply', 'transcript']), new Assert\NotNull()],
                    'content' => [$string, new Assert\NotNull()],
                    'nextCursor' => $string,
                    'totalLength' => [new Assert\Type('int'), new Assert\PositiveOrZero()],
                    'incomplete' => [$bool, new Assert\NotNull()],
                ])],
                \array_key_exists('worker', $frame) => ['worker' => $string],
                default => ['messageId' => $string, 'delivered' => $bool],
            }],
            'mail' => ['message' => new Assert\Collection(allowExtraFields: true, fields: [
                'id' => [$string, new Assert\NotNull()], 'from' => [$string, new Assert\NotNull()],
                'text' => [$string, new Assert\NotNull()], 'replyTo' => $string,
                'to' => new Assert\Optional([$string, new Assert\NotNull()]),
                'cc' => new Assert\Optional([$string, new Assert\NotNull()]),
                'sentAt' => [new Assert\Type(type: ['int', 'float']), new Assert\NotNull()],
            ])],
            default => throw new \UnexpectedValueException('Unknown Hatfield 360 mail frame type.'),
        };
        foreach ($fields as &$field) {
            if ($field instanceof Assert\Optional) {
                continue;
            }
            $field = [...(\is_array($field) ? $field : [$field]), new Assert\NotNull()];
        }
        unset($field);
        $violations = $this->validator->validate($frame, new Assert\Collection(allowExtraFields: true, fields: ['type' => $string, ...$fields]));
        if (0 !== $violations->count()) {
            throw new ValidationFailedException($frame, $violations);
        }

        // Optional start/resume receipt metadata must never fail a successful
        // worker result: treat malformed values as absent before denormalizing.
        $rawProvider = $frame['provider'] ?? null;
        $hasRequested = \array_key_exists('requested', $frame);
        $rawRequested = $frame['requested'] ?? null;
        unset($frame['provider'], $frame['requested'], $frame['requestedPresent']);
        if ('result' === ($frame['type'] ?? null) && true === ($frame['ok'] ?? null)
            && \array_key_exists('worker', $frame) && !\array_key_exists('reading', $frame)) {
            if (\is_string($rawProvider) && '' !== trim($rawProvider)) {
                $frame['provider'] = trim($rawProvider);
            }
            if ($hasRequested) {
                if (null === $rawRequested) {
                    $frame['requestedPresent'] = true;
                    $frame['requested'] = null;
                } elseif (\is_array($rawRequested) && !array_is_list($rawRequested)
                    && \array_key_exists('model', $rawRequested) && (null === $rawRequested['model'] || (\is_string($rawRequested['model']) && '' !== trim($rawRequested['model'])))
                    && \array_key_exists('reasoning', $rawRequested) && (null === $rawRequested['reasoning'] || (\is_string($rawRequested['reasoning']) && '' !== trim($rawRequested['reasoning'])))) {
                    $frame['requestedPresent'] = true;
                    $frame['requested'] = [
                        'model' => null === $rawRequested['model'] ? null : trim($rawRequested['model']),
                        'reasoning' => null === $rawRequested['reasoning'] ? null : trim($rawRequested['reasoning']),
                    ];
                }
            }
        }

        return $this->serializer->denormalize($frame, MailFrameDTO::class);
    }
}
