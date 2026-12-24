<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Extension\Builtin\SafeGuard\Classifier;

use Ineersa\CodingAgent\Extension\Builtin\SafeGuard\Classifier\SafeGuardCommandMatcher;
use Ineersa\CodingAgent\Extension\Builtin\SafeGuard\Policy\SafeGuardDecisionKind;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Tests for SafeGuardCommandMatcher — faithful port of Pi's classify.ts.
 */
final class SafeGuardCommandMatcherTest extends TestCase
{
    private SafeGuardCommandMatcher $matcher;

    protected function setUp(): void
    {
        $this->matcher = new SafeGuardCommandMatcher();
    }

    // ── Hard block ──

    #[DataProvider('hardBlockProvider')]
    public function testHardBlockedCommands(string $command, ?string $expectedReason = null): void
    {
        $result = $this->matcher->classify($command);
        $this->assertSame(SafeGuardDecisionKind::HardBlock, $result->kind);
        if (null !== $expectedReason) {
            $this->assertSame($expectedReason, $result->reason);
        }
    }

    /** @return iterable<string, array{string, string|null}> */
    public static function hardBlockProvider(): iterable
    {
        yield 'sudo' => ['sudo rm -rf /', 'sudo commands are not allowed'];
        yield 'sudo in subcommand' => ['bash -c "sudo something"', null];
    }

    // ── Destructive commands ──

    #[DataProvider('destructiveProvider')]
    public function testDestructiveCommands(string $command): void
    {
        $result = $this->matcher->classify($command);
        $this->assertSame(SafeGuardDecisionKind::Destructive, $result->kind);
        $this->assertSame('Destructive command', $result->reason);
    }

    /** @return iterable<string, array{string}> */
    public static function destructiveProvider(): iterable
    {
        $cases = [
            'rm' => 'rm file.txt',
            'rmdir' => 'rmdir some/dir',
            'git clean' => 'git clean -fd',
            'git reset --hard' => 'git reset --hard HEAD~1',
            'git checkout .' => 'git checkout -- .',
            'mkfs' => 'mkfs.ext4 /dev/sdb',
            'dd' => 'dd if=/dev/zero of=/dev/sdb',
            'chmod 777' => 'chmod 777 file',
            'chown -R' => 'chown -R user:group /',
            'mv to /dev/null' => 'mv file.txt /dev/null',
        ];
        foreach ($cases as $name => $cmd) {
            yield $name => [$cmd];
        }
    }

    public function testDecisionEvidenceIncludesEveryRepeatedAndOverlappingPatternMatch(): void
    {
        $command = 'env | env | printenv |';

        $result = $this->matcher->classify($command);

        $this->assertSame($command, $result->triggerInput);
        $this->assertSame([
            ['start' => 0, 'length' => 5],
            ['start' => 6, 'length' => 5],
            ['start' => 12, 'length' => 10],
        ], $result->matchSpans);
    }

    public function testCustomUnicodeSubstringPreservesExactInputWithoutInventingRegexEvidence(): void
    {
        $command = 'echo δοκιμή && echo ΔΟΚΙΜΉ';

        $result = $this->matcher->classify($command, ['δοκιμή']);

        $this->assertSame(SafeGuardDecisionKind::CustomDangerous, $result->kind);
        $this->assertSame($command, $result->triggerInput);
        $this->assertSame([], $result->matchSpans);
    }

    public function testEmptyCustomPatternRetainsFailClosedMatchAllBehavior(): void
    {
        $result = $this->matcher->classify('echo safe', ['']);

        $this->assertSame(SafeGuardDecisionKind::CustomDangerous, $result->kind);
    }

    public function testChmodWithoutDigitsIsAllowed(): void
    {
        $result = $this->matcher->classify('chmod +x file');
        $this->assertSame(SafeGuardDecisionKind::Allow, $result->kind);
    }

    // ── Dangerous git commands ──

    #[DataProvider('dangerousGitProvider')]
    public function testDangerousGitCommands(string $command): void
    {
        $result = $this->matcher->classify($command);
        $this->assertSame(SafeGuardDecisionKind::DangerousGit, $result->kind);
        $this->assertSame('Dangerous git operation', $result->reason);
    }

    /** @return iterable<string, array{string}> */
    public static function dangerousGitProvider(): iterable
    {
        $cases = [
            'push --force' => 'git push --force origin main',
            'push -f' => 'git push -f',
            'branch -d' => 'git branch -d old-branch',
            'branch -D' => 'git branch -D old-branch',
            'tag -d' => 'git tag -d v1.0',
            'rebase' => 'git rebase main',
            'reflog expire' => 'git reflog expire --all',
        ];
        foreach ($cases as $name => $cmd) {
            yield $name => [$cmd];
        }
    }

