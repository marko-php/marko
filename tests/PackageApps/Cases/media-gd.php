<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Media\Contracts\ImageProcessorInterface;
use Marko\MediaGd\Driver\GdImageProcessor;
use Marko\Tests\PackageApps\PackageCase;

return new PackageCase(
    use: function (Application $app): void {
        $source = getcwd() . '/storage/source.png';
        $canvas = imagecreatetruecolor(200, 100);
        imagefill($canvas, 0, 0, (int) imagecolorallocate($canvas, 200, 30, 30));
        imagepng($canvas, $source);

        $processor = $app->container->get(ImageProcessorInterface::class);
        $resized = $processor->resize($source, 100, 50);

        try {
            $size = getimagesize($resized);

            expect($processor)->toBeInstanceOf(GdImageProcessor::class)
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
