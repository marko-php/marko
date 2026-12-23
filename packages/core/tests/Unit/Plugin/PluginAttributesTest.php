<?php

declare(strict_types=1);

use Marko\Core\Attributes\After;
use Marko\Core\Attributes\Before;
use Marko\Core\Attributes\Plugin;

it('creates Plugin attribute with target class parameter', function (): void {
    $attribute = new Plugin(target: 'App\Services\UserService');

    expect($attribute->target)->toBe('App\Services\UserService');
});

it('creates the Before and After attributes with only a method', function (): void {
    $parameters = fn (string $attribute): array => array_map(
        fn (ReflectionParameter $parameter): string => $parameter->getName(),
        new ReflectionClass($attribute)->getConstructor()->getParameters(),
    );

    expect($parameters(Before::class))->toBe(['method'])
        ->and($parameters(After::class))->toBe(['method'])
        ->and(new Before('save')->method)->toBe('save')
        ->and(new After('delete')->method)->toBe('delete');
});

it('creates Before attribute with optional method parameter', function (): void {
    $attribute = new Before(method: 'beforeSave');

    expect($attribute->method)->toBe('beforeSave');
});

it('creates After attribute with optional method parameter', function (): void {
    $attribute = new After(method: 'afterSave');

    expect($attribute->method)->toBe('afterSave');
});

it('defaults method to null when not specified on Before', function (): void {
    $attribute = new Before();

    expect($attribute->method)->toBeNull();
});

it('defaults method to null when not specified on After', function (): void {
    $attribute = new After();

    expect($attribute->method)->toBeNull();
});
