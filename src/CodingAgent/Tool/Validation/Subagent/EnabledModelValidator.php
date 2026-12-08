<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tool\Validation\Subagent;

use Ineersa\CodingAgent\Config\Ai\AiModelReference;
use Ineersa\CodingAgent\Config\AppConfig;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

/**
 * Validates {@see EnabledModel} against the catalog of enabled providers. Null (omitted) is skipped.
 */
final class EnabledModelValidator extends ConstraintValidator
{
    public function __construct(
        private readonly AppConfig $appConfig,
    ) {
    }

    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof EnabledModel) {
            throw new UnexpectedTypeException($constraint, EnabledModel::class);
        }

        if (null === $value || !\is_string($value)) {
            return;
        }

        $catalog = $this->appConfig->catalog;
        if (null !== $catalog && $catalog->isAvailable(trim($value))) {
            return;
        }

        $models = null === $catalog ? [] : array_map(
            static fn (AiModelReference $model): string => $model->toString(),
            $catalog->allModels(),
        );
        $this->context->buildViolation($constraint->message)
            ->setParameter('{{ value }}', $value)
            ->setParameter('{{ models }}', [] === $models ? '(none configured)' : implode(', ', $models))
            ->addViolation();
    }
}
