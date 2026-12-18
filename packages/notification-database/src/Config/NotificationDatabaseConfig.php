<?php

declare(strict_types=1);

namespace Marko\Notification\Database\Config;

use Marko\Config\Attributes\ConfigSection;
use Marko\Config\Exceptions\ConfigException;

#[ConfigSection('notification-database')]
readonly class NotificationDatabaseConfig
{
    /**
     * @param int|null $claimRetentionDays How many days a claim is kept; null means claims are kept forever
     *
     * @throws ConfigException When the number of days is below 1
     */
    public function __construct(
        public ?int $claimRetentionDays,
    ) {
        if (
            $claimRetentionDays !== null
            && $claimRetentionDays < 1
        ) {
            throw new ConfigException(
                message: 'Configuration key "notification-database.claim_retention_days" must be a positive integer or null',
                context: sprintf('Got %s', var_export($claimRetentionDays, true)),
                suggestion: 'Set it to the number of days a once notification is remembered (e.g. 30), or null to remember it forever.',
            );
        }
    }
}
