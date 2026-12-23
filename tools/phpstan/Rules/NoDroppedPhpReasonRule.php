<?php

declare(strict_types=1);

namespace Ineersa\Tools\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\ErrorSuppress;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\InterpolatedStringPart;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\InterpolatedString;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\Function_;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor;
use PhpParser\NodeVisitorAbstract;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Enforces the AGENTS.md rule that a failed PHP function keeps PHP's own reason.
 *
 * Reports `@` before a native file call in a function under $sourceDirectories
 * that never calls error_get_last(). Nested closures, arrow functions, functions
 * and classes are separate functions: they are checked on their own, and their
 * error_get_last() does not count for the outer one.
 *
 * Presence anywhere in the function is enough; the rule is not path-sensitive.
 * Paths that start with `/proc`, directly or through a local variable, are
 * exempt: those processes may exit at any time. Cleanup calls such as unlink(),
 * chmod() and fclose() are not covered.
 *
 * @implements Rule<FunctionLike>
 */
final readonly class NoDroppedPhpReasonRule implements Rule
{
    public const string IDENTIFIER = 'hatfield.droppedPhpReason';
    private const array FUNCTIONS = ['file_get_contents', 'file_put_contents', 'fopen', 'mkdir', 'rename', 'copy', 'scandir', 'fwrite'];

    /**
     * @param list<string> $sourceDirectories
     */
    public function __construct(private array $sourceDirectories)
    {
    }

    public function getNodeType(): string
    {
        return FunctionLike::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if (!array_any($this->sourceDirectories, static fn (string $directory): bool => str_starts_with($scope->getFile(), rtrim($directory, '/').'/'))) {
            return [];
        }

        $nodes = $this->ownNodes($node->getStmts() ?? []);
        if (array_any($nodes, fn (Node $inner): bool => 'error_get_last' === $this->functionName($inner))) {
            return [];
        }

        $errors = [];
        foreach ($nodes as $inner) {
            if (!$inner instanceof ErrorSuppress || !$inner->expr instanceof FuncCall) {
                continue;
            }
            $function = $this->functionName($inner->expr);
            if (!\in_array($function, self::FUNCTIONS, true) || $this->isProcPath($inner->expr->getRawArgs()[0] ?? null, $nodes)) {
                continue;
            }
            $errors[] = RuleErrorBuilder::message(\sprintf(
                'Silenced %s() drops PHP\'s reason for a failure; use Symfony Filesystem, or call error_clear_last() before it and report error_get_last().',
                $function,
            ))
                ->identifier(self::IDENTIFIER)
                ->line($inner->getStartLine())
                ->build();
        }

        return $errors;
    }

    private function functionName(Node $node): ?string
    {
        return $node instanceof FuncCall && $node->name instanceof Name ? $node->name->toLowerString() : null;
    }

    /**
     * @param list<Node> $nodes nodes of the same function, searched for the variable's assignments
     */
    private function isProcPath(?Node $argument, array $nodes): bool
    {
        if (!$argument instanceof Arg) {
            return false;
        }
        $start = $this->leftmost($argument->value);
        if (!$start instanceof Variable || !\is_string($start->name)) {
            return $this->startsWithProc($start);
        }

        $assigned = array_filter($nodes, static fn (Node $node): bool => $node instanceof Assign && $node->var instanceof Variable && $node->var->name === $start->name);

        return [] !== $assigned && array_all($assigned, fn (Node $assign): bool => $assign instanceof Assign && $this->startsWithProc($this->leftmost($assign->expr)));
    }

    private function leftmost(Node $expression): Node
    {
        while ($expression instanceof Concat || $expression instanceof InterpolatedString) {
            $expression = $expression instanceof Concat ? $expression->left : $expression->parts[0];
        }

        return $expression;
    }

    private function startsWithProc(Node $node): bool
    {
        return ($node instanceof String_ || $node instanceof InterpolatedStringPart) && ('/proc' === $node->value || str_starts_with($node->value, '/proc/'));
    }

    /**
     * @param array<Node> $nodes
     *
     * @return list<Node>
     */
    private function ownNodes(array $nodes): array
    {
        $collector = new class extends NodeVisitorAbstract {
            /** @var list<Node> */
            public array $nodes = [];

            public function enterNode(Node $node): ?int
            {
                if ($node instanceof Closure || $node instanceof ArrowFunction || $node instanceof Function_ || $node instanceof ClassLike) {
                    return NodeVisitor::DONT_TRAVERSE_CHILDREN;
                }
                $this->nodes[] = $node;

                return null;
            }
        };
        (new NodeTraverser($collector))->traverse($nodes);

        return $collector->nodes;
    }
}
