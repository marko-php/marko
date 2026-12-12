<?php

declare(strict_types=1);

namespace Marko\Webhook\Repository;

use Marko\Database\Repository\Repository;
use Marko\Webhook\Contracts\WebhookAttemptRepositoryInterface;
use Marko\Webhook\Entity\WebhookAttempt;

/**
 * @extends Repository<WebhookAttempt>
 */
class WebhookAttemptRepository extends Repository implements WebhookAttemptRepositoryInterface
{
    protected const string ENTITY_CLASS = WebhookAttempt::class;
}
