<?php

declare(strict_types=1);

use Marko\Broadcasting\Pusher\PusherConfig;
use Time\Duration;

describe('PusherConfig', function (): void {
    it('exposes the Pusher timeout as a Duration with its default', function (): void {
        $config = new PusherConfig(appId: '1', key: 'k', secret: 's');

        expect($config->timeout)->toEqual(Duration::fromSeconds(5));
    });
});
