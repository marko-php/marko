<?php

declare(strict_types=1);

use Marko\Cache\Config\CacheConfig;
use Marko\Config\ConfigRepositoryInterface;
use Marko\Config\Exceptions\ConfigNotFoundException;
use Marko\Core\Container\Container;
use Marko\Core\Exceptions\InvalidDurationException;
use Marko\Core\Path\ProjectPaths;
use Marko\Testing\Fake\FakeConfigRepository;
use Time\Duration;

it('reads driver from config without fallback', function (): void {
    $config = new CacheConfig(new FakeConfigRepository([
        'cache.driver' => 'redis',
    ]), new ProjectPaths('/srv/app'));

    expect($config->driver())->toBe('redis');
});

it('reads path from config without fallback', function (): void {
    $config = new CacheConfig(new FakeConfigRepository([
        'cache.path' => '/var/cache',
    ]), new ProjectPaths('/srv/app'));

    expect($config->path())->toBe('/var/cache');
});

it('resolves a relative path against the project root, not the working directory', function (): void {
    $config = new CacheConfig(
        new FakeConfigRepository(['cache.path' => 'storage/cache']),
        new ProjectPaths('/srv/app'),
    );

    expect($config->path())->toBe('/srv/app/storage/cache');
});

it('gets the project root from the container', function (): void {
    $container = new Container();
    $container->instance(
        ConfigRepositoryInterface::class,
        new FakeConfigRepository(['cache.path' => 'storage/cache']),
    );
    $container->instance(ProjectPaths::class, new ProjectPaths('/srv/app'));

    expect($container->get(CacheConfig::class)->path())->toBe('/srv/app/storage/cache');
});

it('keeps a Windows absolute path as configured', function (): void {
    $config = new CacheConfig(
        new FakeConfigRepository(['cache.path' => 'C:\\app\\cache']),
        new ProjectPaths('/srv/app'),
    );

    expect($config->path())->toBe('C:\\app\\cache');
});

it('keeps an absolute path as configured', function (): void {
    $config = new CacheConfig(
        new FakeConfigRepository(['cache.path' => '/var/cache']),
        new ProjectPaths('/srv/app'),
    );

    expect($config->path())->toBe('/var/cache');
});

it('returns cache.default_ttl seconds as a Duration', function (): void {
    $config = new CacheConfig(new FakeConfigRepository([
        'cache.default_ttl' => 7200,
    ]), new ProjectPaths('/srv/app'));

    expect($config->defaultTtl())->toEqual(Duration::fromSeconds(7200));
});

it('returns a zero Duration for a default ttl of 0', function (): void {
    $config = new CacheConfig(new FakeConfigRepository([
        'cache.default_ttl' => 0,
    ]), new ProjectPaths('/srv/app'));

    expect($config->defaultTtl())->toEqual(Duration::fromSeconds(0));
});

it('throws InvalidDurationException naming cache.default_ttl when the configured ttl is negative', function (): void {
    $config = new CacheConfig(new FakeConfigRepository([
        'cache.default_ttl' => -1,
    ]), new ProjectPaths('/srv/app'));

    $config->defaultTtl();
})->throws(InvalidDurationException::class, 'cache.default_ttl');

it('throws ConfigNotFoundException when driver is missing', function (): void {
    $config = new CacheConfig(new FakeConfigRepository([]), new ProjectPaths('/srv/app'));

    $config->driver();
})->throws(ConfigNotFoundException::class);

it('throws ConfigNotFoundException when path is missing', function (): void {
    $config = new CacheConfig(new FakeConfigRepository([]), new ProjectPaths('/srv/app'));

    $config->path();
})->throws(ConfigNotFoundException::class);

it('throws ConfigNotFoundException when default_ttl is missing', function (): void {
    $config = new CacheConfig(new FakeConfigRepository([]), new ProjectPaths('/srv/app'));

    $config->defaultTtl();
})->throws(ConfigNotFoundException::class);

it('config file contains all required keys with defaults', function (): void {
    $configFile = require dirname(__DIR__, 2) . '/config/cache.php';

    expect($configFile)->toHaveKey('driver')
        ->and($configFile)->toHaveKey('path')
        ->and($configFile)->toHaveKey('default_ttl');
});
