<?php

declare(strict_types=1);

use Marko\Broadcasting\Amphp\AmphpBroadcastingConfig;
use Marko\Broadcasting\Amphp\Exceptions\AmphpBroadcastException;

describe('AmphpBroadcastingConfig', function (): void {
    it('defaults the idle timeout to 10 seconds', function (): void {
        expect((new AmphpBroadcastingConfig())->idleTimeout)->toBe(10);
    });

    it('rejects an idle timeout below one second', function (int $seconds): void {
        expect(fn (): AmphpBroadcastingConfig => new AmphpBroadcastingConfig(idleTimeout: $seconds))
            ->toThrow(AmphpBroadcastException::class, 'idle timeout');
    })->with([0, -5]);
});
