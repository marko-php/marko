<?php

declare(strict_types=1);

use Marko\Config\ConfigHydrator;
use Marko\PubSub\PubSubConfig;
use Marko\Testing\Fake\FakeConfigRepository;

it('hydrates PubSubConfig from the shipped config file', function (): void {
    $configFile = require dirname(__DIR__) . '/config/pubsub.php';
    $values = [];

    foreach ($configFile as $key => $value) {
        $values["pubsub.$key"] = $value;
    }

    $config = new ConfigHydrator(new FakeConfigRepository($values))->hydrate(PubSubConfig::class);

    expect($config->driver)->toBe($configFile['driver'])
        ->and($config->prefix)->toBe($configFile['prefix']);
});
