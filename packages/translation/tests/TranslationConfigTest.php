<?php

declare(strict_types=1);

use Marko\Config\ConfigHydrator;
use Marko\Testing\Fake\FakeConfigRepository;
use Marko\Translation\Config\TranslationConfig;

it('hydrates TranslationConfig from the shipped config file', function (): void {
    $configFile = require dirname(__DIR__) . '/config/translation.php';
    $values = [];

    foreach ($configFile as $key => $value) {
        $values["translation.$key"] = $value;
    }

    $config = new ConfigHydrator(new FakeConfigRepository($values))->hydrate(TranslationConfig::class);

    expect($config->locale)->toBe($configFile['locale'])
        ->and($config->fallbackLocale)->toBe($configFile['fallback_locale']);
});
