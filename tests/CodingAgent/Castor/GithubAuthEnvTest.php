<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Castor;

use Ineersa\CodingAgent\Tests\Support\ProjectDir;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Thesis: the GitHub token handed to Symfony CLI and Composer comes from
 * GITHUB_TOKEN, then from the login `gh` confirms, and is never assumed. Composer
 * receives COMPOSER_AUTH only when it reports no token of its own, so an existing
 * Composer configuration keeps winning and its errors stay visible. The token
 * reaches a tool through the environment of its process only: never its command
 * line, never a failure report.
 *
 * Every test calls the helpers in a fresh PHP process, as a Castor task does: the
 * token is resolved once per process, and what reaches stderr can be checked. The
 * only gh and composer on PATH are fakes written by the test; no real tool runs.
 */
final class GithubAuthEnvTest extends TestCase
{
    private const GH_TOKEN = 'gho_from_gh';

    /** What `gh auth status` prints for a token GitHub rejects; it never contains the token. */
    private const REJECTED_LOGIN = "github.com\n  X Failed to log in to github.com using token (GH_TOKEN)\n  - Active account: true\n  - The token in GH_TOKEN is invalid.";

    /** Leads the `auth status` body: like the real gh, the fake answers about a token only when given one through GH_TOKEN. */
    private const GH_SEES_TOKEN = '[ "${GH_TOKEN:-}" = '.self::GH_TOKEN.' ] || exit 99; ';

    /** What `gh auth token` prints when nobody is logged in on github.com. */
    private const GH_NOT_LOGGED_IN = 'no oauth token found for github.com';

    private const COMPOSER_WITHOUT_TOKEN = 'echo "github-oauth.github.com is not defined." >&2; exit 1';

    private const GH_ASKED = "auth token --hostname github.com\nauth status --hostname github.com\n";

    private const TOKEN_WITH_UNUSABLE_CHARACTERS = 'The GitHub token has characters Composer does not accept, so Composer runs without it.';

    /** The helper calls, run by runHelper() at global scope of a fresh PHP process. */
    private const GITHUB_TOKEN_CALL = '\CastorTasks\github_token()';

    private const GITHUB_TOKEN_CALLS = '[\CastorTasks\github_token(), \CastorTasks\github_token()]';

    private const QUIET_COMMAND_RESULT = '(static function () { $p = \CastorTasks\run_quiet_command_with_environment(%s, %s); return [$p->getExitCode(), $p->getOutput(), $p->isSuccessful()]; })()';

    private string $bin = '';

    protected function setUp(): void
    {
        $this->bin = TestDirectoryIsolation::createOsTempDir('github-auth-');
    }

    protected function tearDown(): void
    {
        TestDirectoryIsolation::removeDirectory($this->bin);
    }

    public function testPresetGithubTokenIsPassedOnUntouchedWithoutConsultingGh(): void
    {
        $gh = $this->fakeGhLoggedIn();

        $process = $this->runHelper(self::GITHUB_TOKEN_CALL, ['GITHUB_TOKEN' => 'gho_preset']);

        $this->assertSame('gho_preset', $this->returned($process));
        $this->assertSame('', $this->calls($gh));
    }

    public function testEmptyPresetGithubTokenIsPassedOnAsItIs(): void
    {
        $gh = $this->fakeGhLoggedIn();

        $process = $this->runHelper(self::GITHUB_TOKEN_CALL, ['GITHUB_TOKEN' => '']);

        // Set is set: an empty GITHUB_TOKEN leaves the tools without a token rather than with gh's.
        $this->assertSame('', $this->returned($process));
        $this->assertSame('', $this->calls($gh));
    }

    public function testGhTokenIsUsedWhenGhConfirmsTheLogin(): void
    {
        $gh = $this->fakeGhLoggedIn();

        $process = $this->runHelper(self::GITHUB_TOKEN_CALL);

        $this->assertSame(self::GH_TOKEN, $this->returned($process));
        $this->assertSame(self::GH_ASKED, $this->calls($gh));
        $this->assertSame('', $process->getErrorOutput());
    }

