<?php

declare(strict_types=1);

it('detects the listener when a subscriber, a message handler and a channel are configured', function (): void {
    expect(devserverPubSubDetector()->detect())->toBe('marko pubsub:listen');
});

it('detects nothing when marko/amphp is not installed', function (): void {
    expect(devserverPubSubDetector(channels: null)->detect())->toBeNull();
});

it('detects nothing when no message handler is bound', function (): void {
    expect(devserverPubSubDetector(handler: false)->detect())->toBeNull();
});

it('detects nothing when amphp.channels is empty', function (): void {
    expect(devserverPubSubDetector(channels: [])->detect())->toBeNull();
});

it('detects nothing when no pub/sub driver is bound', function (): void {
    expect(devserverPubSubDetector(subscriber: false)->detect())->toBeNull();
});
