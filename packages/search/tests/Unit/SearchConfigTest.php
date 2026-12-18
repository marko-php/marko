<?php

declare(strict_types=1);

use Marko\Config\ConfigHydrator;
use Marko\Search\Config\SearchConfig;
use Marko\Search\Exceptions\SearchException;
use Marko\Testing\Fake\FakeConfigRepository;

it('hydrates SearchConfig from the shipped config file', function (): void {
    $configFile = require dirname(__DIR__, 2) . '/config/search.php';
    $values = [];

    foreach ($configFile as $key => $value) {
        $values["search.$key"] = $value;
    }

    $config = new ConfigHydrator(new FakeConfigRepository($values))->hydrate(SearchConfig::class);

    expect($config->maxPerPage)->toBe($configFile['max_per_page'])
        ->and($config->maxOffset)->toBe($configFile['max_offset']);
});

it('clamps a requested per-page value to between 1 and max_per_page', function (): void {
    $config = new SearchConfig(maxPerPage: 25, maxOffset: 500);

    expect($config->clampPerPage(10))->toBe(10)
        ->and($config->clampPerPage(26))->toBe(25)
        ->and($config->clampPerPage(100000000))->toBe(25)
        ->and($config->clampPerPage(0))->toBe(1)
        ->and($config->clampPerPage(-5))->toBe(1);
});

it('rejects a max_per_page below 1 when SearchConfig is built', function (int $maxPerPage): void {
    $hydrator = new ConfigHydrator(new FakeConfigRepository([
        'search.max_per_page' => $maxPerPage,
        'search.max_offset' => 10000,
    ]));

    expect(fn (): SearchConfig => $hydrator->hydrate(SearchConfig::class))
        ->toThrow(SearchException::class, "search.max_per_page must be a positive integer, got $maxPerPage");
})->with([0, -5]);
