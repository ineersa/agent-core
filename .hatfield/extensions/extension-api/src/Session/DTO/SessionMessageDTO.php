<?php

declare(strict_types=1);

namespace Ineersa\Hatfield\ExtensionApi\Session\DTO;

/** A model-visible automatic message an extension delivers to the selected session. */
final readonly class SessionMessageDTO
{
    /**
     * @param string                $source  stable extension-owned provenance ID, such as "hatfield-360"
     * @param string                $label   transcript header, such as "Agent mail from heron"
     * @param string                $text    the complete text the model receives
     * @param array<string, string> $details presentation-only fields shown when automatic messages are expanded
     * @param string|null           $preview collapsed transcript preview; the first line of the text when null
     */
    public function __construct(
        public string $source,
        public string $label,
        public string $text,
        public array $details = [],
        public ?string $preview = null,
    ) {
    }
}
