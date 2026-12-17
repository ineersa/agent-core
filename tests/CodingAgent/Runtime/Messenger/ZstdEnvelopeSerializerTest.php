<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Runtime\Messenger;

use Ineersa\AgentCore\Domain\Message\AgentMessage;
use Ineersa\AgentCore\Domain\Message\ExecuteCompactionStep;
use Ineersa\AgentCore\Domain\Message\ExecuteLlmStep;
use Ineersa\CodingAgent\Runtime\Exception\ZstdCodecUnavailableException;
use Ineersa\CodingAgent\Runtime\Messenger\ZstdEnvelopeSerializer;
use Ineersa\CodingAgent\Tests\Support\ProjectDir;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Psr\Container\ContainerInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Messenger\Stamp\BusNameStamp;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\ErrorDetailsStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Symfony\Component\Process\Process;

/**
 * @covers \Ineersa\CodingAgent\Runtime\Messenger\ZstdEnvelopeSerializer
 */
final class ZstdEnvelopeSerializerTest extends IsolatedKernelTestCase
{
    private const int BUDGET = 1_000_000_000;

    #[RequiresPhpExtension('zstd')]
    public function testOnlyTheLlmTransportCompresses(): void
    {
        self::bootKernel();
        // Symfony wraps each transport serializer in a pass-through SigningSerializer.
        $locator = self::getContainer()->get('messenger.transport.serializer_locator');
        $this->assertInstanceOf(ContainerInterface::class, $locator);
        $envelope = self::largeEnvelopes()->current()[0];
        $native = (new PhpSerializer())->encode($envelope);

        $llm = $locator->get('llm');
        $this->assertInstanceOf(SerializerInterface::class, $llm);
        $this->assertSame(zstd_compress($native['body'], 3), $llm->encode($envelope)['body']);
        foreach (['run_control', 'tool'] as $transport) {
            $serializer = $locator->get($transport);
            $this->assertInstanceOf(SerializerInterface::class, $serializer);
            $this->assertSame($native, $serializer->encode($envelope), $transport);
        }
    }

    /**
     * @return iterable<string, array{Envelope}>
     */
    public static function largeEnvelopes(): iterable
    {
        $stamps = [
            new BusNameStamp('agent.execution.bus'),
            new DelayStamp(250),
            new RedeliveryStamp(2),
            new ErrorDetailsStamp(\RuntimeException::class, 7, 'provider said "slow down"'),
        ];
        $history = self::history(48);

        yield 'llm step' => [new Envelope(new ExecuteLlmStep('run-z', 3, 'step-z', 2, 'idem-z', 'tools-z', $history), $stamps)];
        // Bodies of 16 to 64 KiB declare their size in the two-byte Frame_Content_Size field.
        yield 'mid-size llm step' => [new Envelope(new ExecuteLlmStep('run-m', 1, 'step-m', 1, 'idem-m', 'tools-m', self::history(3)), $stamps)];
        yield 'compaction step' => [new Envelope(new ExecuteCompactionStep(
            'run-c', 4, 'step-c', 1, 'idem-c', 'model-c', ['reasoning' => ['effort' => 'high']],
            $history, \array_slice($history, -4), 44, 4, 44, 123_456, 'threshold', true, ['hook' => ['nested' => [1, 2.5, null, true]]],
        ), $stamps)];
    }

    #[DataProvider('largeEnvelopes')]
    #[RequiresPhpExtension('zstd')]
    public function testLargeEnvelopesCompressDeterministicallyAndDecodeExactly(Envelope $envelope): void
    {
        $native = (new PhpSerializer())->encode($envelope);
        $encoded = $this->serializer()->encode($envelope);

        $this->assertSame(zstd_compress($native['body'], 3), $encoded['body']);
        $this->assertSame(['Content-Encoding' => 'zstd'], $encoded['headers']);
        $this->assertLessThan(\strlen($native['body']) / 4, \strlen($encoded['body']));
        $this->assertGreaterThan(16_384, \strlen($native['body']));

        $decoded = $this->serializer()->decode($encoded);

        $this->assertEquals($envelope->getMessage(), $decoded->getMessage());
        $this->assertEquals($envelope->all(), $decoded->all());
        $this->assertEquals((new PhpSerializer())->decode($native), $decoded);
    }

