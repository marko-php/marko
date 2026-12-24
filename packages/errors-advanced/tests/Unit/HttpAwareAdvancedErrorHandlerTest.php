<?php

declare(strict_types=1);

namespace Marko\ErrorsAdvanced\Tests\Unit\HttpAware;

use Marko\Core\Container\BindingRegistry;
use Marko\Core\Container\Container;
use Marko\Core\Container\PreferenceRegistry;
use Marko\Core\Environment\AppEnvironment;
use Marko\Core\Exceptions\HttpExceptionInterface;
use Marko\Core\Module\ModuleManifest;
use Marko\Errors\Contracts\DeprecationLogInterface;
use Marko\ErrorsAdvanced\AdvancedErrorHandler;
use Marko\ErrorsAdvanced\Tests\Fixtures\OutputSafeAdvancedErrorHandler;
use Marko\ErrorsSimple\Environment;
use Marko\ErrorsSimple\Tests\Fixtures\RecordingDeprecationLog;
use Marko\Testing\Fake\FakeClock;
use Psr\Clock\ClockInterface;
use ReflectionProperty;
use RuntimeException;
use Throwable;

class GoneException extends RuntimeException implements HttpExceptionInterface
{
    public function getStatusCode(): int
    {
        return 410;
    }

    public function getHeaders(): array
    {
        return ['X-Gone' => 'yes'];
    }

    public function getResponseData(): array
    {
        return ['message' => 'This resource is gone.'];
    }
}

/**
 * @param array<string, string> $server
 */
function advancedWebEnvironment(
    bool $production,
    array $server = ['HTTP_ACCEPT' => 'text/html'],
): Environment {
    return new Environment(
        'fpm-fcgi',
        ['MARKO_ENV' => $production ? 'production' : 'development'],
        $server,
    );
}

/**
 * @return array{0: OutputSafeAdvancedErrorHandler, 1: string}
 */
function handleWithAdvanced(
    Environment $environment,
    Throwable $throwable,
): array {
    $handler = new OutputSafeAdvancedErrorHandler(new FakeClock(), new RecordingDeprecationLog(), $environment);

    ob_start();
    $handler->handleException($throwable);
    $output = (string) ob_get_clean();

    return [$handler, $output];
}

/**
 * Register the module's constructor arguments on the container.
 *
 * @param array<string, mixed> $module
 */
function registerAdvancedModule(
    Container $container,
    array $module,
): void {
    new BindingRegistry($container)->registerModule(new ModuleManifest(
        'marko/errors-advanced',
        '1.0.0',
        arguments: $module['arguments'] ?? [],
        source: 'vendor',
    ));
}

describe('AdvancedErrorHandler container resolution', function (): void {
    it('builds the handler with the bound clock from the module', function (): void {
        $module = require dirname(__DIR__, 2) . '/module.php';
        $container = new Container(new PreferenceRegistry());
        $clock = new FakeClock('2026-01-01 12:00:00 UTC');
        $container->instance(ClockInterface::class, $clock);
        $container->instance(DeprecationLogInterface::class, new RecordingDeprecationLog());
        registerAdvancedModule($container, $module);

        $handler = $container->get(AdvancedErrorHandler::class);

        expect(new ReflectionProperty(AdvancedErrorHandler::class, 'clock')->getValue($handler))->toBe($clock);
    });

    it('builds the handler from the container AppEnvironment so it agrees with errors-simple', function (): void {
        $module = require dirname(__DIR__, 2) . '/module.php';
        $container = new Container(new PreferenceRegistry());
        $container->instance(ClockInterface::class, new FakeClock());
        $container->instance(DeprecationLogInterface::class, new RecordingDeprecationLog());
        $appEnvironment = new AppEnvironment(['APP_ENV' => 'local']);
        $container->instance(AppEnvironment::class, $appEnvironment);
        registerAdvancedModule($container, $module);

        $handler = $container->get(AdvancedErrorHandler::class);
        $environment = new ReflectionProperty(AdvancedErrorHandler::class, 'environment')->getValue($handler);

        expect($environment)->toBeInstanceOf(Environment::class)
            ->and($environment->appEnvironment())->toBe($appEnvironment)
            ->and($environment->isDevelopment())->toBeTrue();
    });

    it('renders the generic page when the environment is unset', function (): void {
        $environment = new Environment(
            'fpm-fcgi',
            server: ['HTTP_ACCEPT' => 'text/html'],
            appEnvironment: new AppEnvironment([]),
        );

        [, $output] = handleWithAdvanced($environment, new RuntimeException('SQLSTATE secret'));

        expect($output)->toContain('An error occurred')
            ->not->toContain('SQLSTATE');
    });
});

