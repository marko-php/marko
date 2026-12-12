<?php

declare(strict_types=1);

use Marko\Broadcasting\Amphp\AmphpBroadcastingConfig;
use Marko\Broadcasting\Amphp\Exceptions\AmphpBroadcastException;
use Time\Duration;

describe('AmphpBroadcastingConfig', function (): void {
    it(
        'exposes heartbeat, replay ttl, token ttl, log interval and idle timeout as Durations with their defaults',
        function (): void {
            $config = new AmphpBroadcastingConfig();

            expect($config->heartbeat)->toEqual(Duration::fromSeconds(15))
                ->and($config->replayTtl)->toEqual(Duration::fromSeconds(300))
                ->and($config->tokenTtl)->toEqual(Duration::fromSeconds(3600))
                ->and($config->logInterval)->toEqual(Duration::fromSeconds(60))
                ->and($config->idleTimeout)->toEqual(Duration::fromSeconds(10));
        },
    );

    it('keeps the Durations it is given', function (): void {
        $config = new AmphpBroadcastingConfig(
            heartbeat: Duration::fromSeconds(2),
            replayTtl: Duration::fromSeconds(3),
            tokenTtl: Duration::fromSeconds(4),
            logInterval: Duration::fromSeconds(0),
            idleTimeout: Duration::fromSeconds(5),
        );

        expect($config->heartbeat)->toEqual(Duration::fromSeconds(2))
            ->and($config->replayTtl)->toEqual(Duration::fromSeconds(3))
            ->and($config->tokenTtl)->toEqual(Duration::fromSeconds(4))
            ->and($config->logInterval)->toEqual(Duration::fromSeconds(0))
            ->and($config->idleTimeout)->toEqual(Duration::fromSeconds(5));
    });

    it('rejects an idle timeout shorter than one second', function (Duration $idleTimeout): void {
        expect(fn () => new AmphpBroadcastingConfig(idleTimeout: $idleTimeout))
            ->toThrow(AmphpBroadcastException::class, 'idle timeout');
    })->with([
        'zero' => fn () => Duration::fromSeconds(0),
        'sub-second' => fn () => Duration::fromMilliseconds(999),
        'negative' => fn () => Duration::fromSeconds(1)->negate(),
    ]);
});
