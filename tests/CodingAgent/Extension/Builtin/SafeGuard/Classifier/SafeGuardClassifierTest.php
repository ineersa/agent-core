<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Extension\Builtin\SafeGuard\Classifier;

use Ineersa\CodingAgent\Extension\Builtin\SafeGuard\Classifier\SafeGuardClassifier;
use Ineersa\CodingAgent\Extension\Builtin\SafeGuard\Policy\SafeGuardDecisionKind;
use Ineersa\CodingAgent\Extension\Builtin\SafeGuard\Policy\SafeGuardPolicy;
use Ineersa\CodingAgent\Extension\Builtin\SafeGuard\SafeGuardConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Integration/end-to-end tests for SafeGuardClassifier.
 *
 * Tests the orchestration of CommandMatcher + PathMatcher through the
 * single classify() entry point. Uses configurable tool names from
 * SafeGuardConfig.
 */
final class SafeGuardClassifierTest extends TestCase
{
    private SafeGuardClassifier $classifier;
    private string $cwd;

    protected function setUp(): void
    {
        $this->classifier = SafeGuardClassifier::fromConfig(new SafeGuardConfig());
        $this->cwd = getcwd() ?: '.';
    }

    // ── Bash tool ──

    public function testBashSudoIsHardBlocked(): void
    {
        $policy = new SafeGuardPolicy();

        $decision = $this->classifier->classify('bash', ['command' => 'sudo id'], $this->cwd, $policy);

        $this->assertSame(SafeGuardDecisionKind::HardBlock, $decision->kind);
        $this->assertSame('bash', $decision->toolName);
    }

    public function testBashDestructive(): void
    {
        $policy = new SafeGuardPolicy();

        $decision = $this->classifier->classify('bash', ['command' => 'rm -rf /tmp'], $this->cwd, $policy);

        $this->assertSame(SafeGuardDecisionKind::Destructive, $decision->kind);
    }

    public function testBashSafeCommandIsAllowed(): void
    {
        $policy = new SafeGuardPolicy();

        $decision = $this->classifier->classify('bash', ['command' => 'ls -la'], $this->cwd, $policy);

        $this->assertSame(SafeGuardDecisionKind::Allow, $decision->kind);
    }

    public function testBashAllowlistBypassesDestructive(): void
    {
        $policy = new SafeGuardPolicy(
            allowCommandPatterns: ['rm -rf /tmp'],
        );

        $decision = $this->classifier->classify('bash', ['command' => 'rm -rf /tmp/cached'], $this->cwd, $policy);

        $this->assertSame(SafeGuardDecisionKind::Allow, $decision->kind);
    }

    /** @param list<string> $allowed */
    #[DataProvider('allowlistedCommandProvider')]
    public function testBashAllowlistEntryExemptsTheCommandsItTouches(array $allowed, string $command): void
    {
        $decision = $this->classifier->classify('bash', ['command' => $command], $this->cwd, new SafeGuardPolicy(allowCommandPatterns: $allowed));

        $this->assertSame(SafeGuardDecisionKind::Allow, $decision->kind);
    }

