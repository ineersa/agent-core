<?php

declare(strict_types=1);

namespace Ineersa\Tools\PHPStan\Rules;

use Amp\Process\Process as AmpProcess;
use PhpParser\Node;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\ShellExec;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use PHPStan\Node\FileNode;
use PHPStan\Node\InTraitNode;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\ObjectType;
use Revolt\EventLoop;
use Symfony\Component\Process\Process as SymfonyProcess;

/**
 * Forbids new sleeps, clock reads and real processes in tests, and rejects
 * ignore comments for these three identifiers (only the test baseline may hold
 * exceptions). Call errors stay ignorable for the baseline; ignore-comment
 * errors are non-ignorable.
 *
 * @implements Rule<Node>
 */
final class NoSleepClockOrProcessInTestsRule implements Rule
{
    public const string IDENTIFIER_SLEEP = 'hatfield.testSleep';
    public const string IDENTIFIER_CLOCK = 'hatfield.testClock';
    public const string IDENTIFIER_PROCESS = 'hatfield.testProcess';

    private const string GUIDANCE = 'test the logic directly, wait for a real event through an existing shared helper, or leave the test out; a new exception needs the owner\'s approval';
    private const array FORBIDDEN_IDENTIFIERS = [self::IDENTIFIER_SLEEP, self::IDENTIFIER_CLOCK, self::IDENTIFIER_PROCESS];
    private const array FUNCTIONS = [
        'sleep' => [self::IDENTIFIER_SLEEP, 'sleep()'], 'usleep' => [self::IDENTIFIER_SLEEP, 'usleep()'],
        'time_nanosleep' => [self::IDENTIFIER_SLEEP, 'time_nanosleep()'], 'time_sleep_until' => [self::IDENTIFIER_SLEEP, 'time_sleep_until()'],
        'amp\delay' => [self::IDENTIFIER_SLEEP, 'Amp\delay()'],
        'microtime' => [self::IDENTIFIER_CLOCK, 'microtime()'], 'hrtime' => [self::IDENTIFIER_CLOCK, 'hrtime()'],
        'proc_open' => [self::IDENTIFIER_PROCESS, 'proc_open()'], 'popen' => [self::IDENTIFIER_PROCESS, 'popen()'],
        'pcntl_fork' => [self::IDENTIFIER_PROCESS, 'pcntl_fork()'], 'exec' => [self::IDENTIFIER_PROCESS, 'exec()'],
        'shell_exec' => [self::IDENTIFIER_PROCESS, 'shell_exec()'], 'passthru' => [self::IDENTIFIER_PROCESS, 'passthru()'],
        'system' => [self::IDENTIFIER_PROCESS, 'system()'],
    ];

    /** @var array<string, array<int, true>> */
    private array $blanketIgnoreLines = [];

    public function __construct(private readonly ReflectionProvider $reflectionProvider)
    {
    }

    public function getNodeType(): string
    {
        return Node::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if (FileNode::class === $node::class) {
            $this->blanketIgnoreLines = [];

            return $this->inspectLinesToIgnore($node->getAttribute('linesToIgnore'), $scope->getFileDescription(), true);
        }
        if (InTraitNode::class === $node::class) {
            $this->inspectLinesToIgnore($node->getAttribute('linesToIgnore'), $scope->getFileDescription(), false);

            return [];
        }
        $match = match (true) {
            $node instanceof FuncCall => $this->matchFuncCall($node, $scope),
            $node instanceof StaticCall => $this->matchStaticCall($node, $scope),
            $node instanceof ShellExec => [self::IDENTIFIER_PROCESS, 'backtick shell execution'],
            $node instanceof New_ => $this->matchNew($node, $scope),
            default => null,
        };
        if (null === $match) {
            return [];
        }

        [$identifier, $call] = $match;
        $errors = [RuleErrorBuilder::message(\sprintf('%s is forbidden in tests: %s.', $call, self::GUIDANCE))->identifier($identifier)->build()];
        $file = $scope->getFileDescription();
        $line = $node->getStartLine();
        if (isset($this->blanketIgnoreLines[$file][$line])) {
            unset($this->blanketIgnoreLines[$file][$line]);
            $errors[] = RuleErrorBuilder::message(\sprintf('Blanket ignore comment cannot silence %s (%s) in tests: %s in the test baseline.', $call, $identifier, self::GUIDANCE))
                ->identifier($identifier)->line($line)->nonIgnorable()->build();
        }

        return $errors;
    }

