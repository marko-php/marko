<?php

declare(strict_types=1);

namespace Marko\Webhook\Contracts;

use Marko\Core\Exceptions\InvalidDurationException;
use Time\Duration;

/**
 * Remembers which webhook deliveries (X-Webhook-Id) were already received, so a captured
 * request cannot be replayed while its timestamp is still fresh.
 */
interface WebhookReplayGuardInterface
{
    /**
     * Record $webhookId for $ttl. Returns true the first time an ID is claimed and
     * false when it was already claimed within its TTL (a replay). Must be atomic, so two
     * concurrent requests with the same ID cannot both claim it.
     *
     * @throws InvalidDurationException
     */
    public function claim(
        string $webhookId,
        Duration $ttl,
    ): bool;
}