    public function testNoTokenAndNothingPrintedWhenGhIsNotLoggedIn(): void
    {
        $gh = $this->fakeGhNotLoggedIn();

        $process = $this->runHelper(self::GITHUB_TOKEN_CALL);

        $this->assertNull($this->returned($process));
        // gh's own notice is not repeated: not being logged in is no news.
        $this->assertSame('', $process->getErrorOutput());
        $this->assertSame("auth token --hostname github.com\n", $this->calls($gh));
    }

    public function testNoTokenAndGhReportWhenTheStoredTokenIsRejected(): void
    {
        $gh = $this->fakeGhWithRejectedToken();

        $process = $this->runHelper(self::GITHUB_TOKEN_CALL);

        $this->assertNull($this->returned($process));
        $this->assertSame(self::REJECTED_LOGIN."\n", $process->getErrorOutput());
        $this->assertSame(self::GH_ASKED, $this->calls($gh));
    }

    public function testRejectedLoginReportNeverContainsTheToken(): void
    {
        // Go's HTTP/2 debugging, when enabled in the environment, logs request headers as gh makes its request.
        $this->fake('gh', [
            'auth status' => self::GH_SEES_TOKEN.'echo '.escapeshellarg('http2: Transport encoding header "authorization" = "token '.self::GH_TOKEN.'"').' >&2; echo '.escapeshellarg(self::REJECTED_LOGIN).' >&2; exit 1',
            'auth token' => 'echo '.self::GH_TOKEN,
        ]);

        $process = $this->runHelper(self::GITHUB_TOKEN_CALL);

        $this->assertNull($this->returned($process));
        $this->assertSame(
            'http2: Transport encoding header "authorization" = "token [token]"'."\n".self::REJECTED_LOGIN."\n",
            $process->getErrorOutput(),
        );
    }

    #[DataProvider('ghWithoutToken')]
    public function testNoTokenAndNothingPrintedWhenGhCannotProvideOne(array $gh): void
    {
        if ([] !== $gh) {
            $this->fake('gh', $gh);
        }

        $process = $this->runHelper(self::GITHUB_TOKEN_CALL);

        $this->assertNull($this->returned($process));
        $this->assertSame('', $process->getErrorOutput());
    }

    /** @return iterable<string, array{array<string, string>}> */
    public static function ghWithoutToken(): iterable
    {
        yield 'gh is not installed' => [[]];
        yield 'gh prints nothing' => [['auth token' => 'exit 0']];
        yield 'gh prints nothing and claims the login is fine' => [['auth status' => 'exit 0', 'auth token' => 'exit 0']];
    }

    #[DataProvider('ghFailingForAnotherReason')]
    public function testNoTokenAndGhReportWhenGhCannotHandOutATokenForAnotherReason(string $failure, string $report): void
    {
        $gh = $this->fake('gh', ['auth token' => $failure]);

        $process = $this->runHelper(self::GITHUB_TOKEN_CALL);

        $this->assertNull($this->returned($process));
        // The reason no token is used must not disappear — and a token gh prints before failing is not used.
        $this->assertSame($report."\n", $process->getErrorOutput());
        $this->assertSame("auth token --hostname github.com\n", $this->calls($gh));
    }

    /** @return iterable<string, array{string, string}> */
    public static function ghFailingForAnotherReason(): iterable
    {
        yield 'keyring cannot be read' => ['echo "failed to read token from keyring: locked" >&2; exit 1', 'failed to read token from keyring: locked'];
        yield 'a token is printed, then gh fails naming it' => [
            'echo '.self::GH_TOKEN.'; echo "gh: failed, token '.self::GH_TOKEN.' left behind" >&2; exit 1',
            'gh: failed, token [token] left behind',
        ];
    }

    public function testGhIsAskedOncePerProcess(): void
    {
        $gh = $this->fakeGhLoggedIn();

        $process = $this->runHelper(self::GITHUB_TOKEN_CALLS);

        $this->assertSame([self::GH_TOKEN, self::GH_TOKEN], $this->returned($process));
        $this->assertSame(self::GH_ASKED, $this->calls($gh));
    }

