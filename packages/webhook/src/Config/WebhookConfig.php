<?php

declare(strict_types=1);

namespace Marko\Webhook\Config;

use Marko\Config\ConfigRepositoryInterface;
use Marko\Config\Exceptions\ConfigException;
use Marko\Config\Exceptions\ConfigNotFoundException;
use Marko\Core\Exceptions\InvalidDurationException;
use Marko\Core\Time\Durations;
use Time\Duration;

/** @noinspection PhpUnused */
readonly class WebhookConfig
{
    public Duration $timeout;

    public int $maxRetries;

    public Duration $retryDelay;

    public Duration $timestampTolerance;

    public int $maxBodyBytes;

    public int $maxResponseBytes;

    public bool $replayProtection;

    /**
     * @throws ConfigException|ConfigNotFoundException|InvalidDurationException
     */
    public function __construct(
        ConfigRepositoryInterface $config,
    ) {
        $this->timeout = Durations::ofSeconds(
            $this->positiveTimeout($config->getInt('webhook.timeout')),
            'webhook.timeout',
        );
        $this->maxRetries = $this->nonNegative(
            'webhook.max_retries',
            $config->getInt('webhook.max_retries'),
            'Set it to how many times a failed delivery is retried, or 0 to never retry (e.g. 3).',
        );
        $this->retryDelay = Durations::ofSeconds(
            $this->nonNegative(
                'webhook.retry_delay',
                $config->getInt('webhook.retry_delay'),
                'Set it to the base number of seconds before the first retry; each later retry doubles it (e.g. 60). A negative delay is not a valid backoff.',
            ),
            'webhook.retry_delay',
        );
        $this->timestampTolerance = Durations::ofSeconds(
            $this->positiveTolerance($config->getInt('webhook.timestamp_tolerance')),
            'webhook.timestamp_tolerance',
        );
        $this->maxBodyBytes = $this->positiveMaxBodyBytes($config->getInt('webhook.max_body_bytes'));
        $this->maxResponseBytes = $this->positiveMaxResponseBytes($config->getInt('webhook.max_response_bytes'));
        $this->replayProtection = $config->getBool('webhook.replay_protection');
    }

    /**
     * A cap of 0 or less would reject every incoming webhook body.
     *
     * @throws ConfigException
     */
    private function positiveMaxBodyBytes(
        int $maxBodyBytes,
    ): int {
        if ($maxBodyBytes <= 0) {
            throw new ConfigException(
                message: 'Configuration key "webhook.max_body_bytes" must be a positive integer',
                context: sprintf('Got %s', var_export($maxBodyBytes, true)),
                suggestion: 'Set it to the largest incoming webhook body, in bytes, that is verified and decoded (e.g. 1048576 for 1 MiB). A value of 0 or less would reject every incoming webhook.',
            );
        }

        return $maxBodyBytes;
    }

    /**
     * A cap of 0 or less would fail every delivery, because no receiver response could be read.
     *
     * @throws ConfigException
     */
    private function positiveMaxResponseBytes(
        int $maxResponseBytes,
    ): int {
        if ($maxResponseBytes <= 0) {
            throw new ConfigException(
                message: 'Configuration key "webhook.max_response_bytes" must be a positive integer',
                context: sprintf('Got %s', var_export($maxResponseBytes, true)),
                suggestion: 'Set it to the largest response, in bytes, that is read from a webhook receiver (e.g. 65536 for 64 KiB). A value of 0 or less would fail every delivery.',
            );
        }

        return $maxResponseBytes;
    }

    /**
     * @throws ConfigException
     */
    private function nonNegative(
        string $key,
        int $value,
        string $suggestion,
    ): int {
        if ($value < 0) {
            throw new ConfigException(
                message: sprintf('Configuration key "%s" must be zero or a positive integer', $key),
                context: sprintf('Got %s', var_export($value, true)),
                suggestion: $suggestion,
            );
        }

        return $value;
    }

    /**
     * A tolerance of 0 or less would reject every signed webhook as stale.
     *
     * @throws ConfigException
     */
    private function positiveTolerance(
        int $tolerance,
    ): int {
        if ($tolerance <= 0) {
            throw new ConfigException(
                message: 'Configuration key "webhook.timestamp_tolerance" must be a positive integer',
                context: sprintf('Got %s', var_export($tolerance, true)),
                suggestion: 'Set it to how many seconds a received webhook timestamp may differ from the current time (e.g. 300). A value of 0 or less would reject every incoming webhook as stale.',
            );
        }

        return $tolerance;
    }

    /**
     * A timeout of 0 means "wait forever" to the HTTP client, so it is rejected rather than passed through.
     *
     * @throws ConfigException
     */
    private function positiveTimeout(
        int $timeout,
    ): int {
        if ($timeout <= 0) {
            throw new ConfigException(
                message: 'Configuration key "webhook.timeout" must be a positive integer',
                context: sprintf('Got %s', var_export($timeout, true)),
                suggestion: 'Set it to the number of seconds an outgoing webhook request may take before it is abandoned and retried (e.g. 30). A value of 0 would let a receiver that never answers block the queue worker forever.',
            );
        }

        return $timeout;
    }
}
