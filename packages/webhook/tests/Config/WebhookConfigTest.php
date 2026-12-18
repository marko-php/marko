<?php

declare(strict_types=1);

namespace Marko\Webhook\Tests\Config;

use Marko\Config\ConfigHydrator;
use Marko\Config\Exceptions\ConfigException;
use Marko\Core\Exceptions\InvalidDurationException;
use Marko\Testing\Fake\FakeConfigRepository;
use Marko\Webhook\Config\WebhookConfig;
use Marko\Webhook\Tests\Fixtures\WebhookConfigs;
use Time\Duration;

describe('WebhookConfig', function (): void {
    it('hydrates WebhookConfig from the shipped config file', function (): void {
        $configFile = require dirname(__DIR__, 2) . '/config/webhook.php';
        $values = [];

        foreach ($configFile as $key => $value) {
            $values["webhook.$key"] = $value;
        }

        $hydrator = new ConfigHydrator(new FakeConfigRepository($values));
        $config = $hydrator->hydrate(WebhookConfig::class);
        $negativeDelay = new ConfigHydrator(new FakeConfigRepository([...$values, 'webhook.retry_delay' => -1]));

        expect($config->timeout)->toEqual(Duration::fromSeconds($configFile['timeout']))
            ->and($config->maxRetries)->toBe($configFile['max_retries'])
            ->and($config->retryDelay)->toEqual(Duration::fromSeconds($configFile['retry_delay']))
            ->and($config->timestampTolerance)->toEqual(Duration::fromSeconds($configFile['timestamp_tolerance']))
            ->and($config->maxBodyBytes)->toBe($configFile['max_body_bytes'])
            ->and($config->maxResponseBytes)->toBe($configFile['max_response_bytes'])
            ->and($config->replayProtection)->toBe($configFile['replay_protection'])
            ->and(fn () => $negativeDelay->hydrate(WebhookConfig::class))
            ->toThrow(InvalidDurationException::class, 'webhook.retry_delay');
    });

    it('rejects a webhook setting that is out of range with the same message as before', function (
        array $arguments,
        string $message,
        string $got,
        string $suggestion,
    ): void {
        $exception = null;

        try {
            WebhookConfigs::create(...$arguments);
        } catch (ConfigException $caught) {
            $exception = $caught;
        }

        expect($exception)->toBeInstanceOf(ConfigException::class)
            ->and($exception?->getMessage())->toBe($message)
            ->and($exception?->getContext())->toBe($got)
            ->and($exception?->getSuggestion())->toBe($suggestion);
    })->with([
        'zero timeout' => [
            ['timeout' => 0],
            'Configuration key "webhook.timeout" must be a positive integer',
            'Got 0',
            'Set it to the number of seconds an outgoing webhook request may take before it is abandoned and retried (e.g. 30). A value of 0 would let a receiver that never answers block the queue worker forever.',
        ],
        'zero timestamp_tolerance' => [
            ['timestampTolerance' => 0],
            'Configuration key "webhook.timestamp_tolerance" must be a positive integer',
            'Got 0',
            'Set it to how many seconds a received webhook timestamp may differ from the current time (e.g. 300). A value of 0 or less would reject every incoming webhook as stale.',
        ],
        'negative max_retries' => [
            ['maxRetries' => -1],
            'Configuration key "webhook.max_retries" must be zero or a positive integer',
            'Got -1',
            'Set it to how many times a failed delivery is retried, or 0 to never retry (e.g. 3).',
        ],
        'zero max_body_bytes' => [
            ['maxBodyBytes' => 0],
            'Configuration key "webhook.max_body_bytes" must be a positive integer',
            'Got 0',
            'Set it to the largest incoming webhook body, in bytes, that is verified and decoded (e.g. 1048576 for 1 MiB). A value of 0 or less would reject every incoming webhook.',
        ],
        'negative max_body_bytes' => [
            ['maxBodyBytes' => -1],
            'Configuration key "webhook.max_body_bytes" must be a positive integer',
            'Got -1',
            'Set it to the largest incoming webhook body, in bytes, that is verified and decoded (e.g. 1048576 for 1 MiB). A value of 0 or less would reject every incoming webhook.',
        ],
        'zero max_response_bytes' => [
            ['maxResponseBytes' => 0],
            'Configuration key "webhook.max_response_bytes" must be a positive integer',
            'Got 0',
            'Set it to the largest response, in bytes, that is read from a webhook receiver (e.g. 65536 for 64 KiB). A value of 0 or less would fail every delivery.',
        ],
        'negative max_response_bytes' => [
            ['maxResponseBytes' => -1],
            'Configuration key "webhook.max_response_bytes" must be a positive integer',
            'Got -1',
            'Set it to the largest response, in bytes, that is read from a webhook receiver (e.g. 65536 for 64 KiB). A value of 0 or less would fail every delivery.',
        ],
    ]);

    it('accepts zero retries and a zero retry delay', function (): void {
        $config = WebhookConfigs::create(maxRetries: 0, retryDelay: 0, timestampTolerance: 1);

        expect($config->maxRetries)->toBe(0)
            ->and($config->retryDelay)->toEqual(Duration::fromSeconds(0))
            ->and($config->timestampTolerance)->toEqual(Duration::fromSeconds(1));
    });
});
