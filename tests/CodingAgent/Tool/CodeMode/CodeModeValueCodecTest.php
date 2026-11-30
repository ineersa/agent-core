<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Tool\CodeMode;

use Ineersa\CodingAgent\Tool\CodeMode\CodeModeValueCodec;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(CodeModeValueCodec::class)]
final class CodeModeValueCodecTest extends TestCase
{
    public function testAcceptsJsonCompatibleScalarsAndArrays(): void
    {
        $this->assertNull(CodeModeValueCodec::assertEncodable(null, 'value'));
        $this->assertTrue(CodeModeValueCodec::assertEncodable(true, 'value'));
        $this->assertSame(7, CodeModeValueCodec::assertEncodable(7, 'value'));
        $this->assertSame(1.5, CodeModeValueCodec::assertEncodable(1.5, 'value'));
        $this->assertSame('ok', CodeModeValueCodec::assertEncodable('ok', 'value'));
        $this->assertSame(['a' => 1], CodeModeValueCodec::assertEncodable(['a' => 1], 'value'));
    }

    public function testOptInPreservesJsonObjectsAndKeepsDefaultClosed(): void
    {
        $value = [(object) ['0' => [new \stdClass(), []]]];
        $hasObjects = false;
        $this->assertSame('[{"0":[{},[]]}]', json_encode(CodeModeValueCodec::inspectJsonData($value, 'value', $hasObjects), \JSON_THROW_ON_ERROR));
        $this->assertTrue($hasObjects);
        $this->assertSame(['plain' => 42], CodeModeValueCodec::inspectJsonData(['plain' => 42], 'value', $hasObjects));
        $this->assertFalse($hasObjects);
        $this->expectExceptionMessage('value contains an unsupported IPC value.');
        CodeModeValueCodec::assertEncodable($value, 'value');
    }

    public function testOptInRejectsUnsafeObjectsAndText(): void
    {
        $cycle = new \stdClass();
        $cycle->self = $cycle;
        $hook = new class extends \stdClass implements \JsonSerializable {
            public function jsonSerialize(): mixed
            {
                throw new \LogicException('Serialization hook must not be invoked.');
            }
        };
        foreach ([
            [$cycle, 'Tool call failed: its result could not be safely inspected.'],
            [(object) ["bad\x80" => 1], CodeModeValueCodec::MALFORMED_MESSAGE],
            [(object) ['good' => "bad\x80"], CodeModeValueCodec::MALFORMED_MESSAGE],
            [$hook, 'value contains an unsupported IPC value.'],
        ] as [$value, $expected]) {
            $hasObjects = false;
            try {
                CodeModeValueCodec::inspectJsonData($value, 'value', $hasObjects);
                $this->fail('Unsafe value was accepted.');
            } catch (\RuntimeException $error) {
                $this->assertSame($expected, $error->getMessage());
            }
        }
    }

    public function testRejectsCyclicArraysBeforeHanging(): void
    {
        $cycle = [];
        $cycle['self'] = &$cycle;

        try {
            CodeModeValueCodec::assertEncodable($cycle, 'value');
            $this->fail('Expected RuntimeException for cyclic array');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Tool call failed: its result could not be safely inspected.', $exception->getMessage());
        }
    }

    public function testRejectsInvalidUtf8WithoutSubstitution(): void
    {
        try {
            CodeModeValueCodec::assertEncodable("bad\x80text", 'value');
            $this->fail('Expected RuntimeException for invalid UTF-8');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Tool call failed: its result contained malformed UTF-8.', $exception->getMessage());
        }
    }

    public function testRejectsObjectsWithPrivateStateInsteadOfPublicPropertyLeak(): void
    {
        $object = new class {
            private string $secret = 'hidden';
            public string $visible = 'public';
        };

        try {
            CodeModeValueCodec::assertEncodable($object, 'value');
            $this->fail('Expected RuntimeException for unsupported object');
        } catch (\RuntimeException $exception) {
            $this->assertSame('value contains an unsupported IPC value.', $exception->getMessage());
        }
    }

    public function testRejectsJsonSerializableWithoutInvokingSerialization(): void
    {
        $calls = 0;
        $object = new class($calls) implements \JsonSerializable {
            public function __construct(private int &$calls)
            {
            }

            public function jsonSerialize(): mixed
            {
                ++$this->calls;

                return ['n' => $this->calls];
            }
        };

        try {
            CodeModeValueCodec::assertEncodable($object, 'value');
            $this->fail('Expected RuntimeException for JsonSerializable object');
        } catch (\RuntimeException $exception) {
            $this->assertSame('value contains an unsupported IPC value.', $exception->getMessage());
        }

        $this->assertSame(0, $calls, 'Rejected objects must never execute serialization hooks');
    }
}
