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

    expect($config->prefix)->toBe($configFile['prefix']);
});

it('ships a pubsub config file whose only key is prefix', function (): void {
    $configFile = require dirname(__DIR__) . '/config/pubsub.php';

    expect(array_keys($configFile))->toBe(['prefix']);
});

it('hydrates PubSubConfig from a section that has only a prefix', function (): void {
    $config = new ConfigHydrator(new FakeConfigRepository(['pubsub.prefix' => 'app:']))->hydrate(PubSubConfig::class);

    expect($config->prefix)->toBe('app:');
});
