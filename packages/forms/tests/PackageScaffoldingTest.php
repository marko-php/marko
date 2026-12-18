<?php

declare(strict_types=1);

use Marko\Core\Container\Container;
use Marko\Forms\SessionFlashedFormState;
use Marko\Session\Contracts\FlashDataInterface;
use Marko\Session\Contracts\SessionInterface;
use Marko\Session\Flash\SessionFlashData;
use Marko\Testing\Fake\FakeSession;
use Marko\Validation\Contracts\FlashedFormStateInterface;

it('has a composer.json for marko/forms as a marko module', function (): void {
    $composer = json_decode((string) file_get_contents(dirname(__DIR__) . '/composer.json'), true);

    expect($composer['name'])->toBe('marko/forms')
        ->and($composer['type'])->toBe('marko-module')
        ->and($composer)->not->toHaveKey('version')
        ->and(array_keys($composer['require']))->toBe([
            'php',
            'marko/config',
            'marko/core',
            'marko/routing',
            'marko/security',
            'marko/session',
            'marko/validation',
            'marko/view',
        ])
        ->and($composer['autoload']['psr-4'])->toBe(['Marko\\Forms\\' => 'src/'])
        ->and($composer['extra']['marko']['module'])->toBeTrue();
});

it('binds FlashedFormStateInterface to the session-backed reader', function (): void {
    $module = require dirname(__DIR__) . '/module.php';

    expect($module['bindings'])->toBe([
        FlashedFormStateInterface::class => SessionFlashedFormState::class,
    ]);

    $container = new Container();
    $container->instance(SessionInterface::class, new FakeSession());
    $container->bind(FlashDataInterface::class, SessionFlashData::class);

    foreach ($module['bindings'] as $interface => $implementation) {
        $container->bind($interface, $implementation);
    }

    expect($container->get(FlashedFormStateInterface::class))->toBeInstanceOf(SessionFlashedFormState::class);
});
