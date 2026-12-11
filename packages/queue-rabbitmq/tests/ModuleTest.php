<?php

declare(strict_types=1);

use Marko\Queue\FailedJobRepositoryInterface;
use Marko\Queue\QueueInterface;
use Marko\Queue\Rabbitmq\RabbitmqFailedJobRepository;
use Marko\Queue\Rabbitmq\RabbitmqQueue;

test('it binds QueueInterface to RabbitmqQueue as a class binding', function (): void {
    $modulePath = dirname(__DIR__) . '/module.php';

    expect(file_exists($modulePath))->toBeTrue();

    $module = require $modulePath;

    expect($module['bindings'])->toHaveKey(QueueInterface::class)
        ->and($module['bindings'][QueueInterface::class])->toBe(RabbitmqQueue::class);
});

test('it declares only the defaultQueue argument for RabbitmqQueue', function (): void {
    $module = require dirname(__DIR__) . '/module.php';

    expect($module['arguments'])->toHaveKey(RabbitmqQueue::class)
        ->and(array_keys($module['arguments'][RabbitmqQueue::class]))->toBe(['defaultQueue'])
        ->and($module['arguments'][RabbitmqQueue::class]['defaultQueue'])->toBeInstanceOf(Closure::class);
});

test('it binds FailedJobRepositoryInterface to RabbitmqFailedJobRepository', function (): void {
    $modulePath = dirname(__DIR__) . '/module.php';
    $module = require $modulePath;

    expect($module['bindings'])->toHaveKey(FailedJobRepositoryInterface::class)
        ->and($module['bindings'][FailedJobRepositoryInterface::class])->toBe(
            RabbitmqFailedJobRepository::class,
        );
});

test('it returns valid module configuration array', function (): void {
    $modulePath = dirname(__DIR__) . '/module.php';

    expect(file_exists($modulePath))->toBeTrue();

    $module = require $modulePath;

    expect($module)->toBeArray()
        ->and($module)->toHaveKey('bindings')
        ->and($module['bindings'])->toBeArray();
});

test('it has marko module flag in composer.json', function (): void {
    $composerPath = dirname(__DIR__) . '/composer.json';

    expect(file_exists($composerPath))->toBeTrue();

    $composer = json_decode(file_get_contents($composerPath), true);

    expect($composer)->toHaveKey('extra')
        ->and($composer['extra'])->toHaveKey('marko')
        ->and($composer['extra']['marko'])->toHaveKey('module')
        ->and($composer['extra']['marko']['module'])->toBeTrue();
});

test('it requires php-amqplib 3.7 or later', function (): void {
    $composer = json_decode(file_get_contents(dirname(__DIR__) . '/composer.json'), true);

    expect($composer['require']['php-amqplib/php-amqplib'])->toBe('^3.7');
});

test('it conflicts with phpseclib/phpseclib releases that have known advisories', function (): void {
    $composer = json_decode(file_get_contents(dirname(__DIR__) . '/composer.json'), true);

    expect($composer['conflict']['phpseclib/phpseclib'])->toBe('<3.0.59 || >=4.0 <4.0.4');
});
