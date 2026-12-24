<?php

declare(strict_types=1);

namespace Marko\Webhook\Tests\Fixtures;

use Marko\Webhook\Config\WebhookConfig;
use Time\Duration;

class WebhookConfigs
{
    /**
     * A WebhookConfig with the values of the shipped config file, apart from the ones given.
     */
    public static function create(
        int $timeout = 30,
        int $maxRetries = 3,
        int $retryDelay = 60,
        int $timestampTolerance = 300,
        int $maxBodyBytes = 1048576,
        int $maxResponseBytes = 65536,
        bool $replayProtection = false,
    ): WebhookConfig {
        return new WebhookConfig(
            Duration::fromSeconds($timeout),
            $maxRetries,
            Duration::fromSeconds($retryDelay),
            Duration::fromSeconds($timestampTolerance),
            $maxBodyBytes,
            $maxResponseBytes,
            $replayProtection,
        );
    }
}
