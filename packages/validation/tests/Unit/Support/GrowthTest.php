<?php

declare(strict_types=1);

use Marko\Validation\Tests\Support\Growth;

it('reports about 1 for work that grows linearly', function (): void {
    $ratio = Growth::ratio(
        static function (int $size): void {
            $sum = 0;

            for ($i = 0; $i < $size; $i++) {
                $sum += $i % 7;
            }
        },
        20000,
    );

    expect($ratio)->toBeLessThan(2.0, "linear work reported a ratio of $ratio");
});

it('reports about the size factor for work that grows quadratically', function (): void {
    $ratio = Growth::ratio(
        static function (int $size): void {
            $sum = 0;

            for ($i = 0; $i < $size; $i++) {
                for ($j = 0; $j < $size; $j++) {
                    $sum += $j % 7;
                }
            }
        },
        400,
    );

    expect($ratio)->toBeGreaterThan(4.0, "quadratic work reported a ratio of $ratio")
        ->toBeLessThan(16.0, "quadratic work reported a ratio of $ratio");
});