    #[RequiresPhpExtension('zstd')]
    public function testSmallAndUnprofitableBodiesStayNative(): void
    {
        $small = new Envelope(new ExecuteLlmStep('run-s', 1, 'step-s', 1, 'idem-s', 'tools-s', [new AgentMessage('user', [['type' => 'text', 'text' => 'hi']])]));
        $this->assertSame((new PhpSerializer())->encode($small), $this->serializer()->encode($small));

        $randomBody = random_bytes(200_000);
        $inner = $this->createStub(SerializerInterface::class);
        $inner->method('encode')->willReturn(['body' => $randomBody, 'headers' => ['type' => 'opaque']]);
        $this->assertSame(['body' => $randomBody, 'headers' => ['type' => 'opaque']], (new ZstdEnvelopeSerializer($inner, self::BUDGET))->encode($small));
    }

    #[RequiresPhpExtension('zstd')]
    public function testBodiesAboveTheBudgetStayNativeForTheBrokerRefusal(): void
    {
        $envelope = self::largeEnvelopes()->current()[0];
        $native = (new PhpSerializer())->encode($envelope);

        $this->assertSame($native, (new ZstdEnvelopeSerializer(new PhpSerializer(), \strlen($native['body']) - 1))->encode($envelope));
    }

    public function testPlainEnvelopesDecodeThroughTheNativeSerializer(): void
    {
        $envelope = self::largeEnvelopes()->current()[0];
        $native = (new PhpSerializer())->encode($envelope);

        $this->assertEquals((new PhpSerializer())->decode($native), $this->serializer()->decode($native));
        $this->assertEquals((new PhpSerializer())->decode($native), $this->serializer()->decode($native + ['headers' => ['type' => 'x']]));
    }

    /**
     * @return iterable<string, array{\Closure(string): array{body: string, headers: array<string, string>}, string, int}>
     */
    public static function undecodableEnvelopes(): iterable
    {
        yield 'unsupported encoding' => [
            static fn (string $frame): array => ['body' => $frame, 'headers' => ['Content-Encoding' => 'gzip']],
            'Unsupported llm envelope encoding "gzip".',
            self::BUDGET,
        ];
        yield 'not a zstd frame' => [
            static fn (string $frame): array => ['body' => 'not zstd', 'headers' => ['Content-Encoding' => 'zstd']],
            'The zstd llm envelope does not declare its decompressed size.',
            self::BUDGET,
        ];
        yield 'truncated frame header' => [
            static fn (string $frame): array => ['body' => substr($frame, 0, 6), 'headers' => ['Content-Encoding' => 'zstd']],
            'The zstd llm envelope does not declare its decompressed size.',
            self::BUDGET,
        ];
        yield 'streamed frame without size' => [
            static function (): array {
                $stream = zstd_compress_init(3);

                return ['body' => zstd_compress_add($stream, str_repeat('b', 100_000), false).zstd_compress_add($stream, '', true), 'headers' => ['Content-Encoding' => 'zstd']];
            },
            'The zstd llm envelope does not declare its decompressed size.',
            self::BUDGET,
        ];
        yield 'eight-byte declared size above budget' => [
            // Frame_Header_Descriptor 0xC0: 8-byte Frame_Content_Size after a Window_Descriptor.
            static fn (string $frame): array => ['body' => "\x28\xB5\x2F\xFD\xC0\x00".pack('P', 8_589_934_592), 'headers' => ['Content-Encoding' => 'zstd']],
            'The zstd llm envelope declares 8589934592 decompressed bytes, above the 1000000000-byte payload budget.',
            self::BUDGET,
        ];
        yield 'one-byte declared size above budget' => [
            static fn (string $frame): array => ['body' => zstd_compress(str_repeat('b', 100), 3), 'headers' => ['Content-Encoding' => 'zstd']],
            'The zstd llm envelope declares 100 decompressed bytes, above the 99-byte payload budget.',
            99,
        ];
        yield 'declared size above budget' => [
            static fn (string $frame): array => ['body' => $frame, 'headers' => ['Content-Encoding' => 'zstd']],
            'The zstd llm envelope declares 1000000 decompressed bytes, above the 999999-byte payload budget.',
            999_999,
        ];
        yield 'declared size smaller than data' => [
            static fn (string $frame): array => ['body' => substr($frame, 0, 5).pack('V', 1000).substr($frame, 9), 'headers' => ['Content-Encoding' => 'zstd']],
            'Could not zstd-decompress the llm envelope: zstd_uncompress(): Destination buffer is too small',
            self::BUDGET,
        ];
        yield 'truncated frame' => [
            static fn (string $frame): array => ['body' => substr($frame, 0, -3), 'headers' => ['Content-Encoding' => 'zstd']],
            'Could not zstd-decompress the llm envelope: expected 1000000 bytes, got 917504.',
            self::BUDGET,
        ];
    }

