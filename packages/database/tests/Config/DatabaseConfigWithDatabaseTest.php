<?php

declare(strict_types=1);

use Marko\Database\Config\DatabaseConfig;

it('returns a copy of the config with another database name', function (): void {
    $config = DatabaseConfig::fromArray([
        'driver' => 'pgsql',
        'host' => 'db.example.test',
        'port' => 5433,
        'database' => 'app',
        'username' => 'marko',
        'password' => 'secret',
        'sslmode' => 'require',
        'timezone' => 'Europe/Berlin',
    ]);

    $copy = $config->withDatabase('app_test_3');

    expect($copy)->not->toBe($config)
        ->and($copy->database)->toBe('app_test_3')
        ->and($config->database)->toBe('app')
        ->and($copy->driver)->toBe('pgsql')
        ->and($copy->host)->toBe('db.example.test')
        ->and($copy->port)->toBe(5433)
        ->and($copy->username)->toBe('marko')
        ->and($copy->password)->toBe('secret')
        ->and($copy->sslMode)->toBe('require')
        ->and($copy->timezone->getName())->toBe('Europe/Berlin');
});
