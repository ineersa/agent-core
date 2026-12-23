<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Tool\ImageProcessing;

use Ineersa\CodingAgent\Config\ImageToolConfig;
use Ineersa\CodingAgent\Tests\Support\ProjectDir;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\CodingAgent\Tool\ImageProcessing\ImageAttachmentProcessor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * @covers \Ineersa\CodingAgent\Tool\ImageProcessing\ImageAttachmentProcessor
 */
final class ImageAttachmentProcessorTest extends TestCase
{
    private ImageToolConfig $config;
    private ImageAttachmentProcessor $processor;
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->config = new ImageToolConfig(
            maxBytes: 10_485_760,
            maxWidth: 4096,
            maxHeight: 2000,
            maxDimension: 2000,
            encodedMaxBytes: 4_718_592,
            jpegQuality: 80,
            jpegMinQuality: 40,
        );

        $this->processor = new ImageAttachmentProcessor($this->config);

        $this->tmpDir = TestDirectoryIsolation::createOsTempDir('hatfield_view_image_proc_test');
    }

    protected function tearDown(): void
    {
        $this->rmDir($this->tmpDir);
    }

    /* ── Small images pass through unchanged ── */

    public function testSmallPngPassesThroughUnchanged(): void
    {
        $path = $this->tmpDir.'/small.png';
        $this->createPng(100, 100, $path);

        $result = $this->processor->process($path, 'image/png', 100, 100);

        $this->assertFalse($result['processed'], 'Small image should not be processed');
        $this->assertSame($path, $result['path']);
        $this->assertSame(100, $result['width']);
        $this->assertSame(100, $result['height']);
        $this->assertSame('image/png', $result['media_type']);
    }

    public function testSmallJpegPassesThroughUnchanged(): void
    {
        $path = $this->tmpDir.'/small.jpg';
        $this->createJpeg(100, 100, $path);

        $result = $this->processor->process($path, 'image/jpeg', 100, 100);

        $this->assertFalse($result['processed'], 'Small JPEG should not be processed');
        $this->assertSame($path, $result['path']);
    }

    /* ── Large images get resized ── */

    public function testLargePngIsResizedToMaxDimension(): void
    {
        if (!\extension_loaded('imagick') && !\extension_loaded('gd')) {
            $this->markTestSkipped('No image processing library available');
        }

        $path = $this->tmpDir.'/large.png';
        $this->createPng(3000, 2000, $path);

        $result = $this->processor->process($path, 'image/png', 3000, 2000);

        $this->assertTrue($result['processed'], 'Large image should be processed');
        $this->assertNotSame($path, $result['path'], 'Processed image should be a temp file, not the original');
        $this->assertLessThanOrEqual(2000, $result['width'], 'Width must be <= maxDimension');
        $this->assertLessThanOrEqual(2000, $result['height'], 'Height must be <= maxDimension');
        $this->assertFileExists($result['path']);
    }

    public function testLargeJpegIsResizedToMaxDimension(): void
    {
        if (!\extension_loaded('imagick') && !\extension_loaded('gd')) {
            $this->markTestSkipped('No image processing library available');
        }

        $path = $this->tmpDir.'/large.jpg';
        $this->createJpeg(3000, 1500, $path);

        $result = $this->processor->process($path, 'image/jpeg', 3000, 1500);

        $this->assertTrue($result['processed'], 'Large JPEG should be processed');
        $this->assertLessThanOrEqual(2000, $result['width']);
        $this->assertLessThanOrEqual(2000, $result['height']);
        $this->assertFileExists($result['path']);
    }

    /* ── Aspect ratio preservation ── */

    public function testAspectRatioIsPreservedAfterResize(): void
    {
        if (!\extension_loaded('imagick') && !\extension_loaded('gd')) {
            $this->markTestSkipped('No image processing library available');
        }

        $path = $this->tmpDir.'/aspect.png';
        $this->createPng(4000, 1000, $path);

        $result = $this->processor->process($path, 'image/png', 4000, 1000);

        $this->assertTrue($result['processed']);
        // Original aspect: 4:1. After resize to fit max 2000:
        // width = 2000 (clamped), height = 1000 * (2000/4000) = 500
        $this->assertSame(2000, $result['width']);
        $this->assertSame(500, $result['height']);
        $this->assertFileExists($result['path']);
    }

    /* ── Processor handles GD-only fallback ── */

    public function testProcessorWorksWithGdOnly(): void
    {
        if (!\extension_loaded('gd')) {
            $this->markTestSkipped('GD not available');
        }

        $path = $this->tmpDir.'/gd.png';
        $this->createPng(100, 100, $path);

        $result = $this->processor->process($path, 'image/png', 100, 100);

        $this->assertFalse($result['processed']);
        $this->assertSame($path, $result['path']);
    }

    /* ── Config-driven quality candidates ── */

    public function testEncodingCandidatesUseConfiguredQuality(): void
    {
        if (!\extension_loaded('imagick') && !\extension_loaded('gd')) {
            $this->markTestSkipped('No image processing library available');
        }

        // Use a moderate size image that needs resize but doesn't need massive
        // encoding loop iterations. 2500 wide → resize to 2000 → PNG candidate
        // should fit under default 4.7 MB limit in one pass.
        $config = new ImageToolConfig(
            maxBytes: 10_485_760,
            maxWidth: 4096,
            maxHeight: 2000,
            maxDimension: 2000,
            encodedMaxBytes: 4_718_592,
            jpegQuality: 70,
            jpegMinQuality: 30,
        );

        $processor = new ImageAttachmentProcessor($config);

        $path = $this->tmpDir.'/quality.png';
        $this->createPng(2500, 2000, $path);

        $result = $processor->process($path, 'image/png', 2500, 2000);

        $this->assertTrue($result['processed'], 'Image should be processed with custom quality config');
        $this->assertNotSame($path, $result['path']);
        $this->assertLessThanOrEqual(2000, $result['width']);
        $this->assertLessThanOrEqual(2000, $result['height']);
    }

    public function testExceedsEncodedLimitWarningPresentWhenLimitTiny(): void
    {
        if (!\extension_loaded('imagick') && !\extension_loaded('gd')) {
            $this->markTestSkipped('No image processing library available');
        }

        // Use a tiny encodedMaxBytes (1 byte) so the image will always exceed.
        // With a tiny image (20x20) the dimension loop exits immediately
        // (20 < 100), so this completes in one fallback pass — very fast.
        $config = new ImageToolConfig(
            maxBytes: 10_485_760,
            maxWidth: 4096,
            maxHeight: 2000,
            maxDimension: 2000,
            encodedMaxBytes: 1, // Any real image exceeds this
            jpegQuality: 80,
            jpegMinQuality: 40,
        );

        $processor = new ImageAttachmentProcessor($config);

        $path = $this->tmpDir.'/oversize_limit.png';
        $this->createPng(20, 20, $path);

        $result = $processor->process($path, 'image/png', 20, 20);

        $this->assertTrue($result['processed']);
        $this->assertArrayHasKey('exceeds_encoded_limit', $result);
        $this->assertTrue($result['exceeds_encoded_limit']);
        $this->assertArrayHasKey('warning', $result);
        $this->assertStringContainsString('may exceed provider size limits', $result['warning']);
    }

    /* ── Terminating fallbacks ── */

    #[DataProvider('libraryProvider')]
    public function testUnwritableCacheFallsBackToOriginalWithWarningAndLoggedReason(string $extension): void
    {
        $path = $this->tmpDir.'/unwritable.png';
        $this->createPng(400, 300, $path);
        // A regular file where the cache directory belongs blocks mkdir for any user, root included.
        file_put_contents($this->tmpDir.'/hatfield', '');

        ['result' => $result, 'records' => $records] = $this->processInChild($extension, $path, 400, 300, maxDimension: 200);

        $this->assertFalse($result['processed']);
        $this->assertSame($path, $result['path']);
        $this->assertSame([400, 300], [$result['width'], $result['height']]);
        $this->assertSame('Could not write processed image to temp cache.', $result['warning']);
        $this->assertArrayNotHasKey('exceeds_encoded_limit', $result);
        $this->assertCount(1, $records, 'Processing stops at the first failed write');
        $this->assertSame('image.cache_write_failed', $records[0]['context']['event_type']);
        $this->assertStringContainsString('mkdir', $records[0]['context']['error_message']);
    }

    #[DataProvider('libraryProvider')]
    public function testUnreachableEncodedLimitEndsWithWarning(string $extension): void
    {
        $path = $this->tmpDir.'/unreachable.png';
        $this->createPng(400, 300, $path);

        ['result' => $result] = $this->processInChild($extension, $path, 400, 300, encodedMaxBytes: 1);

        $this->assertTrue($result['exceeds_encoded_limit']);
        $this->assertStringContainsString('may exceed provider size limits', $result['warning']);
        $this->assertSame([400, 300], [$result['width'], $result['height']]);
    }

    /** @return iterable<string, array{string}> */
    public static function libraryProvider(): iterable
    {
        yield 'Imagick' => ['imagick'];
        yield 'GD' => ['gd'];
    }

    /**
     * Runs the processor in a child that loads only the given image library and
     * has a private system temporary directory. The timeout is a safety cap: a
     * loop that never ends must fail this test, not hang the suite.
     *
     * @return array{result: array<string, mixed>, records: list<array{level: string, message: string, context: array<string, mixed>}>}
     */
    private function processInChild(string $extension, string $path, int $width, int $height, int $maxDimension = ImageToolConfig::DEFAULT_MAX_DIMENSION, int $encodedMaxBytes = ImageToolConfig::DEFAULT_ENCODED_MAX_BYTES): array
    {
        if (!\extension_loaded($extension)) {
            $this->markTestSkipped($extension.' not available');
        }

        $code = <<<'PHP'
            [, $autoload, $path, $width, $height, $maxDimension, $encodedMaxBytes] = $argv;
            require $autoload;
            $logger = new Ineersa\AgentCore\Tests\Support\TestLogger();
            $config = new Ineersa\CodingAgent\Config\ImageToolConfig(maxDimension: (int) $maxDimension, encodedMaxBytes: (int) $encodedMaxBytes);
            $processor = new Ineersa\CodingAgent\Tool\ImageProcessing\ImageAttachmentProcessor($config, $logger);
            $result = $processor->process($path, 'image/png', (int) $width, (int) $height);
            echo json_encode(['result' => $result, 'records' => $logger->records], JSON_THROW_ON_ERROR);
            PHP;
        $process = new Process([
            \PHP_BINARY, '-n', '-d', 'display_errors=stderr', '-d', 'extension='.$extension, '-d', 'sys_temp_dir='.$this->tmpDir,
            '-r', $code, '--', ProjectDir::get().'/vendor/autoload.php', $path, (string) $width, (string) $height, (string) $maxDimension, (string) $encodedMaxBytes,
        ], timeout: 10);
        $process->mustRun();

        return json_decode($process->getOutput(), true, flags: \JSON_THROW_ON_ERROR);
    }

    /* ── Cache cleanup ── */

    private function createPng(int $width, int $height, string $path): void
    {
        $img = imagecreatetruecolor($width, $height);
        imagepng($img, $path);
        // imagedestroy is no-op since PHP 8.0, removed
    }

    private function createJpeg(int $width, int $height, string $path): void
    {
        $img = imagecreatetruecolor($width, $height);
        imagejpeg($img, $path, 90);
        // imagedestroy is no-op since PHP 8.0, removed
    }

    // ─── helpers ───

    private function rmDir(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }

        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($items as $item) {
            $item->isDir()
                ? rmdir((string) $item)
                : unlink((string) $item);
        }

        @rmdir($path);
    }
}
