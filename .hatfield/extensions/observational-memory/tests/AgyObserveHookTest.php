<?php

declare(strict_types=1);

namespace Ineersa\HatfieldExt\ObservationalMemory\Tests;

use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\Hatfield\ExtensionApi\Exec\ExecInterface;
use Ineersa\Hatfield\ExtensionApi\Exec\ExecResultDTO;
use Ineersa\HatfieldExt\ObservationalMemory\Agy\AgyObserveHook;
use Ineersa\HatfieldExt\ObservationalMemory\Claude\ClaudeOmSettingsProvider;
use Ineersa\HatfieldExt\ObservationalMemory\Claude\ClaudeTranscriptLineCounter;
use Ineersa\HatfieldExt\ObservationalMemory\Tests\Support\OmTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class AgyObserveHookTest extends OmTestCase
{
    private const string SESSION = '0f8fad5b-d9cb-469f-a165-70867728950e';
    private const string PARENT_SESSION = '11111111-2222-4333-8444-555555555555';

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = $this->directory.'/my_project.v2';
        mkdir($this->root.'/.git', 0o750, true);
        mkdir($this->root.'/.hatfield');
        file_put_contents($this->root.'/.hatfield/settings.yaml', "extensions:\n    settings:\n        observational_memory:\n            librarian: {url: 'http://librarian.test:8093/_mcp', timeout_seconds: 30}\n");
    }

    public function testSendsContentFreeAgyObserveSignalWithBoundedTimeout(): void
    {
        $requests = [];
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests): MockResponse {
            $requests[] = [$method, $url, $options];

            return new MockResponse('{"ok":true,"contract_version":1,"status":"queued"}', ['http_code' => 202]);
        });
        // AGY reports transcript_full.jsonl; when adjacent transcript.jsonl exists,
        // count transcript.jsonl so end_seq matches Librarian's reader.
        $transcript = $this->transcript("{\"a\":1}\n\n{\"b\":2}\n{\"partial\"", 'transcript_full.jsonl');
        file_put_contents(\dirname($transcript).'/transcript.jsonl', "{\"a\":1}\n\n{\"b\":2}\n{\"partial\"");
        $logger = new TestLogger();

        $this->hook($http, $logger)->handle($this->input($transcript));

        $this->assertSame([], $logger->records);
        $this->assertCount(1, $requests);
        [$method, $url, $options] = $requests[0];
        $this->assertSame('POST', $method);
        $this->assertSame('http://librarian.test:8093/api/om/v1/observe', $url);
        $this->assertContains('X-Librarian-Project: '.$this->root, $options['headers']);
        $this->assertSame(5.0, $options['max_duration']);
        $this->assertSame(
            ['contract_version' => 1, 'source_kind' => 'agy', 'session_id' => self::SESSION, 'end_seq' => 3],
            json_decode($options['body'], true, flags: \JSON_THROW_ON_ERROR),
        );
    }

    public function testCountsIncrementallyAcrossTurnsAndPrunesStaleCursorsOnce(): void
    {
        $endSeqs = [];
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$endSeqs): MockResponse {
            $endSeqs[] = json_decode($options['body'], true, flags: \JSON_THROW_ON_ERROR)['end_seq'];

            return new MockResponse('{"ok":true,"contract_version":1,"status":"queued"}', ['http_code' => 202]);
        });
        $transcript = $this->transcript("{}\n{}\n");
        $cursorDir = $this->directory.'/cursors';
        mkdir($cursorDir, 0o750, true);
        $staleCursor = $cursorDir.'/22222222-2222-4333-8444-555555555555.json';
        file_put_contents($staleCursor, '{}');
        touch($staleCursor, time() - (31 * 86_400));

        $hook = $this->hook($http, new TestLogger());
        $hook->handle($this->input($transcript));
        $this->assertFileDoesNotExist($staleCursor);
        $this->assertFileExists($cursorDir.'/.last-prune');

        // A second stale cursor created right after is skipped until the prune interval elapses.
        $secondStale = $cursorDir.'/33333333-2222-4333-8444-555555555555.json';
        file_put_contents($secondStale, '{}');
        touch($secondStale, time() - (31 * 86_400));

        file_put_contents($transcript, "{}\n", \FILE_APPEND);
        $hook->handle($this->input($transcript));

        $this->assertSame([2, 3], $endSeqs);
        $this->assertFileExists($secondStale);
    }

    public function testSkipsSubagentConversationsWithoutObserving(): void
    {
        $transcript = $this->transcript("{}\n");
        $logger = new TestLogger();

        $this->hook($this->noRequests(), $logger)->handle($this->input($transcript, rootConversationId: self::PARENT_SESSION));

        $this->assertSame([], $logger->records);
    }

    #[DataProvider('inertCases')]
    public function testDoesNothingOutsideItsScope(string $case): void
    {
        $transcript = $this->transcript("{}\n");
        $projectDir = $this->root;
        $worktree = false;
        match ($case) {
            'unconfigured' => unlink($this->root.'/.hatfield/settings.yaml'),
            'started in subdirectory' => mkdir($projectDir = $this->root.'/src'),
            'missing transcript' => unlink($transcript),
            'empty transcript' => file_put_contents($transcript, '{"partial"'),
            'linked worktree' => $worktree = true,
        };
        $logger = new TestLogger();

        $this->hook($this->noRequests(), $logger, $worktree)->handle($this->input($transcript, cwd: $projectDir));

        $this->assertSame([], $logger->records);
    }

    public static function inertCases(): iterable
    {
        foreach (['unconfigured', 'started in subdirectory', 'missing transcript', 'empty transcript', 'linked worktree'] as $case) {
            yield $case => [$case];
        }
    }

    #[DataProvider('mismatchedTranscripts')]
    public function testTranscriptOutsideExpectedBrainLayoutIsReported(string $path): void
    {
        $logger = new TestLogger();

        $this->hook($this->noRequests(), $logger)->handle($this->input($path));

        $this->assertCount(1, $logger->records);
        $this->assertSame('om.agy.transcript_path_mismatch', $logger->records[0]['message']);
        $this->assertSame(self::SESSION, $logger->records[0]['context']['session_id']);
    }

    public static function mismatchedTranscripts(): iterable
    {
        yield 'wrong filename' => ['/brain/'.self::SESSION.'/.system_generated/logs/other.jsonl'];
        yield 'wrong logs parent' => ['/brain/'.self::SESSION.'/.system_generated/transcript.jsonl'];
        yield 'other session uuid' => ['/brain/'.self::PARENT_SESSION.'/.system_generated/logs/transcript.jsonl'];
    }

    #[DataProvider('invalidInputs')]
    public function testInvalidHookInputIsLoggedWithoutContent(string $input): void
    {
        $logger = new TestLogger();

        $this->hook($this->noRequests(), $logger)->handle($input);

        $this->assertCount(1, $logger->records);
        $this->assertSame('om.agy.observe_hook_failed', $logger->records[0]['message']);
        $this->assertStringNotContainsString('secret-prompt', json_encode($logger->records, \JSON_THROW_ON_ERROR));
    }

    public static function invalidInputs(): iterable
    {
        yield 'not json' => ['secret-prompt'];
        yield 'missing conversationId' => ['{"transcriptPath":"/secret-prompt/transcript.jsonl","cwd":"/tmp"}'];
        yield 'non-uuid conversationId' => ['{"conversationId":"../secret-prompt","transcriptPath":"/tmp/transcript.jsonl","cwd":"/tmp"}'];
        yield 'relative transcriptPath' => ['{"conversationId":"'.self::SESSION.'","transcriptPath":"secret-prompt.jsonl","cwd":"/tmp"}'];
        yield 'relative cwd' => ['{"conversationId":"'.self::SESSION.'","transcriptPath":"/tmp/transcript.jsonl","cwd":"secret-prompt"}'];
    }

    public function testLibrarianFailureIsLoggedAndNeverThrown(): void
    {
        $logger = new TestLogger();

        $this->hook(new MockHttpClient(new MockResponse('', ['http_code' => 503])), $logger)->handle($this->input($this->transcript("{}\n")));

        $this->assertCount(1, $logger->records);
        $this->assertSame('om.librarian.observe_failed', $logger->records[0]['message']);
        $this->assertSame(self::SESSION, $logger->records[0]['context']['session_id']);
        $this->assertSame(1, $logger->records[0]['context']['end_seq']);
    }

    private function hook(MockHttpClient $http, TestLogger $logger, bool $worktree = false): AgyObserveHook
    {
        $exec = $this->createStub(ExecInterface::class);
        if ($worktree) {
            mkdir($this->directory.'/common/worktree', 0o750, true);
            $exec->method('exec')->willReturn(new ExecResultDTO($this->directory.'/common/worktree'."\n".$this->directory.'/common', '', 0));
        } else {
            $exec->method('exec')->willReturn(new ExecResultDTO($this->root.'/.git'."\n".$this->root.'/.git', '', 0));
        }

        return new AgyObserveHook(new ClaudeOmSettingsProvider(null), new ClaudeTranscriptLineCounter($this->directory.'/cursors', $logger), $exec, $logger, $http);
    }

    private function noRequests(): MockHttpClient
    {
        return new MockHttpClient(static function (): never {
            self::fail('No Librarian request expected.');
        });
    }

    private function transcript(string $content, string $filename = 'transcript.jsonl'): string
    {
        $directory = $this->directory.'/brain/'.self::SESSION.'/.system_generated/logs';
        if (!is_dir($directory)) {
            mkdir($directory, 0o750, true);
        }
        $path = $directory.'/'.$filename;
        file_put_contents($path, $content);

        return $path;
    }

    private function input(string $transcript, ?string $cwd = null, string $rootConversationId = self::SESSION): string
    {
        return json_encode([
            'conversationId' => self::SESSION,
            'rootConversationId' => $rootConversationId,
            'transcriptPath' => $transcript,
            'cwd' => $cwd ?? $this->root,
            'hookEventName' => 'Stop',
        ], \JSON_THROW_ON_ERROR);
    }
}
