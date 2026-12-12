<?php

declare(strict_types=1);

use Marko\Config\ConfigRepositoryInterface;
use Marko\Core\Container\Container;
use Marko\Core\Container\ContainerInterface;
use Marko\Core\Path\ProjectPaths;
use Marko\Inertia\Inertia;
use Marko\Inertia\Ssr\CurlSsrTransport;
use Marko\Inertia\Ssr\SsrClient;
use Marko\Inertia\Ssr\SsrTransportInterface;
use Marko\Inertia\Tests\FlashedErrors;
use Marko\Session\Contracts\SessionInterface;
use Marko\Testing\Fake\FakeConfigRepository;
use Marko\Testing\Fake\FakeSession;
use Marko\Validation\Contracts\FlashedFormStateInterface;
use Marko\Vite\Vite;

test('module binds ssr transport and registers inertia singletons', function () {
    $module = require dirname(__DIR__) . '/module.php';

    expect($module)->toHaveKey('bindings')
        ->and($module['bindings'])->toHaveKey(SsrTransportInterface::class)
        ->and($module['bindings'][SsrTransportInterface::class])->toBe(CurlSsrTransport::class)
        ->and($module)->toHaveKey('singletons')
        ->and($module['singletons'])->toContain(Inertia::class)
        ->and($module['singletons'])->toContain(SsrClient::class);
});

test('it resolves the SSR transport from the container with its default timeouts', function () {
    $module = require dirname(__DIR__) . '/module.php';
    $container = new Container();
    $container->bind(SsrTransportInterface::class, $module['bindings'][SsrTransportInterface::class]);

    expect($container->get(SsrTransportInterface::class))->toEqual(new CurlSsrTransport());
});

test('it declares only the formState argument for Inertia', function () {
    $module = require dirname(__DIR__) . '/module.php';

    expect($module['singletons'])->toContain(Inertia::class)
        ->and(array_keys($module['arguments'][Inertia::class]))->toBe(['formState']);
});

/**
 * A container with everything Inertia's constructor resolves.
 */
function inertiaModuleContainer(): Container
{
    $config = new FakeConfigRepository([
        'inertia.ssr.enabled' => false,
        'inertia.ssr.url' => 'http://localhost:13714',
    ]);
    $container = new Container();
    $container->instance(ContainerInterface::class, $container);
    $container->instance(ConfigRepositoryInterface::class, $config);
    $container->instance(SessionInterface::class, new FakeSession());
    $container->instance(Vite::class, new Vite($config, new ProjectPaths(dirname(__DIR__))));
    $container->instance(SsrClient::class, new SsrClient($config, new CurlSsrTransport()));

    $module = require dirname(__DIR__) . '/module.php';

    foreach ($module['singletons'] as $abstract) {
        $container->singleton($abstract);
    }

    foreach ($module['arguments'] as $class => $arguments) {
        $container->setArguments($class, $arguments);
    }

    return $container;
}

test('it builds Inertia without form state when none is bound', function () {
    $inertia = inertiaModuleContainer()->get(Inertia::class);

    expect(new ReflectionProperty(Inertia::class, 'formState')->getValue($inertia))->toBeNull();
});

test('it shares one Inertia instance', function () {
    $container = inertiaModuleContainer();

    expect($container->get(Inertia::class))->toBe($container->get(Inertia::class));
});

test('module gives Inertia the bound flashed form state reader', function () {
    $container = inertiaModuleContainer();
    $formState = new FlashedErrors(['email' => ['Required.']]);
    $container->instance(FlashedFormStateInterface::class, $formState);

    $inertia = $container->get(Inertia::class);

    expect(new ReflectionProperty(Inertia::class, 'formState')->getValue($inertia))->toBe($formState);
});

test('module stays minimal and avoids framework defaults', function () {
    $module = require dirname(__DIR__) . '/module.php';

    expect($module)->not->toHaveKey('enabled')
        ->and($module)->not->toHaveKey('sequence');
});

test('inertia config declares frontend overlay slots', function () {
    $config = require dirname(__DIR__) . '/config/inertia.php';

    expect($config['version'])->toBeNull()
        ->and($config['asset_entry'])->toBeNull()
        ->and($config['ssr']['enabled'])->toBeFalse()
        ->and($config['ssr']['url'])->toBe('http://localhost:13714');
});
