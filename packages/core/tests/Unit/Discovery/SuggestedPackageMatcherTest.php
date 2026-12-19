<?php

declare(strict_types=1);

use Marko\Core\Discovery\SuggestedPackageMatcher;

it('matches the array cache driver to its package name', function (): void {
    expect(new SuggestedPackageMatcher()->matches('marko/cache-array', 'Marko\\Cache\\Memory\\X'))->toBeTrue();
});
