<?php

declare(strict_types=1);

namespace Marko\Webhook\Contracts;

use Marko\Database\Repository\RepositoryInterface;
use Marko\Webhook\Entity\WebhookAttempt;

/**
 * @extends RepositoryInterface<WebhookAttempt>
 */
interface WebhookAttemptRepositoryInterface extends RepositoryInterface {}
