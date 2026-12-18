<?php

declare(strict_types=1);

namespace Marko\MediaImagick\Config;

use Marko\Config\Attributes\ConfigKey;
use Marko\Config\Attributes\ConfigSection;
use Marko\Config\Attributes\ListOf;

#[ConfigSection('media-imagick')]
readonly class ImagickConfig
{
    /** @var array<string> Upper case, whatever case the config file uses */
    public array $allowedRasterFormats;

    /**
     * @param array<string> $allowedRasterFormats
     */
    public function __construct(
        #[ListOf('string')] array $allowedRasterFormats,
        #[ConfigKey('limits.max_width')] public int $maxWidth,
        #[ConfigKey('limits.max_height')] public int $maxHeight,
        #[ConfigKey('limits.max_pixels')] public int $maxPixels,
        #[ConfigKey('limits.max_frames')] public int $maxFrames,
        #[ConfigKey('limits.memory_bytes')] public int $memoryBytes,
        #[ConfigKey('limits.map_bytes')] public int $mapBytes,
        #[ConfigKey('limits.disk_bytes')] public int $diskBytes,
        #[ConfigKey('limits.time_seconds')] public int $timeSeconds,
    ) {
        $this->allowedRasterFormats = array_map(strtoupper(?), $allowedRasterFormats);
    }
}
