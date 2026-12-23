<?php

declare(strict_types=1);

namespace Ineersa\Tools\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\AssignOp;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Instanceof_;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\Throw_;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\Catch_;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\Function_;
use PhpParser\Node\Stmt\Return_;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor;
use PhpParser\NodeVisitorAbstract;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\ObjectType;
use PHPStan\Type\TypeCombinator;
use Psr\Log\LoggerInterface;

/**
 * Enforces the AGENTS.md rule that every caught exception is propagated, logged,
 * or turned into a typed refusal/error result.
 *
 * A catch body is handled when, outside nested closures, arrow functions,
 * functions and classes (which run elsewhere), it contains at least one of:
 *  - a throw expression;
 *  - a call (method, static, function or `new`) with an argument that carries
 *    the caught exception or its message, e.g. `$this->fail($e)`,
 *    `notify($e->getMessage())` or `$logger->warning('x', ['error' => $message])`;
 *  - a return whose expression is object-typed and carries the exception.
 *
 * The class or code alone (`$e::class`, `get_class($e)`, `$e->getCode()`) does not
 * carry the exception: a log record needs the original message. A variable carries
 * it when the catch body assigned it from an expression that does.
 *
 * Presence anywhere in the body is enough; the rule is not path-sensitive.
 *
 * In a handled catch, each PSR logger call that names the class of the exception
 * must also carry the exception or its message, whatever else the catch does.
 * At most one error is reported per catch.
 *
 * Expression types come from the scope at the try statement, so values assigned
 * inside the try or catch body are not resolved.
 *
 * @implements Rule<Catch_>
 */
final class NoSilentCatchRule implements Rule
{
    public const string IDENTIFIER = 'hatfield.silentCatch';
    private const string MESSAGE = 'Catch block must rethrow, log through Psr\Log\LoggerInterface, pass the caught exception to a call, or return a typed result built from it.';
    private const string CLASS_ONLY_MESSAGE = 'Log call names the exception class but not its message; add the message or pass the exception.';

    public function getNodeType(): string
    {
        return Catch_::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        $nodes = $this->ownNodes($node->stmts);
        $carriers = null !== $node->var && \is_string($node->var->name) ? $this->carriers($nodes, $node->var->name) : [];
        foreach ($nodes as $inner) {
            if ($inner instanceof Throw_
                || $this->passesException($inner, $carriers)
                || ($inner instanceof Return_ && $this->isTypedFailureResult($inner, $carriers, $scope))) {
                return $this->classOnlyLogError($nodes, $carriers, $scope);
            }
        }

        return [
            RuleErrorBuilder::message(self::MESSAGE)
                ->identifier(self::IDENTIFIER)
                ->build(),
        ];
    }

    /**
     * @param list<Node>   $nodes
     * @param list<string> $carriers
     *
     * @return list<IdentifierRuleError>
     */
    private function classOnlyLogError(array $nodes, array $carriers, Scope $scope): array
    {
        $classCarriers = [];
        foreach ($nodes as $node) {
            if ($node instanceof Assign && $node->var instanceof Variable && \is_string($node->var->name) && $this->namesClass([$node->expr], $carriers, $classCarriers)) {
                $classCarriers[] = $node->var->name;
            }
            if (($node instanceof MethodCall || $node instanceof NullsafeMethodCall)
                && !$node->isFirstClassCallable()
                && $this->namesClass($node->getArgs(), $carriers, $classCarriers)
                && !$this->carriesException($node->getArgs(), $carriers)
                && (new ObjectType(LoggerInterface::class))->isSuperTypeOf(TypeCombinator::removeNull($scope->getType($node->var)))->yes()) {
                return [RuleErrorBuilder::message(self::CLASS_ONLY_MESSAGE)->identifier(self::IDENTIFIER)->line($node->getStartLine())->build()];
            }
        }

        return [];
    }

    /**
     * @param array<Node>  $nodes
     * @param list<string> $carriers
     * @param list<string> $classCarriers variables that hold the class
     */
    private function namesClass(array $nodes, array $carriers, array $classCarriers): bool
    {
        foreach ($this->ownNodes($nodes) as $node) {
            if (($node instanceof Variable && \in_array($node->name, $classCarriers, true))
                || ($node instanceof ClassConstFetch && $this->carriesException([$node->class], $carriers))
                || ($node instanceof FuncCall && self::isClassOrCode($node) && $this->carriesException($node->getArgs(), $carriers))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<Node> $nodes
     *
     * @return list<Node>
     */
    private function ownNodes(array $nodes, bool $skipClassAndCode = false): array
    {
        $skip = $skipClassAndCode ? self::isClassOrCode(...) : static fn (Node $node): bool => false;
        $collector = new class($skip) extends NodeVisitorAbstract {
            /** @var list<Node> */
            public array $nodes = [];

            /** @param \Closure(Node): bool $skip */
            public function __construct(private readonly \Closure $skip)
            {
            }

            public function enterNode(Node $node): ?int
            {
                if ($node instanceof Closure || $node instanceof ArrowFunction || $node instanceof Function_ || $node instanceof ClassLike || ($this->skip)($node)) {
                    return NodeVisitor::DONT_TRAVERSE_CHILDREN;
                }
                $this->nodes[] = $node;

                return null;
            }
        };
        (new NodeTraverser($collector))->traverse($nodes);

        return $collector->nodes;
    }

    /**
     * The caught variable and the variables assigned from it, in source order.
     *
     * @param list<Node> $nodes
     *
     * @return list<string>
     */
    private function carriers(array $nodes, string $caughtVariable): array
    {
        $carriers = [$caughtVariable];
        foreach ($nodes as $node) {
            if (!$node instanceof Assign && !$node instanceof AssignOp) {
                continue;
            }
            $target = $node->var;
            while ($target instanceof ArrayDimFetch) {
                $target = $target->var;
            }
            if ($target instanceof Variable && \is_string($target->name) && $this->carriesException([$node->expr], $carriers)) {
                $carriers[] = $target->name;
            }
        }

        return $carriers;
    }

    /**
     * @param list<string> $carriers
     */
    private function passesException(Node $node, array $carriers): bool
    {
        return $node instanceof CallLike
            && !$node->isFirstClassCallable()
            && !self::isClassOrCode($node)
            && $this->carriesException($node->getArgs(), $carriers);
    }

    /**
     * @param list<string> $carriers
     */
    private function isTypedFailureResult(Return_ $return, array $carriers, Scope $scope): bool
    {
        return null !== $return->expr
            && $scope->getType($return->expr)->isObject()->yes()
            && $this->carriesException([$return->expr], $carriers);
    }

    /**
     * @param array<Node>  $nodes
     * @param list<string> $carriers
     */
    private function carriesException(array $nodes, array $carriers): bool
    {
        foreach ($this->ownNodes($nodes, skipClassAndCode: true) as $node) {
            if ($node instanceof Variable && \in_array($node->name, $carriers, true)) {
                return true;
            }
        }

        return false;
    }

    private static function isClassOrCode(Node $node): bool
    {
        return $node instanceof ClassConstFetch
            || $node instanceof Instanceof_
            || ($node instanceof MethodCall && $node->name instanceof Identifier && 'getcode' === $node->name->toLowerString())
            || ($node instanceof FuncCall && $node->name instanceof Name && \in_array($node->name->toLowerString(), ['get_class', 'get_debug_type'], true));
    }
}
