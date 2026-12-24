<?php

declare(strict_types=1);

use Marko\Core\Exceptions\MarkoException;
use Marko\PubSub\Exceptions\PubSubException;

describe('PubSubException', function (): void {
    it('creates PubSubException extending MarkoException with static factory methods', function (): void {
        $exception = PubSubException::connectionFailed(driver: 'redis', reason: 'connection refused');

        expect($exception)->toBeInstanceOf(PubSubException::class)
            ->and($exception)->toBeInstanceOf(MarkoException::class);
    });

    it('creates connectionFailed exception with message, context, and suggestion', function (): void {
        $exception = PubSubException::connectionFailed(driver: 'redis', reason: 'connection refused');

        expect($exception->getMessage())->not->toBeEmpty()
            ->and($exception->getMessage())->toContain('redis')
            ->and($exception->getContext())->not->toBeEmpty()
            ->and($exception->getContext())->toContain('redis')
            ->and($exception->getContext())->toContain('connection refused')
            ->and($exception->getSuggestion())->not->toBeEmpty();
    });

    it('keeps the original error as the previous exception', function (): void {
        $cause = new RuntimeException('connection refused');

        expect(
            PubSubException::connectionFailed(
                driver: 'redis',
                reason: 'connection refused',
                previous: $cause,
            )->getPrevious(),
        )->toBe(
            $cause,
        )
            ->and(
                PubSubException::connectionFailed(driver: 'redis', reason: 'connection refused')->getPrevious(),
            )->toBeNull();
    });

    it('creates subscriptionFailed exception with message, context, and suggestion', function (): void {
        $exception = PubSubException::subscriptionFailed(channel: 'orders.created', reason: 'channel not found');

        expect($exception)->toBeInstanceOf(PubSubException::class)
            ->and($exception->getMessage())->not->toBeEmpty()
            ->and($exception->getMessage())->toContain('orders.created')
            ->and($exception->getContext())->not->toBeEmpty()
            ->and($exception->getContext())->toContain('orders.created')
            ->and($exception->getContext())->toContain('channel not found')
            ->and($exception->getSuggestion())->not->toBeEmpty();
    });

    it('creates publishFailed exception with message, context, and suggestion', function (): void {
        $exception = PubSubException::publishFailed(channel: 'orders.created', reason: 'payload too large');

        expect($exception)->toBeInstanceOf(PubSubException::class)
            ->and($exception->getMessage())->not->toBeEmpty()
            ->and($exception->getMessage())->toContain('orders.created')
            ->and($exception->getContext())->not->toBeEmpty()
            ->and($exception->getContext())->toContain('orders.created')
            ->and($exception->getContext())->toContain('payload too large')
            ->and($exception->getSuggestion())->not->toBeEmpty();
    });
});