    public function testRejectedLoginIsReportedOncePerProcess(): void
    {
        $gh = $this->fakeGhWithRejectedToken();

        $process = $this->runHelper(self::GITHUB_TOKEN_CALLS);

        $this->assertSame([null, null], $this->returned($process));
        $this->assertSame(self::REJECTED_LOGIN."\n", $process->getErrorOutput());
        $this->assertSame(self::GH_ASKED, $this->calls($gh));
    }

    public function testLookupThatDoesNotFinishIsReportedAndYieldsNothing(): void
    {
        // Never answers; with only shell builtins, so PATH needs no other entry.
        file_put_contents($this->bin.'/hangs', "#!/bin/sh\nwhile :; do :; done\n");
        chmod($this->bin.'/hangs', 0o755);

        $process = $this->runHelper('\CastorTasks\run_token_probe(["hangs"], null, [], 0.2)');

        $this->assertNull($this->returned($process));
        $report = "hangs did not finish, running on without a GitHub token: The process \"'hangs'\" exceeded the timeout of";
        $this->assertStringContainsString($report, $process->getErrorOutput());
    }

    public function testComposerAuthAlreadyInTheEnvironmentIsLeftAlone(): void
    {
        $gh = $this->fakeGhLoggedIn();
        $composer = $this->fakeComposer(self::COMPOSER_WITHOUT_TOKEN);

        $process = $this->composerAuth(['COMPOSER_AUTH' => '{"github-oauth":{"github.com":"gho_preset"}}']);

        $this->assertSame([], $this->returned($process));
        $this->assertSame('', $this->calls($composer));
        $this->assertSame('', $this->calls($gh));
    }

    public function testTokenConfiguredInComposerWinsOverGh(): void
    {
        $gh = $this->fakeGhLoggedIn();
        $this->fakeComposer('echo gho_configured; exit 0');

        $process = $this->composerAuth();

        $this->assertSame([], $this->returned($process));
        $this->assertSame('', $this->calls($gh));
    }

    #[DataProvider('composerFailuresLeftAlone')]
    public function testComposerFailureOtherThanAMissingTokenIsLeftAlone(array $composer): void
    {
        $gh = $this->fakeGhLoggedIn();
        if ([] !== $composer) {
            $this->fake('composer', $composer);
        }

        $process = $this->composerAuth();

        $this->assertSame([], $this->returned($process));
        $this->assertSame('', $this->calls($gh));
    }

    /** @return iterable<string, array{array<string, string>}> */
    public static function composerFailuresLeftAlone(): iterable
    {
        yield 'composer is not installed' => [[]];
        yield 'composer rejects the configured token' => [
            ['config --no-interaction' => 'echo "Your github oauth token for github.com contains invalid characters" >&2; exit 1'],
        ];
    }

    #[DataProvider('tokenSource')]
    public function testTokenBecomesComposerAuthWhenComposerHasNoToken(array $environment, string $expected): void
    {
        $this->fakeGhLoggedIn();
        $this->fakeComposer(self::COMPOSER_WITHOUT_TOKEN);

        $process = $this->composerAuth($environment);

        $env = $this->returned($process);
        $this->assertIsArray($env);
        $this->assertSame(['COMPOSER_AUTH'], array_keys($env));
        $this->assertSame(
            ['github-oauth' => ['github.com' => $expected]],
            json_decode($env['COMPOSER_AUTH'], true, 512, \JSON_THROW_ON_ERROR),
        );
    }

    /** @return iterable<string, array{array<string, string>, string}> */
    public static function tokenSource(): iterable
    {
        yield 'from gh' => [[], self::GH_TOKEN];
        yield 'preset GITHUB_TOKEN' => [['GITHUB_TOKEN' => 'gho_preset'], 'gho_preset'];
    }