    /** @return iterable<string, array{list<string>, string}> */
    public static function allowlistedCommandProvider(): iterable
    {
        yield 'case and whitespace' => [['RM  -rf build'], "rm\t-rf   Build"];
        yield 'exact command' => [['rm -rf build'], 'rm -rf build'];
        yield 'leading whitespace and path suffix' => [['rm -rf build'], '  rm -rf build/cache'];
        yield 'longer word suffix' => [['rm -rf build'], 'rm -rf build-old'];
        yield 'leading variable assignment with own entry' => [['FOO=1 rm -rf build'], 'FOO=1 rm -rf build'];
        yield 'redirection' => [['rm -rf build'], 'rm -rf build 2>&1'];
        yield 'redirection to a file' => [['rm -rf build'], 'rm -rf build &> clean.log'];
        yield 'chained after safe command' => [['rm -rf build'], 'cd app && rm -rf build'];
        yield 'chained to a safe command' => [['rm -rf build'], 'cd app && rm -rf build && ls'];
        yield 'every occurrence' => [['rm -rf build'], 'rm -rf build; ls; rm -rf build'];
        yield 'one entry per command' => [['rm -rf build', 'rm -rf dist'], 'rm -rf build; rm -rf dist'];
        yield 'command substitution' => [['rm -rf build'], 'echo $(rm -rf build)'];
        yield 'entry with separator' => [['cd app && rm -rf build'], 'cd app && rm -rf build'];
        yield 'entry with separator after another command' => [['cd app && rm -rf build'], 'echo ok; cd app && rm -rf build'];
        yield 'entry with pipe spans parts' => [['env | grep path'], 'env | grep PATH'];
        yield 'entry with substitution' => [['rm -rf $(pwd)'], 'rm -rf $(pwd)/build'];
        yield 'variable as an argument' => [['rm -rf build'], 'rm -rf build/${name}'];
        yield 'entry with newline' => [["cd app\nrm -rf build"], "cd app\nrm -rf build"];
        yield 'overlapping occurrences' => [['rm a; rm a'], 'rm a; rm a; rm a'];
    }

    /** @param list<string> $allowed */
    #[DataProvider('commandOutsideAllowlistEntryProvider')]
    public function testBashAllowlistEntryDoesNotExemptOtherCommands(array $allowed, string $command, SafeGuardDecisionKind $kind): void
    {
        $decision = $this->classifier->classify('bash', ['command' => $command], $this->cwd, new SafeGuardPolicy(
            allowCommandPatterns: $allowed,
            dangerousCommandPatterns: ['risky tool'],
        ));

        $this->assertSame($kind, $decision->kind);
        $this->assertSame($command, $decision->triggerInput);
    }

    /** @return iterable<string, array{list<string>, string, SafeGuardDecisionKind}> */
    public static function commandOutsideAllowlistEntryProvider(): iterable
    {
        $destructive = SafeGuardDecisionKind::Destructive;
        yield 'sudo in the entry' => [['sudo id'], 'sudo id', SafeGuardDecisionKind::HardBlock];
        yield 'chained sudo' => [['git status'], 'git status && sudo id', SafeGuardDecisionKind::HardBlock];
        foreach (['semicolon' => 'git status; rm -rf x', 'and' => 'git status && rm -rf x', 'or' => 'git status || rm -rf x', 'pipe' => 'git status | rm -rf x', 'background' => 'git status & rm -rf x', 'newline' => "git status\nrm -rf x"] as $name => $command) {
            yield $name => [['git status'], $command, $destructive];
        }
        yield 'before the entry' => [['git status'], 'rm -rf x; git status', $destructive];
        yield 'dollar substitution' => [['git status'], 'git status $(rm -rf x)', $destructive];
        yield 'backtick substitution' => [['git status'], 'git status `rm -rf x`', $destructive];
        yield 'process substitution' => [['git status'], 'git status <(rm -rf x)', $destructive];
        yield 'function substitution' => [['git status'], 'git status ${ rm -rf x; }', $destructive];
        yield 'function substitution over a newline' => [['git status'], "git status \${\nrm -rf x\n}", $destructive];
        yield 'around a substitution' => [['git status'], 'rm -rf $(git status)', $destructive];
        yield 'substitution as an argument' => [['$(pwd)'], 'rm -rf $(pwd)', $destructive];
        yield 'entry ending with a separator' => [['git status &&'], 'git status && rm -rf x', $destructive];
        yield 'only a separator' => [['&&'], 'ls && rm -rf x', $destructive];
        yield 'words joined over a newline' => [['ls rm'], "ls\nrm -rf x", $destructive];
        yield 'empty entry' => [['', '  '], 'rm -rf x', $destructive];
        yield 'entry in a comment' => [['git status'], 'rm -rf build # git status', $destructive];
        yield 'entry as an argument' => [['git status'], 'rm -rf build git status', $destructive];
        yield 'entry as an argument before a separator' => [['git status'], 'echo git status > x; rm -rf build', $destructive];
        yield 'entry in the middle of a command' => [['-rf build'], 'rm -v -rf build/cache', $destructive];
        yield 'leading variable assignment' => [['rm -rf build'], 'FOO=1 rm -rf build', $destructive];
        yield 'entry with separator in the middle' => [['cd app && rm -rf build'], 'echo cd app && rm -rf build', $destructive];
        yield 'dangerous git' => [['git status'], 'git status; git rebase main', SafeGuardDecisionKind::DangerousGit];
        yield 'env at the start' => [['git status'], 'env; git status', SafeGuardDecisionKind::SensitiveInfo];
        yield 'env piped' => [['git status'], 'git status; env | sort', SafeGuardDecisionKind::SensitiveInfo];
        yield 'custom pattern' => [['git status'], 'git status; Risky   tool', SafeGuardDecisionKind::CustomDangerous];
    }

