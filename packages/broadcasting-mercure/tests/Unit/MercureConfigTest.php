<?php

declare(strict_types=1);

use Marko\Broadcasting\Mercure\MercureConfig;
use Time\Duration;

describe('MercureConfig', function (): void {
    it('exposes the Mercure subscriber jwt ttl and timeout as Durations with their defaults', function (): void {
        $config = new MercureConfig(hubUrl: 'http://hub/.well-known/mercure', publicUrl: 'https://example.com/hub');

        expect($config->subscriberJwtTtl)->toEqual(Duration::fromSeconds(3600))
            ->and($config->timeout)->toEqual(Duration::fromSeconds(5));
    });
});
