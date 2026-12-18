<?php

declare(strict_types=1);

use Marko\Config\ConfigHydrator;
use Marko\Config\Exceptions\ConfigException;
use Marko\Notification\Database\Config\NotificationDatabaseConfig;
use Marko\Testing\Fake\FakeConfigRepository;

it('hydrates NotificationDatabaseConfig from the shipped config file', function (): void {
    $shipped = require dirname(__DIR__, 3) . '/config/notification-database.php';

    $hydrate = fn (mixed $days): NotificationDatabaseConfig => new ConfigHydrator(new FakeConfigRepository([
        'notification-database.claim_retention_days' => $days,
    ]))->hydrate(NotificationDatabaseConfig::class);

    expect($hydrate($shipped['claim_retention_days'])->claimRetentionDays)->toBe($shipped['claim_retention_days'])
        ->and($hydrate(null)->claimRetentionDays)->toBeNull();
});

it('rejects a claim retention below 1 day when NotificationDatabaseConfig is built', function (int $days): void {
    $hydrator = new ConfigHydrator(new FakeConfigRepository([
        'notification-database.claim_retention_days' => $days,
    ]));

    expect(fn (): NotificationDatabaseConfig => $hydrator->hydrate(NotificationDatabaseConfig::class))
        ->toThrow(ConfigException::class, 'notification-database.claim_retention_days');
})->with([0, -5]);
