<?php

declare(strict_types=1);

use Marko\Amphp\AmphpConfig;
use Marko\Config\ConfigHydrator;
use Marko\Config\Exceptions\ConfigException;
use Marko\Testing\Fake\FakeConfigRepository;

it('hydrates AmphpConfig from the shipped config file', function (): void {
    $configFile = require dirname(__DIR__) . '/config/amphp.php';
    $values = [];

    foreach ($configFile as $key => $value) {
        $values["amphp.$key"] = $value;
    }

    $config = new ConfigHydrator(new FakeConfigRepository($values))->hydrate(AmphpConfig::class);

    expect($config->shutdownTimeout)->toBe($configFile['shutdown_timeout'])
        ->and($config->channels)->toBe($configFile['channels']);
});

it('names amphp.channels when it is not a list', function (): void {
    $hydrator = new ConfigHydrator(new FakeConfigRepository([
        'amphp.shutdown_timeout' => 30,
        'amphp.channels' => ['first' => 'orders'],
    ]));

    expect(fn () => $hydrator->hydrate(AmphpConfig::class))
        ->toThrow(ConfigException::class, 'amphp.channels');
});
