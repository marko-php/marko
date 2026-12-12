<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Media\Contracts\ImageProcessorInterface;
use Marko\MediaImagick\Driver\ImagickImageProcessor;
use Marko\Tests\PackageApps\PackageCase;

// Imagick and ImagickPixel have no import on purpose: importing a global class into this
// global-namespace file is a compile warning, which makes PHPUnit exit 1.
return new PackageCase(
    requiresExtension: 'imagick',
    use: function (Application $app): void {
        $source = getcwd() . '/storage/source.png';
        $canvas = new Imagick();
        $canvas->newImage(200, 100, new ImagickPixel('red'));
        $canvas->setImageFormat('png');
        $canvas->writeImage($source);
        $canvas->clear();

        $processor = $app->container->get(ImageProcessorInterface::class);
        $resized = $processor->resize($source, 100, 50);

        try {
            $size = getimagesize($resized);

            expect($processor)->toBeInstanceOf(ImagickImageProcessor::class)
                ->and($size)->not->toBeFalse()
                ->and([$size[0], $size[1], $size['mime']])->toBe([100, 50, 'image/png'])
                ->and(getimagesize($source)[0])->toBe(200);
        } finally {
            if (file_exists($resized)) {
                unlink($resized);
            }
        }
    },
);
