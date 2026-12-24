<?php

declare(strict_types=1);

use Marko\Core\Container\Container;
use Marko\Core\Container\PreferenceRegistry;
use Marko\Core\Environment\AppEnvironment;
use Marko\Errors\Contracts\DeprecationLogInterface;
use Marko\Errors\Contracts\ErrorHandlerInterface;
use Marko\ErrorsAdvanced\AdvancedErrorHandler;
use Marko\ErrorsAdvanced\PrettyHtmlFormatter;
use Marko\ErrorsSimple\Tests\Fixtures\RecordingDeprecationLog;
use Marko\Testing\Fake\FakeClock;
use Psr\Clock\ClockInterface;

describe('errors-advanced module arguments', function (): void {
    it('binds ErrorHandlerInterface to the advanced handler', function (): void {
        $module = require dirname(__DIR__, 2) . '/module.php';

        expect($module['bindings'])->toBe([ErrorHandlerInterface::class => AdvancedErrorHandler::class])
            ->and($module)->not->toHaveKey('boot')
            ->and($module)->not->toHaveKey('shutdown');
    });

    it('builds AdvancedErrorHandler without a pretty html formatter', function (): void {
        $module = require dirname(__DIR__, 2) . '/module.php';
        $container = new Container(new PreferenceRegistry());
        $container->instance(ClockInterface::class, new FakeClock());
        $container->instance(DeprecationLogInterface::class, new RecordingDeprecationLog());
        $container->instance(AppEnvironment::class, new AppEnvironment(['APP_ENV' => 'local']));

        foreach ($module['arguments'] as $class => $arguments) {
            $container->setArguments($class, $arguments);
        }

        $handler = $container->get(AdvancedErrorHandler::class);

        expect($handler)->toBeInstanceOf(AdvancedErrorHandler::class)
            ->and(array_keys($module['arguments'][AdvancedErrorHandler::class]))->toBe(['prettyHtmlFormatter'])
            ->and(new ReflectionProperty(AdvancedErrorHandler::class, 'prettyHtmlFormatter')->getValue($handler))
            ->toBeInstanceOf(PrettyHtmlFormatter::class);
    });
});
