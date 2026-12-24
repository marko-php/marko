<?php

declare(strict_types=1);

use Marko\Broadcasting\Pusher\PusherConfig;
use Time\Duration;

describe('PusherConfig', function (): void {
    it('exposes the Pusher timeout as a Duration with its default', function (): void {
        $config = new PusherConfig('1', 'k', 's');

        expect($config->timeout)->toEqual(Duration::fromSeconds(5));
    });
});
