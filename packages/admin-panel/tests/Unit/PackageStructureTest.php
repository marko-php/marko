<?php

declare(strict_types=1);

use Marko\AdminPanel\Menu\AdminMenuBuilder;
use Marko\AdminPanel\Menu\AdminMenuBuilderInterface;

it('has valid composer.json with admin, admin-auth, view, auth, session, routing dependencies', function (): void {
    $composerPath = dirname(__DIR__, 2) . '/composer.json';

    expect(file_exists($composerPath))->toBeTrue('composer.json should exist');

    $content = file_get_contents($composerPath);
    $composer = json_decode($content, true);

    expect(json_last_error())->toBe(JSON_ERROR_NONE, 'composer.json should be valid JSON')
        ->and($composer['name'])->toBe('marko/admin-panel')
        ->and($composer['require']['marko/core'])->toBe('self.version')
        ->and($composer['require']['marko/admin'])->toBe('self.version')
        ->and($composer['require']['marko/admin-auth'])->toBe('self.version')
        ->and($composer['require']['marko/view'])->toBe('self.version')
        ->and($composer['require']['marko/authentication'])->toBe('self.version')
        ->and($composer['require']['marko/session'])->toBe('self.version')
        ->and($composer['require']['marko/routing'])->toBe('self.version')
        ->and($composer['require-dev']['pestphp/pest'])->toBe('^4.0')
        ->and($composer['autoload']['psr-4'])->toHaveKey('Marko\\AdminPanel\\')
        ->and($composer['autoload']['psr-4']['Marko\\AdminPanel\\'])->toBe('src/')
        ->and($composer['autoload-dev']['psr-4'])->toHaveKey('Marko\\AdminPanel\\Tests\\')
        ->and($composer['autoload-dev']['psr-4']['Marko\\AdminPanel\\Tests\\'])->toBe('tests/')
        ->and($composer['extra']['marko']['module'])->toBeTrue();
});

it('binds AdminMenuBuilderInterface so DashboardController can be autowired', function (): void {
    $module = require dirname(__DIR__, 2) . '/module.php';

    expect($module['bindings'])->toHaveKey(AdminMenuBuilderInterface::class)
        ->and($module['bindings'][AdminMenuBuilderInterface::class])->toBe(AdminMenuBuilder::class);
});
