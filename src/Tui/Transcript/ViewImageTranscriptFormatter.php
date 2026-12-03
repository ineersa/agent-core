<?php

declare(strict_types=1);

namespace Ineersa\Tui\Transcript;

/**
 * Compact transcript lines for tool attachment metadata.
 *
 * Symfony TUI in this project has no public ImageWidget for inline terminal previews;
 * do not emit Kitty/iTerm/sixel escapes from transcript rendering.
 */
final class ViewImageTranscriptFormatter
{
    /**
     * @param array<string, mixed> $data
     *
     * @return list<string>
     */
    public function formatToolResultLines(array $data): array
    {
        $lines = [];
        $path = $data['path'] ?? null;
        if (\is_string($path) && '' !== $path) {
            $lines[] = 'path: '.$path;
        }

        $media = $data['media_type'] ?? null;
        if (\is_string($media) && '' !== $media) {
            $lines[] = 'media: '.$media;
        }

        $width = $data['width'] ?? null;
        $height = $data['height'] ?? null;
        if (\is_int($width) && \is_int($height) && $width > 0 && $height > 0) {
            $lines[] = \sprintf('size: %dx%d', $width, $height);
        }

        $bytes = $data['bytes'] ?? null;
        if (\is_int($bytes) && $bytes >= 0) {
            $lines[] = 'bytes: '.$bytes;
        }

        if (true === ($data['processed_dimensions'] ?? false) || 1 === ($data['processed_dimensions'] ?? null)) {
            $lines[] = 'processed: resized for provider';
        }

        $warning = $data['warning'] ?? null;
        if (\is_string($warning) && '' !== $warning) {
            $lines[] = 'warning: '.$warning;
        }

        return $lines;
    }
}