    /**
     * @param \Closure(string): array{body: string, headers: array<string, string>} $encode
     */
    #[DataProvider('undecodableEnvelopes')]
    #[RequiresPhpExtension('zstd')]
    public function testUndecodableEnvelopesFailWithTheActualErrorAndKeepTheOriginal(\Closure $encode, string $error, int $budget): void
    {
        $encoded = $encode(zstd_compress(str_repeat('b', 1_000_000), 3));

        $failure = (new ZstdEnvelopeSerializer(new PhpSerializer(), $budget))->decode($encoded)->getMessage();

        $this->assertInstanceOf(MessageDecodingFailedException::class, $failure);
        $this->assertSame($error, $failure->getMessage());
        $this->assertSame($encoded, $failure->encodedEnvelope);
    }

    /**
     * Extension versions differ in how they size zstd_uncompress() output. A frame declaring
     * 200 KB that expands to 64 MiB must stop at the declared size, before buffering it.
     */
    #[RequiresPhpExtension('zstd')]
    public function testDecompressionStopsAtTheDeclaredSize(): void
    {
        $stream = zstd_compress_init(3);
        $frame = '';
        for ($i = 0; $i < 64; ++$i) {
            $frame .= zstd_compress_add($stream, str_repeat('a', 1_048_576), false);
        }
        $frame .= zstd_compress_add($stream, '', true);
        // Insert a 4-byte Frame_Content_Size of 200000 into the streamed frame's header.
        $encoded = ['body' => substr($frame, 0, 4)."\x80".$frame[5].pack('V', 200_000).substr($frame, 6), 'headers' => ['Content-Encoding' => 'zstd']];

        memory_reset_peak_usage();
        $before = memory_get_usage();
        $failure = $this->serializer()->decode($encoded)->getMessage();

        $this->assertInstanceOf(MessageDecodingFailedException::class, $failure);
        $this->assertStringStartsWith('Could not zstd-decompress the llm envelope: ', $failure->getMessage());
        $this->assertLessThan(16 * 1_048_576, memory_get_peak_usage() - $before);
    }

    #[RequiresPhpExtension('zstd')]
    public function testCorruptDecompressedBodyFailsInTheNativeSerializer(): void
    {
        $encoded = ['body' => zstd_compress(str_repeat('not a serialized envelope ', 2_000), 3), 'headers' => ['Content-Encoding' => 'zstd']];

        $failure = $this->serializer()->decode($encoded)->getMessage();

        $this->assertInstanceOf(MessageDecodingFailedException::class, $failure);
        $this->assertStringStartsWith('Could not decode', $failure->getMessage());
    }