    #[DataProvider('tokenComposerWouldPrint')]
    public function testTokenComposerWouldPrintIsNotHandedToIt(string $token): void
    {
        $gh = $this->fakeGhLoggedIn();
        $this->fakeComposer(self::COMPOSER_WITHOUT_TOKEN);

        $process = $this->composerAuth(['GITHUB_TOKEN' => $token]);

        $this->assertSame([], $this->returned($process));
        $this->assertSame(self::TOKEN_WITH_UNUSABLE_CHARACTERS."\n", $process->getErrorOutput());
        $this->assertSame('', $this->calls($gh));
    }

    /** @return iterable<string, array{string}> */
    public static function tokenComposerWouldPrint(): iterable
    {
        // Composer rejects everything but letters, digits, dots and underscores — and echoes what it rejects.
        yield 'hyphen' => ['gho_bad-token'];
        yield 'space' => ['gho_bad token'];
        yield 'line break' => ["gho_bad\ntoken"];
    }

    public function testNoComposerAuthForAnEmptyPresetToken(): void
    {
        $gh = $this->fakeGhLoggedIn();
        $composer = $this->fakeComposer(self::COMPOSER_WITHOUT_TOKEN);

        $process = $this->composerAuth(['GITHUB_TOKEN' => '']);

        $this->assertSame([], $this->returned($process));
        $this->assertSame('', $process->getErrorOutput());
        $this->assertSame("config --no-interaction --no-plugins github-oauth.github.com\n", $this->calls($composer));
        $this->assertSame('', $this->calls($gh));
    }

    #[DataProvider('loginWithoutUsableToken')]
    public function testNoComposerAuthWithoutAToken(array $gh, string $stderr): void
    {
        if ([] !== $gh) {
            $this->fake('gh', $gh);
        }
        $composer = $this->fakeComposer(self::COMPOSER_WITHOUT_TOKEN);

        $process = $this->composerAuth();

        $this->assertSame([], $this->returned($process));
        $this->assertSame($stderr, $process->getErrorOutput());
        $this->assertSame("config --no-interaction --no-plugins github-oauth.github.com\n", $this->calls($composer));
    }

    /** @return iterable<string, array{array<string, string>, string}> */
    public static function loginWithoutUsableToken(): iterable
    {
        yield 'gh is not installed' => [[], ''];
        yield 'gh is not logged in' => [['auth token' => 'echo '.escapeshellarg(self::GH_NOT_LOGGED_IN).' >&2; exit 1'], ''];
        yield 'gh prints a token but fails' => [['auth token' => 'echo '.self::GH_TOKEN.'; echo "gh: failed" >&2; exit 1'], 'gh: failed'."\n"];
        yield 'gh is logged in but its token is rejected' => [
            [
                'auth status' => self::GH_SEES_TOKEN.'echo '.escapeshellarg(self::REJECTED_LOGIN).' >&2; exit 1',
                'auth token' => 'echo '.self::GH_TOKEN,
            ],
            self::REJECTED_LOGIN."\n",
        ];
    }

    public function testComposerIsAskedAboutItsTokenWithTheBinaryAndDirectoryOfTheRealRun(): void
    {
        $project = $this->bin.'/project';
        mkdir($project);
        // Not what PATH resolves `composer` to: the binary must be the one the real run uses.
        $probe = $this->fake(
            'composer-binary',
            ['config --no-interaction' => 'pwd >> '.escapeshellarg($this->bin.'/composer-binary.called')],
        );

        $process = $this->composerAuth([], $this->bin.'/composer-binary', $project);

        $this->assertSame([], $this->returned($process));
        $this->assertSame(
            "config --no-interaction --no-plugins github-oauth.github.com\n".$project."\n",
            file_get_contents($probe),
        );
    }

    #[DataProvider('environmentOfAStartedCommand')]
    public function testCommandStartedWithAnEnvironmentReceivesItThroughTheProcessOnly(array $environment, string $seen): void
    {
        $symfony = $this->fake('symfony', ['lsp:check' => 'printf "%s" "${GITHUB_TOKEN:-unset}"; exit 3']);

        $process = $this->runHelper(
            \sprintf(self::QUIET_COMMAND_RESULT, var_export('symfony lsp:check', true), var_export($environment, true)),
        );

        // The command's arguments are untouched, whatever its exit code, and the tool saw the environment.
        $this->assertSame([3, $seen, false], $this->returned($process));
        $this->assertSame("lsp:check\n", $this->calls($symfony));
    }