describe('AdvancedErrorHandler in web SAPI', function (): void {
    it('renders the generic page in production without paths, source or trace', function (): void {
        [$handler, $output] = handleWithAdvanced(
            advancedWebEnvironment(true),
            new RuntimeException('SQLSTATE[42S02] secret table'),
        );

        expect($handler->statusCodeSet)->toBe(500)
            ->and($output)->toContain('An error occurred')
            ->not->toContain('SQLSTATE')
            ->not->toContain(__FILE__)
            ->not->toContain('HttpAwareAdvancedErrorHandlerTest')
            ->not->toContain('handleWithAdvanced');
    });

    it('sets status 500 in web SAPI', function (): void {
        [$handler] = handleWithAdvanced(advancedWebEnvironment(false), new RuntimeException('Boom'));

        expect($handler->statusCodeSet)->toBe(500)
            ->and($handler->headersSent['Content-Type'])->toBe('text/html; charset=UTF-8');
    });

    it('clears output buffers before rendering', function (): void {
        [$handler] = handleWithAdvanced(advancedWebEnvironment(false), new RuntimeException('Boom'));

        expect($handler->buffersClearedCount)->toBe(1);
    });

    it('renders JSON when the client accepts JSON', function (): void {
        [$handler, $output] = handleWithAdvanced(
            advancedWebEnvironment(true, ['HTTP_ACCEPT' => 'application/json']),
            new RuntimeException('secret'),
        );

        expect($handler->headersSent['Content-Type'])->toBe('application/json')
            ->and(json_decode($output, true))->toBe(['message' => 'Server Error']);
    });

    it('renders JSON for a JSON body with Accept */*', function (): void {
        [$handler, $output] = handleWithAdvanced(
            advancedWebEnvironment(
                true,
                ['HTTP_ACCEPT' => '*/*', 'CONTENT_TYPE' => 'application/json'],
            ),
            new RuntimeException('secret'),
        );

        expect($handler->headersSent['Content-Type'])->toBe('application/json')
            ->and(json_decode($output, true))->toBe(['message' => 'Server Error']);
    });

    it('renders HTML when Accept prefers HTML over JSON', function (): void {
        [$handler, $output] = handleWithAdvanced(
            advancedWebEnvironment(true, ['HTTP_ACCEPT' => 'text/html, application/json;q=0.5']),
            new RuntimeException('secret'),
        );

        expect($handler->headersSent['Content-Type'])->toBe('text/html; charset=UTF-8')
            ->and($output)->toContain('An error occurred');
    });

    it('uses the status of an HttpExceptionInterface that reaches the handler', function (): void {
        [$handler, $output] = handleWithAdvanced(
            advancedWebEnvironment(true, ['HTTP_ACCEPT' => 'application/json']),
            new GoneException('internal'),
        );

        expect($handler->statusCodeSet)->toBe(410)
            ->and($handler->headersSent['X-Gone'])->toBe('yes')
            ->and(json_decode($output, true))->toBe(['message' => 'This resource is gone.']);
    });

    it('does not set a status code in CLI', function (): void {
        [$handler] = handleWithAdvanced(
            new Environment('cli', ['MARKO_ENV' => 'development']),
            new RuntimeException('Boom'),
        );

        expect($handler->statusCodeSet)->toBeNull();
    });
});