    /**
     * Only a PHP process without the extension can prove the optional-codec contract: the
     * extension cannot be unloaded in-process. "php -n" drops the INI-loaded extension.
     */
    #[RequiresPhpExtension('zstd')]
    public function testRuntimeWithoutZstdWritesPlainAndRefusesCompressedDeliveries(): void
    {
        $probe = new Process([\PHP_BINARY, '-n', '-r', 'echo extension_loaded("zstd") ? "yes" : "no";']);
        if ('yes' === $probe->mustRun()->getOutput()) {
            $this->markTestSkipped('The test PHP has built-in zstd even without INI files.');
        }

        $envelope = self::largeEnvelopes()->current()[0];
        $work = TestDirectoryIsolation::createProjectTempDir('zstd-envelope');
        try {
            $fixture = $work.'/compressed.ser';
            file_put_contents($fixture, serialize($this->serializer()->encode($envelope)));
            file_put_contents($work.'/envelope.ser', serialize($envelope));
            $script = <<<'PHP'
                require $argv[1];
                $serializer = new Ineersa\CodingAgent\Runtime\Messenger\ZstdEnvelopeSerializer(new Symfony\Component\Messenger\Transport\Serialization\PhpSerializer(), 1000000000);
                $envelope = unserialize(file_get_contents($argv[3]));
                $plain = (new Symfony\Component\Messenger\Transport\Serialization\PhpSerializer())->encode($envelope);
                $result = ['plain' => $serializer->encode($envelope) === $plain];
                $result['decoded'] = $serializer->decode($plain)->getMessage()::class;
                try {
                    $serializer->decode(unserialize(file_get_contents($argv[2])));
                } catch (Throwable $e) {
                    $result['error'] = [$e::class, $e->getMessage()];
                }
                echo json_encode($result);
                PHP;
            $process = new Process([\PHP_BINARY, '-n', '-r', $script, ProjectDir::get().'/vendor/autoload.php', $fixture, $work.'/envelope.ser']);
            $process->setTimeout(10)->mustRun();

            $this->assertSame([
                'plain' => true,
                'decoded' => ExecuteLlmStep::class,
                'error' => [ZstdCodecUnavailableException::class, ZstdCodecUnavailableException::MESSAGE],
            ], json_decode($process->getOutput(), true, flags: \JSON_THROW_ON_ERROR));
        } finally {
            TestDirectoryIsolation::removeDirectory($work);
        }
    }

    private function serializer(): ZstdEnvelopeSerializer
    {
        return new ZstdEnvelopeSerializer(new PhpSerializer(), self::BUDGET);
    }

    /**
     * Synthetic text/tool history with repeated structure and varying values.
     *
     * @return list<AgentMessage>
     */
    private static function history(int $turns): array
    {
        $messages = [];
        for ($i = 0; $i < $turns; ++$i) {
            $code = '';
            for ($line = 0; $line < 40; ++$line) {
                $code .= \sprintf("    public function method%d_%d(int \$value): int { return \$value * %d; } // ünïcødé %s\n", $i, $line, $line + $i, md5("$i:$line"));
            }
            $messages[] = new AgentMessage('user', [['type' => 'text', 'text' => "Turn $i: please refactor the class below.\n"]]);
            $messages[] = new AgentMessage('assistant', [
                ['type' => 'text', 'text' => "Reading file $i."],
                ['type' => 'tool_call', 'id' => "call-$i", 'name' => 'read', 'arguments' => ['path' => "src/File$i.php", 'limit' => 400]],
            ], new \DateTimeImmutable('2026-12-17T10:00:00+00:00'));
            $messages[] = new AgentMessage('tool', [['type' => 'text', 'text' => "<?php\nfinal class File$i\n{\n$code}\n"]], null, null, "call-$i", 'read', ['bytes' => \strlen($code)], false, ['nested' => ['turn' => $i]]);
        }

        return $messages;
    }
}
