<?php

declare(strict_types=1);

return [
    // Formats accepted as input (detected from magic bytes before ImageMagick
    // reads the file) and as convert() targets. Only raster formats the
    // sniffer in marko/media recognises can be listed: JPEG, PNG, GIF, WEBP,
    // AVIF, HEIC, TIFF, BMP.
    'allowed_raster_formats' => ['JPEG', 'PNG', 'GIF', 'WEBP', 'AVIF'],

    // ImageMagick resource limits, applied before every read. Images larger
    // than max_width x max_height or max_pixels, or with more than max_frames
    // frames, are rejected before decoding.
    'limits' => [
        'max_width' => 16384,
        'max_height' => 16384,
        'max_pixels' => 50_000_000,
        'max_frames' => 100,
        'memory_bytes' => 268_435_456,
        'map_bytes' => 536_870_912,
        'disk_bytes' => 1_073_741_824,
        'time_seconds' => 60,
    ],
];
