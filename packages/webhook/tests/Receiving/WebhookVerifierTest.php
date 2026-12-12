<?php

declare(strict_types=1);

namespace Marko\Webhook\Tests\Receiving;

use Marko\Core\Exceptions\InvalidDurationException;
use Marko\Testing\Fake\FakeClock;
use Marko\Webhook\Receiving\WebhookVerifier;
use Time\Duration;

describe('WebhookVerifier', function (): void {
    it('verifies incoming webhook signatures using HMAC-SHA256', function (): void {
        $clock = new FakeClock('2026-01-01 12:00:00 UTC');
        $verifier = new WebhookVerifier($clock);
        $body = '{"event":"order.created","data":{"order_id":123}}';
        $secret = 'my-signing-secret';
        $timestamp = (string) $clock->now()->getTimestamp();
        $hash = hash_hmac('sha256', "delivery-1.$timestamp.$body", $secret);
        $signature = 'sha256=' . $hash;

        expect(
            $verifier->verify($body, $timestamp, $signature, $secret, Duration::fromSeconds(300), 'delivery-1'),
        )->toBeTrue();
    });

    it('accepts a signature whose timestamp is inside the tolerance Duration', function (): void {
        $clock = new FakeClock('2026-01-01 12:00:00 UTC');
        $verifier = new WebhookVerifier($clock);
        $body = '{"event":"order.created"}';
        $timestamp = (string) ($clock->now()->getTimestamp() - 299);
        $signature = 'sha256=' . hash_hmac('sha256', "delivery-1.$timestamp.$body", 'my-signing-secret');

        expect(
            $verifier->verify(
                $body,
                $timestamp,
                $signature,
                'my-signing-secret',
                Duration::fromSeconds(300),
                'delivery-1',
            ),
        )->toBeTrue();
    });

    it('rejects a signature whose timestamp is older than the tolerance Duration', function (): void {
        $clock = new FakeClock('2026-01-01 12:00:00 UTC');
        $verifier = new WebhookVerifier($clock);
        $body = '{"event":"order.created"}';
        $timestamp = (string) ($clock->now()->getTimestamp() - 301);
        $signature = 'sha256=' . hash_hmac('sha256', "delivery-1.$timestamp.$body", 'my-signing-secret');

        expect(
            $verifier->verify(
                $body,
                $timestamp,
                $signature,
                'my-signing-secret',
                Duration::fromSeconds(300),
                'delivery-1',
            ),
        )->toBeFalse();
    });

    it('rejects a valid signature presented with a different delivery ID', function (): void {
        $clock = new FakeClock('2026-01-01 12:00:00 UTC');
        $verifier = new WebhookVerifier($clock);
        $body = '{"event":"order.created"}';
        $timestamp = (string) $clock->now()->getTimestamp();
        $signature = 'sha256=' . hash_hmac('sha256', "delivery-1.$timestamp.$body", 'my-signing-secret');

        expect(
            $verifier->verify(
                $body,
                $timestamp,
                $signature,
                'my-signing-secret',
                Duration::fromSeconds(300),
                'delivery-2',
            ),
        )->toBeFalse();
    });

    it('accepts a timestamp exactly at the tolerance boundary', function (): void {
        $clock = new FakeClock('2026-01-01 12:00:00 UTC');
        $verifier = new WebhookVerifier($clock);
        $body = '{"event":"order.created"}';
        $timestamp = (string) ($clock->now()->getTimestamp() - 300);
        $signature = 'sha256=' . hash_hmac('sha256', "delivery-1.$timestamp.$body", 'my-signing-secret');

        expect(
            $verifier->verify(
                $body,
                $timestamp,
                $signature,
                'my-signing-secret',
                Duration::fromSeconds(300),
                'delivery-1',
            ),
        )->toBeTrue();
    });

    it('rejects a timestamp one second past the tolerance', function (): void {
        $clock = new FakeClock('2026-01-01 12:00:00 UTC');
        $verifier = new WebhookVerifier($clock);
        $body = '{"event":"order.created"}';
        $timestamp = (string) $clock->now()->getTimestamp();
        $signature = 'sha256=' . hash_hmac('sha256', "delivery-1.$timestamp.$body", 'my-signing-secret');

        $clock->travel('+301 seconds');

        expect(
            $verifier->verify(
                $body,
                $timestamp,
                $signature,
                'my-signing-secret',
                Duration::fromSeconds(300),
                'delivery-1',
            ),
        )->toBeFalse();
    });

    it('rejects a negative tolerance', function (): void {
        $clock = new FakeClock('2026-01-01 12:00:00 UTC');
        $verifier = new WebhookVerifier($clock);
        $body = '{"event":"order.created"}';
        $timestamp = (string) $clock->now()->getTimestamp();
        $signature = 'sha256=' . hash_hmac('sha256', "delivery-1.$timestamp.$body", 'my-signing-secret');

        expect(fn (): bool => $verifier->verify(
            $body,
            $timestamp,
            $signature,
            'my-signing-secret',
            Duration::fromSeconds(300)->negate(),
            'delivery-1',
        ))->toThrow(InvalidDurationException::class);
    });
});
