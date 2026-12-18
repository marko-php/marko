<?php

declare(strict_types=1);

use Marko\Config\ConfigHydrator;
use Marko\Config\Exceptions\ConfigSectionException;
use Marko\MediaImagick\Config\ImagickConfig;
use Marko\Testing\Fake\FakeConfigRepository;

/**
 * The values of the shipped config file, keyed the way the config repository holds them (flat dot keys).
 *
 * @return array<string, mixed>
 */
function shippedImagickValues(): array
{
    $configFile = require dirname(__DIR__, 3) . '/config/media-imagick.php';
    $values = [];

    foreach ($configFile as $key => $value) {
        if ($key === 'limits') {
            foreach ($value as $limit => $amount) {
                $values["media-imagick.limits.$limit"] = $amount;
            }

            continue;
        }

        $values["media-imagick.$key"] = $value;
    }

    return $values;
}

describe('ImagickConfig', function (): void {
    it('hydrates ImagickConfig from the shipped config file', function (): void {
        $configFile = require dirname(__DIR__, 3) . '/config/media-imagick.php';
        $limits = $configFile['limits'];

        $config = new ConfigHydrator(new FakeConfigRepository(shippedImagickValues()))->hydrate(ImagickConfig::class);

        expect($config->allowedRasterFormats)->toBe($configFile['allowed_raster_formats'])
            ->and($config->maxWidth)->toBe($limits['max_width'])
            ->and($config->maxHeight)->toBe($limits['max_height'])
            ->and($config->maxPixels)->toBe($limits['max_pixels'])
            ->and($config->maxFrames)->toBe($limits['max_frames'])
            ->and($config->memoryBytes)->toBe($limits['memory_bytes'])
            ->and($config->mapBytes)->toBe($limits['map_bytes'])
            ->and($config->diskBytes)->toBe($limits['disk_bytes'])
            ->and($config->timeSeconds)->toBe($limits['time_seconds']);
    });

    it('stores the allowed raster formats of ImagickConfig in upper case', function (): void {
        $hydrate = fn (mixed $formats): ImagickConfig => new ConfigHydrator(new FakeConfigRepository([
            ...shippedImagickValues(),
            'media-imagick.allowed_raster_formats' => $formats,
        ]))->hydrate(ImagickConfig::class);

        expect($hydrate(['jpeg', 'Png'])->allowedRasterFormats)->toBe(['JPEG', 'PNG'])
            ->and(fn () => $hydrate(['first' => 'jpeg']))
            ->toThrow(ConfigSectionException::class, 'media-imagick.allowed_raster_formats');
    });
});