    /** @return list<IdentifierRuleError> */
    private function inspectLinesToIgnore(mixed $linesToIgnore, string $file, bool $reportNamed): array
    {
        if (!\is_array($linesToIgnore)) {
            return [];
        }
        $errors = [];
        foreach ($linesToIgnore as $line => $identifiers) {
            if (!\is_int($line)) {
                continue;
            }
            if (null === $identifiers) {
                $this->blanketIgnoreLines[$file][$line] = true;
                continue;
            }
            if (!$reportNamed || !\is_array($identifiers)) {
                continue;
            }
            foreach ($identifiers as $entry) {
                $name = \is_array($entry) && \is_string($entry['name'] ?? null) ? $entry['name'] : null;
                if (null !== $name && \in_array($name, self::FORBIDDEN_IDENTIFIERS, true)) {
                    $errors[] = RuleErrorBuilder::message(\sprintf('Ignore comment for %s is forbidden in tests: %s in the test baseline.', $name, self::GUIDANCE))
                        ->identifier($name)->line($line)->nonIgnorable()->build();
                }
            }
        }

        return $errors;
    }

    /** @return array{string, string}|null */
    private function matchFuncCall(FuncCall $node, Scope $scope): ?array
    {
        $resolved = $node->name instanceof Name ? $this->reflectionProvider->resolveFunctionName($node->name, $scope) : null;

        return null === $resolved ? null : (self::FUNCTIONS[strtolower($resolved)] ?? null);
    }

    /** @return array{string, string}|null */
    private function matchStaticCall(StaticCall $node, Scope $scope): ?array
    {
        $method = $node->name instanceof Identifier ? $node->name->toLowerString() : null;
        if ('fromshellcommandline' !== $method && 'start' !== $method && 'delay' !== $method) {
            return null;
        }
        $classType = $node->class instanceof Name
            ? $scope->resolveTypeByName($node->class)
            : $scope->getType($node->class)->getObjectTypeOrClassStringObjectType();
        if ('delay' === $method && (new ObjectType(EventLoop::class))->isSuperTypeOf($classType)->yes()) {
            return [self::IDENTIFIER_SLEEP, EventLoop::class.'::delay()'];
        }
        if ('fromshellcommandline' === $method && (new ObjectType(SymfonyProcess::class))->isSuperTypeOf($classType)->yes()) {
            return [self::IDENTIFIER_PROCESS, SymfonyProcess::class.'::fromShellCommandline()'];
        }
        if ('start' === $method && (new ObjectType(AmpProcess::class))->isSuperTypeOf($classType)->yes()) {
            return [self::IDENTIFIER_PROCESS, AmpProcess::class.'::start()'];
        }

        return null;
    }

    /** @return array{string, string}|null */
    private function matchNew(New_ $node, Scope $scope): ?array
    {
        $type = $scope->getType($node);
        if (!(new ObjectType(SymfonyProcess::class))->isSuperTypeOf($type)->yes()) {
            return null;
        }
        $className = $node->class instanceof Name ? $scope->resolveName($node->class) : ($type->getObjectClassNames()[0] ?? SymfonyProcess::class);

        return [self::IDENTIFIER_PROCESS, 'new '.(str_starts_with($className, 'AnonymousClass') ? SymfonyProcess::class : $className)];
    }
}
