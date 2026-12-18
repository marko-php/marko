<?php

declare(strict_types=1);

use Marko\Config\ConfigHydrator;
use Marko\Config\ConfigMerger;
use Marko\Testing\Fake\FakeConfigRepository;
use Marko\View\Twig\TwigViewConfig;

it('hydrates TwigViewConfig from the merged view config', function (): void {
    $merged = new ConfigMerger()->mergeAll(
        require dirname(__DIR__, 2) . '/view/config/view.php',
        require dirname(__DIR__) . '/config/view.php',
    );
    $values = [];

    foreach ($merged as $key => $value) {
        $values["view.$key"] = $value;
    }

    $config = new ConfigHydrator(new FakeConfigRepository($values))->hydrate(TwigViewConfig::class);

    expect($config->cacheDirectory)->toBe($merged['cache_directory'])
        ->and($config->extension)->toBe($merged['extension'])
        ->and($config->autoRefresh)->toBe($merged['auto_refresh'])
        ->and($config->strictVariables)->toBe($merged['strict_variables'])
        ->and($config->autoescape)->toBe($merged['autoescape'])
        ->and($config->debug)->toBe($merged['debug'])
        ->and($config->charset)->toBe($merged['charset']);
});