    /** @return iterable<string, array{array<string, string>, string}> */
    public static function environmentOfAStartedCommand(): iterable
    {
        yield 'added' => [['GITHUB_TOKEN' => 'gho_handed'], 'gho_handed'];
        yield 'nothing added, nothing inherited' => [[], 'unset'];
    }

    public function testCheckedCommandReceivesTheEnvironmentThroughTheProcessOnly(): void
    {
        $symfony = $this->fake('composer', ['update' => 'printf "%s" "${COMPOSER_AUTH:-unset}"']);

        $process = $this->runHelper(
            \sprintf(
                '\CastorTasks\run_checked(%s, null, %s)',
                var_export('composer update', true),
                var_export(['COMPOSER_AUTH' => '{"github-oauth":{"github.com":"gho_handed"}}'], true),
            ),
        );

        $this->assertSame('{"github-oauth":{"github.com":"gho_handed"}}', $this->returned($process));
        $this->assertSame("update\n", $this->calls($symfony));
    }

    public function testCheckedCommandFailureReportNamesTheCommandAndOutputButNotTheEnvironment(): void
    {
        $this->fake('composer', ['update' => 'printf "update failed with %s" "${COMPOSER_AUTH:+a token}" >&2; exit 2']);

        $process = $this->runHelper(
            \sprintf(
                '(static function () { try { \CastorTasks\run_checked(%s, null, %s); } catch (\RuntimeException $e) { return $e->getMessage(); } return "no failure"; })()',
                var_export('composer update', true),
                var_export(['COMPOSER_AUTH' => 'gho_handed'], true),
            ),
        );

        $report = $this->returned($process);
        $this->assertIsString($report);
        $this->assertStringContainsString('composer update', $report);
        $this->assertStringContainsString('exit 2', $report);
        $this->assertStringContainsString('update failed with a token', $report);
        $this->assertStringNotContainsString('gho_handed', $report);
    }

    public function testCommandRunWithEnvironmentWritesItsOutputThroughAndTakesTheEnvironmentThroughTheProcessOnly(): void
    {
        $composer = $this->fake('composer', [
            'update' => 'printf "standard output sees %s" "${COMPOSER_AUTH:-nothing}"; printf "error output" >&2',
        ]);

        $process = $this->runHelper(
            \sprintf(
                '(static function () { \CastorTasks\run_with_environment(%s, %s); return "completed"; })()',
                var_export('composer update', true),
                var_export(['COMPOSER_AUTH' => 'gho_handed'], true),
            ),
        );

        // Written through as it comes, ahead of whatever the task prints afterwards.
        $this->assertSame('standard output sees gho_handed["completed"]', $process->getOutput());
        $this->assertSame('error output', $process->getErrorOutput());
        $this->assertSame("update\n", $this->calls($composer));
    }

    public function testCommandRunWithEnvironmentFailsAfterTheOutputNamingTheCommandButNotTheEnvironment(): void
    {
        $this->fake('composer', [
            'update' => 'printf "update failed with %s" "${COMPOSER_AUTH:+a token}" >&2; exit 2',
        ]);

        $process = $this->runHelper(
            \sprintf(
                '(static function () { try { \CastorTasks\run_with_environment(%s, %s); } catch (\RuntimeException $e) { return $e->getMessage(); } return "no failure"; })()',
                var_export('composer update', true),
                var_export(['COMPOSER_AUTH' => 'gho_handed'], true),
            ),
        );

        $this->assertSame('Command failed (exit 2): composer update', $this->returned($process));
        $this->assertSame('update failed with a token', $process->getErrorOutput());
    }

    public function testCommandRunWithEnvironmentRunsInTheGivenDirectory(): void
    {
        $process = $this->runHelper(
            \sprintf(
                '(static function () { \CastorTasks\run_with_environment(%s, [], %s); return "completed"; })()',
                var_export('pwd -P', true),
                var_export($this->bin, true),
            ),
        );

        $this->assertSame((realpath($this->bin) ?: $this->bin)."\n[\"completed\"]", $process->getOutput());
    }

