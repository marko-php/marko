<?php

declare(strict_types=1);

use Marko\Routing\Http\Response;
use Marko\Validation\Rules\Date;

it('accepts a date from a JSON response', function (): void {
    $body = json_decode(
        Response::json(
            ['at' => new DateTimeImmutable('2026-12-18 09:30:00', new DateTimeZone('America/New_York'))],
        )->body(),
        true,
    );

    expect($body['at'])->toBe('2026-12-18T09:30:00-05:00')
        ->and(new Date()->passes('at', $body['at'], []))->toBeTrue()
        ->and(new Date('Y-m-d\TH:i:sP')->passes('at', $body['at'], []))->toBeTrue();
});
