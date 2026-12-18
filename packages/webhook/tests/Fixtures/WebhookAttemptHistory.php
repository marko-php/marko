<?php

declare(strict_types=1);

namespace Marko\Webhook\Tests\Fixtures;

use Marko\Database\Repository\EntityQueriesInterface;
use Marko\Webhook\Entity\WebhookAttempt;

final readonly class WebhookAttemptHistory
{
    /**
     * @param EntityQueriesInterface<WebhookAttempt> $attempts
     */
    public function __construct(
        private EntityQueriesInterface $attempts,
    ) {}

    /**
     * @return list<WebhookAttempt>
     */
    public function forSameEndpointAndEvent(
        int $attemptId,
    ): array {
        $selected = $this->attempts->findOrFail($attemptId);

        return $this->attempts->findBy([
            'webhookUrl' => $selected->webhookUrl,
            'event' => $selected->event,
        ])->toArray();
    }
}
