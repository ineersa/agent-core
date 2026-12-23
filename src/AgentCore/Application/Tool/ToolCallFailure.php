<?php

declare(strict_types=1);

namespace Ineersa\AgentCore\Application\Tool;

use Ineersa\AgentCore\Contract\Tool\DiagnosticMessageSanitizer;
use Ineersa\AgentCore\Contract\Tool\ToolCallException;
use Ineersa\AgentCore\Domain\Tool\ToolResultText;
use Symfony\AI\Agent\Toolbox\Exception\InvalidToolCallArgumentsException;
use Symfony\AI\Agent\Toolbox\Exception\ToolExecutionExceptionInterface;
use Symfony\Component\Validator\ConstraintViolationInterface;
use Symfony\Component\Validator\ConstraintViolationListInterface;

/**
 * The error a model gets for a failed tool call, in one shape: a message, an
 * optional hint, a retryable flag and the error type.
 */
final class ToolCallFailure
{
    private const int VALIDATION_MESSAGE_MAX_LENGTH = 8000;

    /**
     * Invalid arguments as a tool's own structured error: the message names
     * the tool and each failing argument, the hint how to call it.
     *
     * @param string                    $callee     how the call is named to the model, e.g. `replace()`
     * @param string                    $usage      the correct call, e.g. a function signature
     * @param array<string, mixed>|null $parameters the tool's parameter schema
     */
    public static function invalidArguments(InvalidToolCallArgumentsException $exception, string $callee, string $usage, ?array $parameters): ToolCallException
    {
        $names = array_map(strval(...), array_keys(\is_array($parameters['properties'] ?? null) ? $parameters['properties'] : []));
        $violations = $exception->getToolCallResult();
        $message = $violations instanceof ConstraintViolationListInterface && \count($violations) > 0
            ? DiagnosticMessageSanitizer::sanitize(\sprintf('Invalid arguments for %s: %s', $callee, implode(' ', array_map(
                static fn (ConstraintViolationInterface $violation): string => ('' !== ($path = self::argumentPath($violation->getPropertyPath(), $names)) ? $path.': ' : '').$violation->getMessage(),
                iterator_to_array($violations, false),
            ))), self::VALIDATION_MESSAGE_MAX_LENGTH)
            : self::executionMessage($exception);

        return new ToolCallException($message, retryable: false, hint: \sprintf('Call it as %s.', $usage), previous: $exception);
    }

    /**
     * A tool's arguments from its parameter schema, e.g. `path: string, limit?: integer`.
     *
     * @param array<string, mixed>|null $parameters
     */
    public static function argumentFields(?array $parameters): string
    {
        $properties = \is_array($parameters['properties'] ?? null) ? $parameters['properties'] : [];
        $required = \is_array($parameters['required'] ?? null) ? $parameters['required'] : [];
        $fields = [];
        foreach ($properties as $property => $schema) {
            $type = \is_array($schema) ? ($schema['type'] ?? 'mixed') : 'mixed';
            $fields[] = $property.(\in_array($property, $required, true) ? '' : '?').': '.(\is_array($type) ? implode('|', $type) : (string) $type);
        }

        return implode(', ', $fields);
    }

    /**
     * The fields of a failure as the model gets them. Retryable is null when
     * the failure does not say.
     *
     * @return array{error: string, hint: ?string, retryable: ?bool, error_type: string}
     */
    public static function describe(\Throwable $exception): array
    {
        if ($exception instanceof ToolCallException) {
            return [
                'error' => DiagnosticMessageSanitizer::redact($exception->getMessage()),
                'hint' => null !== $exception->hint() ? DiagnosticMessageSanitizer::redact($exception->hint()) : null,
                'retryable' => $exception->retryable(),
                'error_type' => ToolCallException::class,
            ];
        }
        if ($exception instanceof ToolExecutionExceptionInterface) {
            $message = self::executionMessage($exception);

            return [
                'error' => $message,
                'hint' => null,
                // Resolution and validation failures require corrected arguments.
                'retryable' => $exception instanceof InvalidToolCallArgumentsException
                    || ToolResultText::FAILURE_MESSAGE === $message || str_starts_with($message, ToolResultText::INSPECTION_FAILURE_MESSAGE) ? false : null,
                'error_type' => $exception::class,
            ];
        }

        return ['error' => DiagnosticMessageSanitizer::sanitize($exception->getMessage()), 'hint' => null, 'retryable' => null, 'error_type' => $exception::class];
    }

    public static function resultText(mixed $result): string
    {
        if (null === $result) {
            return '';
        }

        if (\is_string($result)) {
            return $result;
        }

        if (\is_scalar($result)) {
            return (string) $result;
        }

        if ($result instanceof \Stringable) {
            return (string) $result;
        }

        return json_encode($result, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR);
    }

    /**
     * A violation's path as the model names the argument. Arguments mapped onto
     * one object are validated under that parameter's name, which the model
     * never sees: `arguments.old` is `old`, and `arguments` alone the call.
     *
     * @param list<string> $names the tool's argument names
     */
    private static function argumentPath(string $path, array $names): string
    {
        $first = preg_split('/[.\[]/', $path, 2)[0] ?? $path;
        if ([] === $names || \in_array($first, $names, true)) {
            return $path;
        }
        $rest = substr($path, \strlen($first));

        return str_starts_with($rest, '.') ? substr($rest, 1) : $rest;
    }

    private static function executionMessage(ToolExecutionExceptionInterface $exception): string
    {
        // FaultTolerantToolbox erases failure status by returning plain
        // text. Prefer a sanitized previous cause when available so
        // model/TUI results stay actionable without stack/arg dumps.
        // Argument validation violations are our own correction instructions
        // for the model (e.g. every enabled model), so they get a generous
        // bound instead of the diagnostic one. A wrapped cause (serializer
        // error) may echo model input and keeps the diagnostic bound.
        $previous = $exception->getPrevious();

        return null !== $previous && '' !== trim($previous->getMessage())
            ? DiagnosticMessageSanitizer::sanitize($previous->getMessage())
            : self::diagnostic(
                $exception->getToolCallResult(),
                $exception instanceof InvalidToolCallArgumentsException ? self::VALIDATION_MESSAGE_MAX_LENGTH : DiagnosticMessageSanitizer::MAX_LENGTH,
            );
    }

    private static function diagnostic(mixed $result, int $maxLength): string
    {
        try {
            if ($result instanceof \BackedEnum) {
                $result = $result->value;
            } elseif ($result instanceof \UnitEnum) {
                $result = $result->name;
            } elseif ($result instanceof \Stringable) {
                $result = (string) $result;
            }
            $failure = ToolResultText::failureMessage($result);
            if (null !== $failure) {
                return $failure;
            }
            $text = self::resultText($result);

            return ToolResultText::failureMessage($text) ?? DiagnosticMessageSanitizer::sanitize($text, $maxLength);
        } catch (\Throwable $exception) {
            // Preserve this as a failed tool outcome, not a thrown conversion
            // failure that would retry execution from inside the error handler.
            return $exception instanceof \JsonException && \JSON_ERROR_UTF8 === $exception->getCode()
                ? ToolResultText::FAILURE_MESSAGE
                : rtrim(ToolResultText::INSPECTION_FAILURE_MESSAGE.' '.DiagnosticMessageSanitizer::sanitize($exception->getMessage()));
        }
    }
}
