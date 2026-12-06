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
 * Composer configuration keeps winning and its errors stay visible.
 *
 * Every test calls the helpers in a fresh PHP process, as a Castor task does: the
 * token is resolved once per process, and what reaches stderr can be checked. The
 * only gh and composer on PATH are fakes written by the test; no real tool runs.
 */
final class GithubAuthEnvTest extends TestCase
{
    private const GH_TOKEN = 'gho_from-gh';

    /** What `gh auth status` prints for a token GitHub rejects; it never contains the token. */
    private const REJECTED_LOGIN = "github.com\n  X Failed to log in to github.com using token (GH_TOKEN)\n  - Active account: true\n  - The token in GH_TOKEN is invalid.";

    /** Leads the `auth status` body: like the real gh, the fake answers about a token only when given one through GH_TOKEN. */
    private const GH_SEES_TOKEN = '[ "${GH_TOKEN:-}" = '.self::GH_TOKEN.' ] || exit 99; ';

    private const COMPOSER_WITHOUT_TOKEN = 'echo "github-oauth.github.com is not defined." >&2; exit 1';

    private const GH_ASKED = "auth token --hostname github.com\nauth status --hostname github.com\n";

    /** The helper calls, run by runHelper() at global scope of a fresh PHP process. */
    private const GITHUB_TOKEN_CALL = '\CastorTasks\github_token()';

    private const GITHUB_TOKEN_CALLS = '[\CastorTasks\github_token(), \CastorTasks\github_token()]';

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
        yield 'gh fails' => [['auth token' => 'echo "gh: failed" >&2; exit 1']];
        yield 'gh confirms the login but prints no token' => [['auth status' => 'exit 0', 'auth token' => 'exit 1']];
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
        yield 'gh is not logged in' => [['auth token' => 'exit 1'], ''];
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
            'auth token' => 'exit 1',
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
        return $this->fake('composer', ['config --no-interaction' => $configResult]);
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
     * arguments. Only shell builtins are used, so PATH needs no other entry.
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
            ."case \"\$1 \$2\" in\n";
        foreach ($cases as $arguments => $body) {
            $script .= escapeshellarg($arguments).') '.$body." ;;\n";
        }
        file_put_contents($this->bin.'/'.$name, $script."esac\n");
        chmod($this->bin.'/'.$name, 0o755);

        return $called;
    }
}
