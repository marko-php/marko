<?php

declare(strict_types=1);

namespace Marko\Media\Config;

use Marko\Config\Attributes\ConfigSection;
use Marko\Config\Attributes\ListOf;

#[ConfigSection('media')]
readonly class MediaConfig
{
    /**
     * @param string $disk The filesystem disk uploads are written to
     * @param array<string> $allowedMimeTypes
     * @param array<string> $allowedExtensions
     * @param array<string, array<string>> $mimeExtensionMap The extensions each allowed MIME type may carry
     */
    public function __construct(
        public string $disk,
        public int $maxFileSize,
        #[ListOf('string')] public array $allowedMimeTypes,
        #[ListOf('string')] public array $allowedExtensions,
        public array $mimeExtensionMap,
    ) {}
}
