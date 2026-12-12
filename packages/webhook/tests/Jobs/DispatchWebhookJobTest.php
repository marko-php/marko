<?php

declare(strict_types=1);

namespace Marko\Webhook\Tests\Jobs;

use Marko\Database\Config\DatabaseTimezoneConfig;
use Marko\Http\Contracts\HttpClientInterface;
use Marko\Http\HttpResponse;
use Marko\Queue\JobInterface;
use Marko\Testing\Fake\FakeClock;
use Marko\Testing\Fake\FakeConfigRepository;
use Marko\Testing\Fake\FakeHttpClient;
use Marko\Testing\Fake\FakeQueue;
use Marko\Webhook\Config\WebhookConfig;
use Marko\Webhook\Jobs\DispatchWebhookJob;
use Marko\Webhook\Sending\WebhookDeliveryService;
use Marko\Webhook\Sending\WebhookDispatcher;
use Marko\Webhook\Tests\Fixtures\FakeEncryptor;
use Marko\Webhook\Tests\Fixtures\FakeHostResolver;
use Marko\Webhook\Tests\Fixtures\RecordingWebhookAttemptRepository;
use Marko\Webhook\Value\SealedWebhookPayload;
use Marko\Webhook\Value\WebhookPayload;

describe('DispatchWebhookJob', function (): void {
    it('queues webhook delivery via DispatchWebhookJob for async dispatch', function (): void {
        $payload = new WebhookPayload(
            url: 'https://example.com/webhook',
            event: 'order.created',
            data: ['order_id' => 123],
            secret: 'my-signing-secret',
        );

        $httpClient = new class () implements HttpClientInterface
        {
            public bool $postCalled = false;

            public function request(
                string $method,
                string $url,
                array $options = [],
            ): HttpResponse {
                return new HttpResponse(200, 'OK');
            }

            public function get(
                string $url,
                array $options = [],
            ): HttpResponse {
                return new HttpResponse(200, 'OK');
            }

            public function post(
                string $url,
                array $options = [],
            ): HttpResponse {
                $this->postCalled = true;

                return new HttpResponse(200, 'OK');
            }

            public function put(
                string $url,
                array $options = [],
            ): HttpResponse {
                return new HttpResponse(200, 'OK');
            }

            public function patch(
                string $url,
                array $options = [],
            ): HttpResponse {
                return new HttpResponse(200, 'OK');
            }

            public function delete(
                string $url,
                array $options = [],
            ): HttpResponse {
                return new HttpResponse(200, 'OK');
            }
        };

        $attemptRepository = new RecordingWebhookAttemptRepository();

        $config = new FakeConfigRepository([
            'webhook.timeout' => 30,
            'webhook.max_retries' => 3,
            'webhook.retry_delay' => 60,
        ]);

        $dispatcher = new WebhookDispatcher(
            $httpClient,
            new FakeClock(),
            new WebhookConfig(new FakeConfigRepository([
                'webhook.timeout' => 30,
                'webhook.max_retries' => 3,
                'webhook.retry_delay' => 60,
                'webhook.timestamp_tolerance' => 300,
                'webhook.max_body_bytes' => 1048576,
                'webhook.max_response_bytes' => 65536,
                'webhook.replay_protection' => false,
            ])),
            FakeHostResolver::policy(),
        );
        $deliveryService = new WebhookDeliveryService(
            $attemptRepository,
            new FakeClock(),
            DatabaseTimezoneConfig::fromName('UTC'),
        );
        $fakeQueue = new FakeQueue();

        $job = new DispatchWebhookJob(SealedWebhookPayload::seal($payload, new FakeEncryptor()));

        expect($job)->toBeInstanceOf(JobInterface::class);

        $fakeQueue->push($job);
        $fakeQueue->assertPushed(DispatchWebhookJob::class);

        // Verify the job can handle (dispatch the webhook)
        $job->handle(new FakeEncryptor(), $dispatcher, $deliveryService, $config, $fakeQueue);

        expect($httpClient->postCalled)->toBeTrue();
    });

    it('sends with the services it is given', function (): void {
        $httpClient = new FakeHttpClient()->stub('https://example.com/webhook', new HttpResponse(200, 'OK'));
        $attemptRepository = new RecordingWebhookAttemptRepository();
        $queue = new FakeQueue();
        $job = new DispatchWebhookJob(SealedWebhookPayload::seal(
            new WebhookPayload(
                url: 'https://example.com/webhook',
                event: 'order.created',
                data: ['order_id' => 123],
                secret: 'my-signing-secret',
            ),
            new FakeEncryptor(),
        ));

        $job->handle(
            new FakeEncryptor(),
            new WebhookDispatcher(
                $httpClient,
                new FakeClock(),
                new WebhookConfig(new FakeConfigRepository([
                    'webhook.timeout' => 30,
                    'webhook.max_retries' => 3,
                    'webhook.retry_delay' => 60,
                    'webhook.timestamp_tolerance' => 300,
                    'webhook.max_body_bytes' => 1048576,
                    'webhook.max_response_bytes' => 65536,
                    'webhook.replay_protection' => false,
                ])),
                FakeHostResolver::policy(),
            ),
            new WebhookDeliveryService(
                $attemptRepository,
                new FakeClock(),
                DatabaseTimezoneConfig::fromName('UTC'),
            ),
            new FakeConfigRepository(['webhook.max_retries' => 3, 'webhook.retry_delay' => 60]),
            $queue,
        );

        expect($httpClient->requests)->toHaveCount(1)
            ->and($attemptRepository->saved)->toHaveCount(1)
            ->and($attemptRepository->saved[0]->statusCode)->toBe(200)
            ->and($queue->pushed)->toBeEmpty();
    });
});
