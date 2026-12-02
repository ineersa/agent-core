<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Extension;

use Ineersa\HatfieldExt\Hatfield360\Validator\MailFrameValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Exception\ValidationFailedException;

final class MailFrameValidatorTest extends TestCase
{
    public function testRecentCanBeEmptyOrAbsent(): void
    {
        $validator = new MailFrameValidator();
        $this->assertSame([], $validator->decode('{"type":"result","id":1,"ok":true,"agents":[],"recent":[]}')->recent);
        $this->assertNull($validator->decode('{"type":"result","id":1,"ok":true,"agents":[]}')->recent);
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
