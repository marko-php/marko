<?php

declare(strict_types=1);

namespace Marko\Webhook\Config;

use Marko\Config\Attributes\ConfigSection;
use Marko\Config\Exceptions\ConfigException;
use Time\Duration;

#[ConfigSection('webhook')]
readonly class WebhookConfig
{
    /**
     * @throws ConfigException
     */
    public function __construct(
        public Duration $timeout,
        public int $maxRetries,
        public Duration $retryDelay,
        public Duration $timestampTolerance,
        public int $maxBodyBytes,
        public int $maxResponseBytes,
        public bool $replayProtection,
    ) {
        // A timeout of 0 means "wait forever" to the HTTP client, so it is rejected rather than passed through.
        $this->assertPositive(
            'webhook.timeout',
            $timeout->seconds,
            'Set it to the number of seconds an outgoing webhook request may take before it is abandoned and retried (e.g. 30). A value of 0 would let a receiver that never answers block the queue worker forever.',
        );

        if ($maxRetries < 0) {
            throw new ConfigException(
                message: 'Configuration key "webhook.max_retries" must be zero or a positive integer',
                context: sprintf('Got %s', var_export($maxRetries, true)),
                suggestion: 'Set it to how many times a failed delivery is retried, or 0 to never retry (e.g. 3).',
            );
        }

        // A tolerance of 0 or less would reject every signed webhook as stale.
        $this->assertPositive(
            'webhook.timestamp_tolerance',
            $timestampTolerance->seconds,
            'Set it to how many seconds a received webhook timestamp may differ from the current time (e.g. 300). A value of 0 or less would reject every incoming webhook as stale.',
        );
        // A cap of 0 or less would reject every incoming webhook body.
        $this->assertPositive(
            'webhook.max_body_bytes',
            $maxBodyBytes,
            'Set it to the largest incoming webhook body, in bytes, that is verified and decoded (e.g. 1048576 for 1 MiB). A value of 0 or less would reject every incoming webhook.',
        );
        // A cap of 0 or less would fail every delivery, because no receiver response could be read.
        $this->assertPositive(
            'webhook.max_response_bytes',
            $maxResponseBytes,
            'Set it to the largest response, in bytes, that is read from a webhook receiver (e.g. 65536 for 64 KiB). A value of 0 or less would fail every delivery.',
        );
    }

    /**
     * @throws ConfigException
     */
    private function assertPositive(
        string $key,
        int $value,
        string $suggestion,
    ): void {
        if ($value <= 0) {
            throw new ConfigException(
                message: sprintf('Configuration key "%s" must be a positive integer', $key),
                context: sprintf('Got %s', var_export($value, true)),
                suggestion: $suggestion,
            );
        }
    }
}
