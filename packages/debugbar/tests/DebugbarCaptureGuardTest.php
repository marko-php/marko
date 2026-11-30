<?php

declare(strict_types=1);

use Marko\Config\ConfigRepository;
use Marko\Core\Environment\AppEnvironment;
use Marko\Debugbar\Access\AccessGate;
use Marko\Debugbar\Debugbar;

beforeEach(function (): void {
    Debugbar::forgetCurrent();

    $_SERVER = [
        'REQUEST_METHOD' => 'GET',
        'REQUEST_URI' => '/',
        'REMOTE_ADDR' => '127.0.0.1',
        'HTTP_HOST' => 'localhost',
    ];
});

function makeCaptureGuardDebugbar(): Debugbar
{
    $config = new ConfigRepository([
        'debugbar' => [
            'enabled' => true,
            'capture_cli' => true,
            'route' => [
                'allowed_ips' => ['127.0.0.1', '::1'],
            ],
        ],
    ]);

    return new Debugbar(
        $config,
        access: new AccessGate($config, new AppEnvironment(['APP_ENV' => 'local'])),
    );
}

it('does not record a query when no capture is active', function (): void {
    $debugbar = makeCaptureGuardDebugbar();

    $debugbar->recordQuery(
        type: 'query',
        sql: 'select * from users where token = ?',
        bindings: ['secret-token'],
        start: microtime(true),
        durationMs: 1.5,
        rows: 1,
    );

    expect($debugbar->isCapturing())->toBeFalse()
        ->and($debugbar->queries())->toBeEmpty();
});

it('does not record log entries or messages when no capture is active', function (): void {
    $debugbar = makeCaptureGuardDebugbar();

    $debugbar->recordLog('error', 'Payment failed', ['invoice' => 123]);
    $debugbar->addMessage('Loaded dashboard');
    $debugbar->warning('Careful');

    expect($debugbar->logs())->toBeEmpty()
        ->and($debugbar->messages())->toBeEmpty();
});

it('does not record view renders or measures when no capture is active', function (): void {
    $debugbar = makeCaptureGuardDebugbar();

    $debugbar->recordViewRender('render', 'app::dashboard', ['user'], microtime(true), 2.0, 128);
    $result = $debugbar->measure('expensive work', static fn (): string => 'done');

    expect($result)->toBe('done')
        ->and($debugbar->viewRenders())->toBeEmpty()
        ->and($debugbar->measures())->toBeEmpty();
});

it('records queries after boot starts a capture', function (): void {
    $debugbar = makeCaptureGuardDebugbar();

    try {
        $debugbar->boot();

        $debugbar->recordQuery(
            type: 'query',
            sql: 'select 1',
            bindings: [],
            start: microtime(true),
            durationMs: 0.5,
            rows: 1,
        );

        expect($debugbar->isCapturing())->toBeTrue()
            ->and($debugbar->queries())->toHaveCount(1);
    } finally {
        ob_end_clean();
    }
});