    // ── Sensitive info ──

    #[DataProvider('sensitiveProvider')]
    public function testSensitiveCommands(string $command): void
    {
        $result = $this->matcher->classify($command);
        $this->assertSame(SafeGuardDecisionKind::SensitiveInfo, $result->kind);
    }

    /** @return iterable<string, array{string}> */
    public static function sensitiveProvider(): iterable
    {
        yield 'env' => ['env'];
        yield 'printenv' => ['printenv'];
        yield 'env pipe' => ['env | grep SECRET'];
        yield 'printenv pipe' => ['printenv | sort'];
    }

    // ── Custom dangerous ──

    #[DataProvider('customDangerousProvider')]
    public function testCustomDangerousPatterns(string $command, array $patterns): void
    {
        $result = $this->matcher->classify(command: $command, dangerousCommandPatterns: $patterns);
        $this->assertSame(SafeGuardDecisionKind::CustomDangerous, $result->kind);
        $this->assertSame('Matched custom dangerous pattern', $result->reason);
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function customDangerousProvider(): iterable
    {
        yield 'substring match' => ['some-risky-command --option', ['risky']];
        yield 'case insensitive' => ['RISKY-COMMAND', ['risky']];
        yield 'whitespace collapse' => ['risky    command', ['risky command']];
    }

    // ── Allowlist ──

    /** @param list<string> $allowed */
    #[DataProvider('allowlistProvider')]
    public function testWithoutAllowedCommands(array $allowed, string $command, string $expected): void
    {
        $this->assertSame($expected, $this->matcher->withoutAllowedCommands($allowed, $command));
    }

    /** @return iterable<string, array{list<string>, string, string}> */
    public static function allowlistProvider(): iterable
    {
        yield 'whole command' => [['rm -rf'], 'rm -rf /tmp/safe', ';'];
        yield 'substring match' => [['rm'], 'rm -rf /tmp/safe', ';'];
        yield 'leading whitespace' => [['rm -rf build'], '  rm -rf build/cache', ';'];
        yield 'longer word prefix' => [['rm -rf build'], 'rm -rf build-old', ';'];
        yield 'after separator' => [['rm -rf build'], 'cd app && rm -rf build', 'cd app &&;'];
        yield 'entry with separator at command start' => [['cd app && rm -rf build'], 'cd app && rm -rf build', ';&;&;'];
        yield 'unrelated' => [['ls'], 'rm -rf /tmp', 'rm -rf /tmp'];
        yield 'case insensitive' => [['RM'], 'rm file', ';'];
        yield 'separators stay' => [['git status'], 'a; git status && b', 'a;;&& b'];
        yield 'regex characters are literal' => [['a.b'], 'axb', 'axb'];
        yield 'empty' => [['', ' '], 'rm file', 'rm file'];
        yield 'in a comment' => [['git status'], 'rm -rf build # git status', 'rm -rf build # git status'];
        yield 'in an argument' => [['git status'], 'rm -rf build git status', 'rm -rf build git status'];
        yield 'in an argument before a separator' => [['git status'], 'echo git status > x; rm -rf build', 'echo git status > x; rm -rf build'];
        yield 'leading variable assignment' => [['git status'], 'FOO=1 git status', 'FOO=1 git status'];
        yield 'entry with separator in middle of command' => [['cd app && rm -rf build'], 'echo cd app && rm -rf build', 'echo cd app && rm -rf build'];
    }

    // ── Safe commands ──

    public function testSafeCommandsAreAllowed(): void
    {
        $safeCommands = [
            'ls',
            'cat README.md',
            'git status',
            'git log',
            'echo hello',
            'mkdir newdir',
            'cp file1 file2',
            'mv file1 file2',
            'grep pattern file',
            'find . -name "*.php"',
            'php -v',
            'composer install',
        ];

        foreach ($safeCommands as $cmd) {
            $result = $this->matcher->classify($cmd);
            $this->assertSame(
                SafeGuardDecisionKind::Allow,
                $result->kind,
                \sprintf('Command "%s" should be allowed', $cmd),
            );
        }
    }

    public function testRegularGitCommandsAreSafe(): void
    {
        $safeGitCommands = [
            'git status',
            'git log',
            'git diff',
            'git add .',
            'git commit -m "msg"',
            'git checkout branch',
            'git pull',
            'git fetch',
            'git merge branch',
            'git stash',
        ];

        foreach ($safeGitCommands as $cmd) {
            $result = $this->matcher->classify($cmd);
            $this->assertSame(
                SafeGuardDecisionKind::Allow,
                $result->kind,
                \sprintf('Git command "%s" should be allowed', $cmd),
            );
        }
    }
}
