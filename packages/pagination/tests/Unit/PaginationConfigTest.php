<?php

declare(strict_types=1);

use Marko\Config\ConfigHydrator;
use Marko\Pagination\Config\PaginationConfig;
use Marko\Pagination\Exceptions\PaginationException;
use Marko\Testing\Fake\FakeConfigRepository;

it('hydrates PaginationConfig from the shipped config file', function (): void {
    $configFile = require dirname(__DIR__, 2) . '/config/pagination.php';
    $values = [];

    foreach ($configFile as $key => $value) {
        $values["pagination.$key"] = $value;
    }

    $config = new ConfigHydrator(new FakeConfigRepository($values))->hydrate(PaginationConfig::class);

    expect($config->perPage)->toBe($configFile['per_page'])
        ->and($config->maxPerPage)->toBe($configFile['max_per_page']);
});

it('clamps requested perPage to max_per_page', function (): void {
    $config = new PaginationConfig(perPage: 15, maxPerPage: 100);

    expect($config->clampPerPage(200))->toBe(100)
        ->and($config->clampPerPage(50))->toBe(50)
        ->and($config->clampPerPage(100))->toBe(100);
});

it('clamps perPage to 1 minimum', function (): void {
    $config = new PaginationConfig(perPage: 15, maxPerPage: 100);

    expect($config->clampPerPage(0))->toBe(1)
        ->and($config->clampPerPage(-5))->toBe(1);
});

it('provides default config file with per_page and max_per_page', function (): void {
    $configFile = require dirname(__DIR__, 2) . '/config/pagination.php';

    expect($configFile)->toBeArray()
        ->and($configFile)->toHaveKey('per_page')
        ->and($configFile)->toHaveKey('max_per_page')
        ->and($configFile['per_page'])->toBe(15)
        ->and($configFile['max_per_page'])->toBe(100);
});

it('rejects a max_per_page below 1 when PaginationConfig is built', function (int $maxPerPage): void {
    $hydrator = new ConfigHydrator(new FakeConfigRepository([
        'pagination.per_page' => 15,
        'pagination.max_per_page' => $maxPerPage,
    ]));

    expect(fn (): PaginationConfig => $hydrator->hydrate(PaginationConfig::class))
        ->toThrow(PaginationException::class, "pagination.max_per_page must be a positive integer, got $maxPerPage");
})->with([0, -5]);
