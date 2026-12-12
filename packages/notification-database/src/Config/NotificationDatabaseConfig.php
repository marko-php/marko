<?php

declare(strict_types=1);

namespace Marko\Notification\Database\Config;

use Marko\Config\ConfigRepositoryInterface;
use Marko\Config\Exceptions\ConfigException;
use Marko\Config\Exceptions\ConfigNotFoundException;

readonly class NotificationDatabaseConfig
{
    public function __construct(
        private ConfigRepositoryInterface $configRepository,
    ) {}

    /**
     * How many days a claim is kept. Null means claims are kept forever.
     *
     * @throws ConfigException|ConfigNotFoundException
     */
    public function claimRetentionDays(): ?int
    {
        $days = $this->configRepository->get('notification-database.claim_retention_days');

        if ($days === null) {
            return null;
        }

        if (
            !is_int($days)
            || $days < 1
        ) {
            throw new ConfigException(
                message: 'Configuration key "notification-database.claim_retention_days" must be a positive integer or null',
                context: sprintf('Got %s', var_export($days, true)),
                suggestion: 'Set it to the number of days a once notification is remembered (e.g. 30), or null to remember it forever.',
            );
        }

        return $days;
    }
}
