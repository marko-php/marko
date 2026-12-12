<?php

declare(strict_types=1);

namespace Marko\Webhook\Tests\Fixtures;

use Marko\Database\Entity\Entity;
use Marko\Webhook\Repository\WebhookAttemptRepository;
use RuntimeException;

/**
 * Records every saved attempt; optionally fails on save to simulate a database outage. It skips the parent
 * constructor, so it needs no connection, and any repository method other than save() fails loudly.
 */
class RecordingWebhookAttemptRepository extends WebhookAttemptRepository
{
    /** @var array<Entity> */
    public array $saved = [];

    /** @noinspection PhpMissingParentConstructorInspection */
    public function __construct(
        private readonly bool $failOnSave = false,
    ) {}

    public function save(
        Entity $entity,
    ): void {
        if ($this->failOnSave) {
            throw new RuntimeException('Database is unavailable');
        }

        $this->saved[] = $entity;
    }
}
