<?php

declare(strict_types=1);

use Marko\Core\Container\Container;
use Marko\Core\Container\PreferenceRegistry;
use Marko\Core\Path\ProjectPaths;
use Marko\Log\Config\LogConfig;
use Marko\Log\Exceptions\InvalidLogConfigException;
use Marko\Log\LoggerFactory;
use Marko\Log\Tests\Fixtures\RecordingHandler;
use Marko\Log\Tests\Fixtures\SecondRecordingHandler;
use Marko\Testing\Fake\FakeConfigRepository;

function loggerFactoryWith(
    Container $container,
    array $config,
): LoggerFactory {
    return new LoggerFactory(
        config: new LogConfig(new FakeConfigRepository([
            'log.handler_map' => [
                'file' => RecordingHandler::class,
                'stream' => SecondRecordingHandler::class,
            ],
            ...$config,
        ]), new ProjectPaths('/project')),
        container: $container,
    );
}

it('resolves every configured handler from the container and stacks them in order', function (): void {
    $container = new Container(new PreferenceRegistry());
    $file = new RecordingHandler('file');
    $stream = new SecondRecordingHandler('stream');
    $container->instance(RecordingHandler::class, $file);
    $container->instance(SecondRecordingHandler::class, $stream);

    $handlers = loggerFactoryWith($container, ['log.handlers' => ['stream', 'file']])->handlers();

    expect($handlers)->toBe([$stream, $file]);
});

it('throws for an unknown handler name before resolving anything', function (): void {
    $container = new Container(new PreferenceRegistry());

    expect(fn () => loggerFactoryWith($container, ['log.handlers' => ['syslog']])->handlers())
        ->toThrow(InvalidLogConfigException::class, "Unknown log handler 'syslog'");
});
