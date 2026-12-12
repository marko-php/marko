<?php

declare(strict_types=1);

use Marko\Core\Container\Container;
use Marko\Core\Container\PreferenceRegistry;
use Marko\Core\Exceptions\BindingException;
use Marko\Core\Tests\Unit\Container\Fixtures\T037AbstractHolder;
use Marko\Core\Tests\Unit\Container\Fixtures\T037Contract;
use Marko\Core\Tests\Unit\Container\Fixtures\T037ContractHolder;
use Marko\Core\Tests\Unit\Container\Fixtures\T037Holder;
use Marko\Core\Tests\Unit\Container\Fixtures\T037Impl;
use Marko\Core\Tests\Unit\Container\Fixtures\T037Replacement;
use Marko\Core\Tests\Unit\Container\Fixtures\T037Required;
use Marko\Core\Tests\Unit\Container\Fixtures\T037Value;
use Time\Duration;

it(
    'passes the default to a constructor parameter typed with a class whose constructor is not public',
    function (): void {
        $holder = new Container()->get(T037Holder::class);

        expect($holder->value)->toBeNull()
            ->and($holder->count)->toBe(5);
    },
);

it('resolves a class whose constructor takes a nullable Time\Duration defaulting to null', function (): void {
    $subject = new readonly class ()
    {
        public function __construct(
            public ?Duration $timeout = null,
        ) {}
    };

    expect(new Container()->get($subject::class)->timeout)->toBeNull();
});

it('still injects a bound value of a class whose constructor is not public', function (): void {
    $container = new Container();
    $container->bind(T037Value::class, fn (): T037Value => T037Value::make());

    expect($container->get(T037Holder::class)->value)->toBeInstanceOf(T037Value::class);
});

it('still injects an instance of a class whose constructor is not public', function (): void {
    $value = T037Value::make();
    $container = new Container();
    $container->instance(T037Value::class, $value);

    expect($container->get(T037Holder::class)->value)->toBe($value);
});

it('still injects the preference of a class whose constructor is not public', function (): void {
    $registry = new PreferenceRegistry();
    $registry->register(
        original: T037Value::class,
        replacement: T037Replacement::class,
    );

    expect(new Container($registry)->get(T037Holder::class)->value)->toBeInstanceOf(T037Replacement::class);
});

it('still fails for a class with a non-public constructor and no default', function (): void {
    expect(fn () => new Container()->get(T037Required::class))->toThrow(ReflectionException::class);
});

it('still injects a bound interface into a nullable parameter that has a default', function (): void {
    $container = new Container();
    $container->bind(T037Contract::class, T037Impl::class);

    expect($container->get(T037ContractHolder::class)->contract)->toBeInstanceOf(T037Impl::class);
});

it('still fails loudly for an unbound interface parameter that has a null default', function (): void {
    expect(fn () => new Container()->get(T037ContractHolder::class))->toThrow(BindingException::class);
});

it(
    'still fails loudly for an unbound abstract class with a non-public constructor and a null default',
    function (): void {
        expect(fn () => new Container()->get(T037AbstractHolder::class))->toThrow(Error::class);
    },
);

it('passes a Duration returned by an argument factory to a Duration parameter', function (): void {
    $subject = new readonly class ()
    {
        public function __construct(
            public ?Duration $timeout = null,
        ) {}
    };
    $container = new Container();
    $container->setArguments($subject::class, ['timeout' => fn (): Duration => Duration::fromSeconds(30)]);

    expect($container->get($subject::class)->timeout?->seconds)->toBe(30);
});
