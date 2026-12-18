<?php

declare(strict_types=1);

use Marko\Config\ConfigHydrator;
use Marko\Config\ConfigMerger;
use Marko\Config\Exceptions\ConfigException;
use Marko\Testing\Fake\FakeConfigRepository;
use Marko\View\Latte\LatteViewConfig;

it('hydrates LatteViewConfig from the merged view config', function (): void {
    $merged = new ConfigMerger()->mergeAll(
        require dirname(__DIR__, 2) . '/view/config/view.php',
        require dirname(__DIR__) . '/config/view.php',
    );
    $values = [];

    foreach ($merged as $key => $value) {
        $values["view.$key"] = $value;
    }

    $config = new ConfigHydrator(new FakeConfigRepository($values))->hydrate(LatteViewConfig::class);
    $notBoolean = new ConfigHydrator(new FakeConfigRepository(['view.strict_types' => ['yes']]));

    expect($config->strictTypes)->toBe($merged['strict_types'])
        ->and(fn () => $notBoolean->hydrate(LatteViewConfig::class))
        ->toThrow(ConfigException::class, 'view.strict_types');
});
