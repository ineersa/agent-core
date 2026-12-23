<?php

declare(strict_types=1);

namespace Ineersa\Tools\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Forbids microtime() in files under $sourceDirectory: it follows changes of the
 * system clock, so a wait, timeout or throttle built on it can end early or hang.
 *
 * hrtime(true) is meaningful only inside one process. A time that is stored,
 * compared with one from elsewhere or shown as a date keeps the system clock and
 * needs an ignore comment with that reason.
 *
 * @implements Rule<FuncCall>
 */
final readonly class NoWallClockWaitRule implements Rule
{
    public const string IDENTIFIER = 'hatfield.wallClockWait';
    private const string MESSAGE = 'microtime() follows system clock changes; use hrtime(true) for durations and deadlines.';

    public function __construct(private string $sourceDirectory)
    {
    }

    public function getNodeType(): string
    {
        return FuncCall::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if (!$node->name instanceof Name
            || 'microtime' !== $node->name->toLowerString()
            || !str_starts_with($scope->getFile(), rtrim($this->sourceDirectory, '/').'/')) {
            return [];
        }

        return [
            RuleErrorBuilder::message(self::MESSAGE)
                ->identifier(self::IDENTIFIER)
                ->build(),
        ];
    }
}