    public function testBashRemovedAllowlistedCommandDoesNotMoveEnvToTheStart(): void
    {
        $decision = $this->classifier->classify('bash', ['command' => "rm -rf build\nenv"], $this->cwd, new SafeGuardPolicy(allowCommandPatterns: ['rm -rf build']));

        // Without the entry only rm is flagged here: env counts at the start of a command line or before a pipe.
        $this->assertSame(SafeGuardDecisionKind::Allow, $decision->kind);
    }

    public function testBashEvidenceKeepsOffsetsIntoTheWholeCommand(): void
    {
        $command = 'echo é && git status; rm -rf x';

        $decision = $this->classifier->classify('bash', ['command' => $command], $this->cwd, new SafeGuardPolicy(allowCommandPatterns: ['git status']));

        $this->assertSame([['start' => strpos($command, 'rm'), 'length' => 2]], $decision->matchSpans);
    }

    public function testBashCustomDangerous(): void
    {
        $policy = new SafeGuardPolicy(
            dangerousCommandPatterns: ['my-risky-tool'],
        );

        $decision = $this->classifier->classify('bash', ['command' => 'my-risky-tool --force'], $this->cwd, $policy);

        $this->assertSame(SafeGuardDecisionKind::CustomDangerous, $decision->kind);
    }

    public function testBashEmptyCommandIsAllowed(): void
    {
        $policy = new SafeGuardPolicy();

        $decision = $this->classifier->classify('bash', [], $this->cwd, $policy);

        $this->assertSame(SafeGuardDecisionKind::Allow, $decision->kind);
    }

    // ── Write / Edit tool ──

    public function testWriteInsideCwdIsAllowed(): void
    {
        $policy = new SafeGuardPolicy();

        $decision = $this->classifier->classify('write', ['path' => 'src/test.php'], $this->cwd, $policy);

        $this->assertSame(SafeGuardDecisionKind::Allow, $decision->kind);
    }

    public function testWriteOutsideCwdIsFlagged(): void
    {
        $policy = new SafeGuardPolicy();

        $decision = $this->classifier->classify('write', ['path' => '/etc/hosts'], $this->cwd, $policy);

        $this->assertSame(SafeGuardDecisionKind::WriteOutsideCwd, $decision->kind);
    }

    public function testWriteOutsideCwdAllowlistedIsAllowed(): void
    {
        $policy = new SafeGuardPolicy(
            allowWriteOutsideCwd: ['/etc'],
        );

        $decision = $this->classifier->classify('write', ['path' => '/etc/hosts'], $this->cwd, $policy);

        $this->assertSame(SafeGuardDecisionKind::Allow, $decision->kind);
    }

    public function testEditInsideCwdIsAllowed(): void
    {
        $policy = new SafeGuardPolicy();

        $decision = $this->classifier->classify('edit', ['path' => 'README.md'], $this->cwd, $policy);

        $this->assertSame(SafeGuardDecisionKind::Allow, $decision->kind);
    }

    public function testEditOutsideCwdIsFlagged(): void
    {
        $policy = new SafeGuardPolicy();

        $decision = $this->classifier->classify('edit', ['path' => '/etc/hostname'], $this->cwd, $policy);

        $this->assertSame(SafeGuardDecisionKind::WriteOutsideCwd, $decision->kind);
    }