    private function fakeGhLoggedIn(): string
    {
        return $this->fake('gh', [
            'auth status' => self::GH_SEES_TOKEN.'exit 0',
            'auth token' => 'echo "'.self::GH_TOKEN.'  "',
        ]);
    }

    private function fakeGhNotLoggedIn(): string
    {
        return $this->fake('gh', [
            'auth status' => 'echo "You are not logged into any GitHub hosts. To log in, run: gh auth login" >&2; exit 1',
            'auth token' => 'echo '.escapeshellarg(self::GH_NOT_LOGGED_IN).' >&2; exit 1',
        ]);
    }

    private function fakeGhWithRejectedToken(): string
    {
        return $this->fake('gh', [
            'auth status' => self::GH_SEES_TOKEN.'echo '.escapeshellarg(self::REJECTED_LOGIN).' >&2; exit 1',
            'auth token' => 'echo '.self::GH_TOKEN,
        ]);
    }

    private function fakeComposer(string $configResult): string
    {
        // Composer is asked about its token before any is passed, so it must never see COMPOSER_AUTH here.
        return $this->fake('composer', ['config --no-interaction' => '[ -z "${COMPOSER_AUTH:-}" ] || exit 99; '.$configResult]);
    }

    /**
     * Runs $call, which uses the Castor helpers, in a fresh PHP process and returns
     * it: getOutput() holds the JSON-encoded result, getErrorOutput() everything
     * that reached stderr. PATH holds only the fakes, and the token variables are
     * absent unless a test sets them.
     *
     * @param array<string, string> $environment token variables to set for the helper
     */
    private function runHelper(string $call, array $environment = []): Process
    {
        $project = ProjectDir::get();
        $process = new Process(
            [
                \PHP_BINARY,
                '-d',
                'display_errors=stderr',
                '-r',
                'require '.var_export($project.'/vendor/autoload.php', true)
                .'; require '.var_export($project.'/.castor/helpers.php', true)
                .'; echo json_encode(['.$call.']);',
            ],
            $project,
            $environment + ['PATH' => $this->bin, 'GITHUB_TOKEN' => false, 'GH_TOKEN' => false, 'COMPOSER_AUTH' => false],
        );
        $process->run();
        $this->assertSame(0, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());

        return $process;
    }

    private function composerAuth(array $environment = [], string $composerBin = 'composer', ?string $cwd = null): Process
    {
        return $this->runHelper(
            \sprintf(
                '\CastorTasks\composer_github_auth_env(%s, %s)',
                var_export($composerBin, true),
                var_export($cwd ?? $this->bin, true),
            ),
            $environment,
        );
    }

    private function returned(Process $process): mixed
    {
        $result = json_decode($process->getOutput(), true, 512, \JSON_THROW_ON_ERROR);
        \assert(\is_array($result) && \array_key_exists(0, $result));

        return $result[0];
    }

    /** @return string the arguments of every call to the fake, one call per line */
    private function calls(string $called): string
    {
        return is_file($called) ? file_get_contents($called) : '';
    }

    /**
     * Puts a fake executable into $this->bin, the only PATH entry. It appends its
     * arguments to <name>.called and then runs the body given for its first two
     * arguments, the second one optional. Only shell builtins are used, so PATH
     * needs no other entry.
     *
     * @param array<string, string> $cases body to run, by the first two arguments
     *
     * @return string the file the arguments of every call are appended to
     */
    private function fake(string $name, array $cases): string
    {
        $called = $this->bin.'/'.$name.'.called';
        $script = "#!/bin/sh\n"
            .'printf \'%s\\n\' "$*" >> '.escapeshellarg($called)."\n"
            ."case \"\$1\${2:+ \$2}\" in\n";
        foreach ($cases as $arguments => $body) {
            $script .= escapeshellarg($arguments).') '.$body." ;;\n";
        }
        file_put_contents($this->bin.'/'.$name, $script."esac\n");
        chmod($this->bin.'/'.$name, 0o755);

        return $called;
    }
}
