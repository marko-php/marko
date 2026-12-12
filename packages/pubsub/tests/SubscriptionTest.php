<?php

declare(strict_types=1);

use Marko\PubSub\Subscription;
use Time\Duration;

describe('Subscription', function (): void {
    it('defines Subscription interface extending IteratorAggregate with cancel method', function (): void {
        $reflection = new ReflectionClass(Subscription::class);
        $cancelMethod = $reflection->getMethod('cancel');
        $iteratorMethod = $reflection->getMethod('getIterator');

        expect($reflection->isInterface())->toBeTrue()
            ->and($reflection->implementsInterface(IteratorAggregate::class))->toBeTrue()
            ->and($reflection->hasMethod('cancel'))->toBeTrue()
            ->and($reflection->hasMethod('getIterator'))->toBeTrue()
            ->and($cancelMethod->isPublic())->toBeTrue()
            ->and($cancelMethod->getReturnType()?->getName())->toBe('void')
            ->and($iteratorMethod->isPublic())->toBeTrue()
            ->and($iteratorMethod->getReturnType()?->getName())->toBe(Generator::class);
    });

    it('declares an optional idle interval that defaults to null on getIterator', function (): void {
        $parameters = new ReflectionMethod(Subscription::class, 'getIterator')->getParameters();

        expect($parameters)->toHaveCount(1)
            ->and($parameters[0]->getName())->toBe('idleAfter')
            ->and($parameters[0]->getType()?->allowsNull())->toBeTrue()
            ->and($parameters[0]->getType()?->getName())->toBe(Duration::class)
            ->and($parameters[0]->isDefaultValueAvailable())->toBeTrue()
            ->and($parameters[0]->getDefaultValue())->toBeNull();
    });
});
