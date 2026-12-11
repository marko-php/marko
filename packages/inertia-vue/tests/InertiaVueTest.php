<?php

declare(strict_types=1);

use Marko\Inertia\Frontend\InertiaFrontendInterface;
use Marko\Inertia\Vue\VueInertiaFrontend;

test('inertia-vue config overlays the parent inertia config', function (): void {
    $config = require dirname(__DIR__).'/config/inertia.php';

    expect($config['assetEntry'])->toBe('app/vue-web/resources/js/app.js');
    expect($config)->not->toHaveKey('ssrEntry');
});

test('inertia-vue binds the inertia frontend marker', function (): void {
    $module = require dirname(__DIR__).'/module.php';

    expect($module['bindings'])->toHaveKey(InertiaFrontendInterface::class)
        ->and($module['bindings'][InertiaFrontendInterface::class])->toBe(VueInertiaFrontend::class);
});

test('vue inertia frontend identifies itself', function (): void {
    expect((new VueInertiaFrontend())->name())->toBe('vue');
});

test('inertia-vue is a marko module', function (): void {
    $composer = json_decode(
        file_get_contents(dirname(__DIR__).'/composer.json'),
        true,
        flags: JSON_THROW_ON_ERROR,
    );

    expect(file_exists(dirname(__DIR__).'/module.php'))->toBeTrue()
        ->and($composer['extra']['marko']['module'])->toBeTrue()
        ->and($composer['autoload']['psr-4'])->toHaveKey('Marko\\Inertia\\Vue\\');
});
