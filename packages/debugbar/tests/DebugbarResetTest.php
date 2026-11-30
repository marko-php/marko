<?php

declare(strict_types=1);

use Marko\Config\ConfigRepository;
use Marko\Core\Container\Container;
use Marko\Core\Environment\AppEnvironment;
use Marko\Core\Path\ProjectPaths;
use Marko\Core\RequestStateResetter;
use Marko\Debugbar\Access\AccessGate;
use Marko\Debugbar\Debugbar;
use Marko\Debugbar\Storage\DebugbarStorage;

beforeEach(function (): void {
    Debugbar::forgetCurrent();

    $_SERVER = [
        'REQUEST_METHOD' => 'GET',
        'REQUEST_URI' => '/dashboard',
        'HTTP_ACCEPT' => 'text/html',
        'REMOTE_ADDR' => '127.0.0.1',
        'HTTP_HOST' => 'localhost',
    ];
});

/**
 * @return array{debugbar: Debugbar, storage: DebugbarStorage}
 */
function makeResettableDebugbar(): array
{
    $basePath = sys_get_temp_dir() . '/marko-debugbar-reset-' . bin2hex(random_bytes(8));
    $config = new ConfigRepository([
        'debugbar' => [
            'enabled' => true,
            'capture_cli' => true,
            'collectors' => ['messages' => true, 'time' => true, 'database' => true, 'logs' => true, 'views' => true],
            'options' => ['database' => ['with_bindings' => true, 'slow_threshold_ms' => 100]],
            'storage' => ['enabled' => true, 'path' => 'storage/debugbar', 'max_files' => 100],
        ],
    ]);
    $storage = new DebugbarStorage($config, new ProjectPaths($basePath));
    $debugbar = new Debugbar(
        $config,
        $storage,
        access: new AccessGate($config, new AppEnvironment(['APP_ENV' => 'local'])),
    );
    (new ReflectionProperty(Debugbar::class, 'capturing'))->setValue($debugbar, true);

    return ['debugbar' => $debugbar, 'storage' => $storage];
}

function recordResettableState(
    Debugbar $debugbar,
): void {
    $debugbar->info('hello');
    $debugbar->measure('done', fn (): null => null);
    $debugbar->recordQuery('select', 'SELECT 1', [], microtime(true), 1.0, 1);
    $debugbar->recordLog('info', 'logged');
    $debugbar->recordViewRender('render', 'home', ['a'], microtime(true), 1.0, 10);
}

it('is reset by RequestStateResetter when resolved from the container', function (): void {
    ['debugbar' => $debugbar] = makeResettableDebugbar();
    $debugbar->recordQuery('select', 'SELECT 1', [], microtime(true), 1.0, 1);
    $container = new Container();
    $container->instance(Debugbar::class, $debugbar);

    new RequestStateResetter($container)->reset();

    expect($debugbar->queries())->toBeEmpty()
        ->and($debugbar->isCapturing())->toBeFalse();
});

it('clears all recorded debug data on reset', function (): void {
    ['debugbar' => $debugbar] = makeResettableDebugbar();
    recordResettableState($debugbar);
    expect($debugbar->messages())->not->toBeEmpty()
        ->and($debugbar->measures())->not->toBeEmpty()
        ->and($debugbar->queries())->not->toBeEmpty()
        ->and($debugbar->logs())->not->toBeEmpty()
        ->and($debugbar->viewRenders())->not->toBeEmpty();

    $debugbar->reset();

    expect($debugbar->messages())->toBeEmpty()
        ->and($debugbar->measures())->toBeEmpty()
        ->and($debugbar->queries())->toBeEmpty()
        ->and($debugbar->logs())->toBeEmpty()
        ->and($debugbar->viewRenders())->toBeEmpty();
});

it('stops capturing on reset', function (): void {
    ['debugbar' => $debugbar] = makeResettableDebugbar();
    expect($debugbar->isCapturing())->toBeTrue();

    $debugbar->reset();

    expect($debugbar->isCapturing())->toBeFalse();
});

it('discards a measure started before reset so stopping it afterwards records nothing', function (): void {
    ['debugbar' => $debugbar] = makeResettableDebugbar();
    $debugbar->startMeasure('slow');

    $debugbar->reset();
    $debugbar->stopMeasure('slow');

    expect($debugbar->measures())->toBeEmpty();
});

it('keeps stored snapshots and the current instance on reset', function (): void {
    ['debugbar' => $debugbar, 'storage' => $storage] = makeResettableDebugbar();
    $storage->put(['id' => '0123456789abcdef']);

    $debugbar->reset();

    expect($storage->get('0123456789abcdef'))->not->toBeNull()
        ->and(Debugbar::current())->toBe($debugbar);
});
