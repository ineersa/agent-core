<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Extension;

use Ineersa\HatfieldExt\Hatfield360\Validator\MailFrameValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Exception\ValidationFailedException;

final class MailFrameValidatorTest extends TestCase
{
    public function testReadingPreservesFutureFieldsAndRejectsMalformedValues(): void
    {
        $validator = new MailFrameValidator();
        $reading = ['view' => 'reply', 'content' => 'reply', 'nextCursor' => null, 'totalLength' => null, 'incomplete' => true, 'future' => 'retained'];
        $frame = ['type' => 'result', 'id' => 1, 'ok' => true, 'worker' => 'heron', 'reading' => $reading];
        $this->assertSame($reading, $validator->decode(json_encode($frame, \JSON_THROW_ON_ERROR))->reading);
        foreach ([['view' => 'other'], ['content' => null], ['incomplete' => 'true'], ['totalLength' => -1], ['nextCursor' => 42]] as $invalid) {
            try {
                $validator->decode(json_encode(array_replace($frame, ['reading' => array_replace($reading, $invalid)]), \JSON_THROW_ON_ERROR));
                $this->fail('Malformed reading must be rejected.');
            } catch (ValidationFailedException $exception) {
                $this->assertStringContainsString('reading', $exception->getMessage());
            }
        }
    }

    public function testRecentCanBeEmptyOrAbsent(): void
    {
        $validator = new MailFrameValidator();
        $this->assertSame([], $validator->decode('{"type":"result","id":1,"ok":true,"agents":[],"recent":[]}')->recent);
        $this->assertNull($validator->decode('{"type":"result","id":1,"ok":true,"agents":[]}')->recent);
    }

    public function testWorkerLaunchReceiptFieldsTolerateMalformedValues(): void
    {
        $validator = new MailFrameValidator();
        $full = $validator->decode('{"type":"result","id":1,"ok":true,"worker":"heron","provider":"hatfield","requested":{"model":"gpt-5","reasoning":null}}');
        $this->assertSame('hatfield', $full->provider);
        $this->assertTrue($full->requestedPresent);
        $this->assertSame(['model' => 'gpt-5', 'reasoning' => null], $full->requested);

        $unknown = $validator->decode('{"type":"result","id":1,"ok":true,"worker":"heron","provider":"claude","requested":null}');
        $this->assertSame('claude', $unknown->provider);
        $this->assertTrue($unknown->requestedPresent);
        $this->assertNull($unknown->requested);

        $malformed = $validator->decode('{"type":"result","id":1,"ok":true,"worker":"heron","provider":42,"requested":["bad"],"requestedPresent":true}');
        $this->assertSame('heron', $malformed->worker);
        $this->assertNull($malformed->provider);
        $this->assertFalse($malformed->requestedPresent);
        $this->assertNull($malformed->requested);
    }

    public function testAgyProviderIsAcceptedInAgentsClosedAndRecent(): void
    {
        $validator = new MailFrameValidator();
        $frame = [
            'type' => 'result',
            'id' => 1,
            'ok' => true,
            'agents' => [[
                'name' => 'falcon-1',
                'provider' => 'agy',
                'project' => 'agent-core',
                'cwd' => '/work',
                'title' => 'AGY session',
                'state' => 'idle',
                'receiving' => true,
                'you' => false,
                'worker' => true,
                'lead' => 'wren-1',
                'yours' => true,
            ]],
            'closed' => [[
                'name' => 'falcon-2',
                'provider' => 'agy',
                'folder' => 'agent-core',
            ]],
            'recent' => [[
                'session' => '11111111-2222-4333-8444-555555555555',
                'provider' => 'agy',
                'folder' => 'agent-core',
                'title' => 'Saved AGY session',
                'lastActivity' => '2026-12-10T20:00:00.000Z',
            ]],
        ];

        $decoded = $validator->decode(json_encode($frame, \JSON_THROW_ON_ERROR));
        $this->assertSame('agy', $decoded->agents[0]['provider']);
        $this->assertSame('agy', $decoded->closed[0]['provider']);
        $this->assertSame('agy', $decoded->recent[0]['provider']);
    }

    public static function invalidRecent(): iterable
    {
        yield 'null list' => [null];
        yield 'not a list' => ['bad'];
        yield 'null entry' => [[null]];
        $entry = ['session' => 'saved', 'provider' => 'hatfield', 'folder' => 'work', 'title' => null, 'lastActivity' => '2026-12-02T14:00:00.000Z'];
        foreach (['session', 'provider', 'folder', 'title', 'lastActivity'] as $field) {
            $missing = $entry;
            unset($missing[$field]);
            yield 'missing '.$field => [[$missing]];
            yield 'invalid '.$field => [[[...$entry, $field => 42]]];
        }
        yield 'unknown provider' => [[[...$entry, 'provider' => 'unknown']]];
    }

    #[DataProvider('invalidRecent')]
    public function testMalformedRecentIsRejected(mixed $recent): void
    {
        $this->expectException(ValidationFailedException::class);
        (new MailFrameValidator())->decode(json_encode(['type' => 'result', 'id' => 1, 'ok' => true, 'agents' => [], 'recent' => $recent], \JSON_THROW_ON_ERROR));
    }
}
