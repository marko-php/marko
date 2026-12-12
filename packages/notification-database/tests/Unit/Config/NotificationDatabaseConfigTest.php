<?php

declare(strict_types=1);

use Marko\Config\Exceptions\ConfigException;
use Marko\Notification\Database\Config\NotificationDatabaseConfig;
use Marko\Testing\Fake\FakeConfigRepository;

it('keeps claims for 30 days by default', function (): void {
    $shipped = require dirname(__DIR__, 3) . '/config/notification-database.php';
    $config = new NotificationDatabaseConfig(new FakeConfigRepository([
        'notification-database.claim_retention_days' => $shipped['claim_retention_days'],
    ]));

    expect($config->claimRetentionDays())->toBe(30);
});

it('accepts null to keep claims forever', function (): void {
    $config = new NotificationDatabaseConfig(new FakeConfigRepository([
        'notification-database.claim_retention_days' => null,
    ]));

    expect($config->claimRetentionDays())->toBeNull();
});

it('rejects a claim retention that is not a positive number of days', function (int|float|string|bool $days): void {
    $config = new NotificationDatabaseConfig(new FakeConfigRepository([
        'notification-database.claim_retention_days' => $days,
    ]));

    expect(fn () => $config->claimRetentionDays())
        ->toThrow(ConfigException::class, 'notification-database.claim_retention_days');
})->with([0, -5, '30', 'thirty', 1.5, true, '']);
