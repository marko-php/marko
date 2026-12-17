<?php

declare(strict_types=1);

namespace Marko\Webhook\Tests\Sending;

use Marko\Testing\Fake\FakeUuidGenerator;
use Marko\Webhook\Sending\WebhookPayloadFactory;

describe('WebhookPayloadFactory', function (): void {
    it('creates a payload whose id comes from the injected UUID generator', function (): void {
        $factory = new WebhookPayloadFactory(new FakeUuidGenerator(uuids: ['66666666-6666-4666-8666-666666666666']));

        $payload = $factory->create(
            url: 'https://example.com/webhook',
            event: 'order.created',
            data: ['order_id' => 123],
            secret: 'my-signing-secret',
        );

        expect($payload->id)->toBe('66666666-6666-4666-8666-666666666666')
            ->and($payload->url)->toBe('https://example.com/webhook')
            ->and($payload->event)->toBe('order.created')
            ->and($payload->data)->toBe(['order_id' => 123])
            ->and($payload->secret)->toBe('my-signing-secret');
    });
});