    public function testWriteWithAtPrefixIsHandled(): void
    {
        // Editor-style path references like @src/foo.php
        $policy = new SafeGuardPolicy();

        $decision = $this->classifier->classify('write', ['path' => '@src/test.php'], $this->cwd, $policy);

        $this->assertSame(SafeGuardDecisionKind::Allow, $decision->kind);
    }

    public function testWriteEmptyPathIsAllowed(): void
    {
        $policy = new SafeGuardPolicy();

        $decision = $this->classifier->classify('write', ['path' => ''], $this->cwd, $policy);

        $this->assertSame(SafeGuardDecisionKind::Allow, $decision->kind);
    }

    public function testWritePathMissingIsAllowed(): void
    {
        $policy = new SafeGuardPolicy();

        $decision = $this->classifier->classify('write', [], $this->cwd, $policy);

        $this->assertSame(SafeGuardDecisionKind::Allow, $decision->kind);
    }

    // ── Read tool ──

    public function testReadSafeFileIsAllowed(): void
    {
        $policy = new SafeGuardPolicy();

        $decision = $this->classifier->classify('read', ['path' => 'src/main.php'], $this->cwd, $policy);

        $this->assertSame(SafeGuardDecisionKind::Allow, $decision->kind);
    }

    public function testReadProtectedFileIsFlagged(): void
    {
        $policy = new SafeGuardPolicy(
            protectedReadPatterns: ['.env.local'],
        );

        $decision = $this->classifier->classify('read', ['path' => '.env.local'], $this->cwd, $policy);

        $this->assertSame(SafeGuardDecisionKind::ProtectedRead, $decision->kind);
    }

    public function testReadSshKeyIsFlagged(): void
    {
        $policy = new SafeGuardPolicy(
            protectedReadPatterns: ['.ssh/id_'],
        );

        $decision = $this->classifier->classify('read', ['path' => '/home/user/.ssh/id_rsa'], $this->cwd, $policy);

        $this->assertSame(SafeGuardDecisionKind::ProtectedRead, $decision->kind);
    }

    public function testReadWithAtPrefixIsHandled(): void
    {
        $policy = new SafeGuardPolicy(
            protectedReadPatterns: ['.env.local'],
        );

        $decision = $this->classifier->classify('read', ['path' => '@.env.local'], $this->cwd, $policy);

        $this->assertSame(SafeGuardDecisionKind::ProtectedRead, $decision->kind);
    }

    // ── Unknown tools ──

    public function testUnknownToolIsAllowedByDefault(): void
    {
        $policy = new SafeGuardPolicy();

        $decision = $this->classifier->classify('view_image', ['path' => '/secret/file.png'], $this->cwd, $policy);

        $this->assertSame(SafeGuardDecisionKind::Allow, $decision->kind);
    }

    // ── Configurable tool names ──

    public function testCustomBashToolNameIsRespected(): void
    {
        $config = SafeGuardConfig::fromArray([
            'tool_names' => ['bash' => 'execute'],
        ]);
        $classifier = SafeGuardClassifier::fromConfig($config);
        $policy = new SafeGuardPolicy();

        // Default classifier still matches 'bash'
        $decision = $this->classifier->classify('bash', ['command' => 'rm -rf /'], $this->cwd, $policy);
        $this->assertSame(SafeGuardDecisionKind::Destructive, $decision->kind);

        // Custom classifier matches 'execute' as the bash tool
        $decision = $classifier->classify('execute', ['command' => 'rm -rf /'], $this->cwd, $policy);
        $this->assertSame(SafeGuardDecisionKind::Destructive, $decision->kind);
        $this->assertSame('execute', $decision->toolName);

        // Custom classifier does NOT match 'bash' anymore (it uses 'execute')
        $decision = $classifier->classify('bash', ['command' => 'rm -rf /'], $this->cwd, $policy);
        $this->assertSame(SafeGuardDecisionKind::Allow, $decision->kind);
    }

    // ── Decision convenience methods ──
}
