<?php

declare(strict_types=1);

namespace Marko\AuthenticationToken\Tests\Config;

use Marko\AuthenticationToken\Config\TokenConfig;
use Marko\Config\ConfigHydrator;
use Marko\Config\Exceptions\ConfigException;
use Marko\Testing\Fake\FakeConfigRepository;

it('hydrates TokenConfig from the shipped config file', function (): void {
    $configFile = require dirname(__DIR__, 2) . '/config/authentication-token.php';

    $hydrate = fn (mixed $days): TokenConfig => new ConfigHydrator(new FakeConfigRepository([
        'authentication-token.token_expiration_days' => $days,
    ]))->hydrate(TokenConfig::class);

    expect($hydrate($configFile['token_expiration_days'])->expirationDays)->toBe($configFile['token_expiration_days'])
        ->and($hydrate(null)->expirationDays)->toBeNull();
});

it('rejects a token expiration below 1 day when TokenConfig is built', function (int $days): void {
    $hydrator = new ConfigHydrator(new FakeConfigRepository([
        'authentication-token.token_expiration_days' => $days,
    ]));

    expect(fn (): TokenConfig => $hydrator->hydrate(TokenConfig::class))
        ->toThrow(
            ConfigException::class,
            'authentication-token.token_expiration_days" must be a positive integer or null',
        );
})->with([0, -1]);
