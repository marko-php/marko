<?php

declare(strict_types=1);

use Marko\Core\Id\RandomUuidGenerator;

it('generates a valid version 4 UUID', function (): void {
    $generator = new RandomUuidGenerator();
    $uuids = array_map(fn (): string => $generator->generate(), range(1, 100));

    expect($uuids)->each->toMatch(
        '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
    );
});

it('generates a different UUID on every call', function (): void {
    $generator = new RandomUuidGenerator();
    $uuids = array_map(fn (): string => $generator->generate(), range(1, 100));

    expect(array_unique($uuids))->toHaveCount(100);
});
