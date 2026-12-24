<?php

declare(strict_types=1);

use Marko\Layout\ComponentDefinition;

it('stores component class name', function (): void {
    $definition = new ComponentDefinition(
        'App\Components\HeaderComponent',
        'header.phtml',
        null,
        ['default'],
        [],
        0,
    );

    expect($definition->className)->toBe('App\Components\HeaderComponent');
});

it('stores template from attribute', function (): void {
    $definition = new ComponentDefinition(
        'App\Components\HeaderComponent',
        'header.phtml',
        null,
        ['default'],
        [],
        0,
    );

    expect($definition->template)->toBe('header.phtml');
});

it('stores slot from attribute', function (): void {
    $definition = new ComponentDefinition(
        'App\Components\NavComponent',
        'nav.phtml',
        'header.nav',
        ['default'],
        [],
        0,
    );

    expect($definition->slot)->toBe('header.nav');
});

it('stores resolved handle strings', function (): void {
    $definition = new ComponentDefinition(
        'App\Components\HeaderComponent',
        'header.phtml',
        null,
        ['default', 'catalog_product_view'],
        [],
        0,
    );

    expect($definition->handles)->toBe(['default', 'catalog_product_view']);
});

it('stores slots array for nested composition', function (): void {
    $definition = new ComponentDefinition(
        'App\Components\TabsComponent',
        'tabs.phtml',
        null,
        ['default'],
        ['tab.details', 'tab.reviews'],
        0,
    );

    expect($definition->slots)->toBe(['tab.details', 'tab.reviews']);
});

it('stores sortOrder defaulting to 0', function (): void {
    $definition = new ComponentDefinition(
        'App\Components\HeaderComponent',
        'header.phtml',
        null,
        ['default'],
        [],
        0,
    );

    expect($definition->sortOrder)->toBe(0);
});

it('stores before and after class references', function (): void {
    $definition = new ComponentDefinition(
        'App\Components\NavComponent',
        'nav.phtml',
        null,
        ['default'],
        [],
        0,
        'App\Components\HeaderComponent',
        'App\Components\FooterComponent',
    );

    expect($definition->before)->toBe('App\Components\HeaderComponent')
        ->and($definition->after)->toBe('App\Components\FooterComponent');
});

it('can determine if it has a data method via reflection', function (): void {
    $classWithData = new class ()
    {
        public function data(): array
        {
            return [];
        }
    };

    $classWithoutData = new class () {};

    $withData = new ComponentDefinition(
        $classWithData::class,
        'component.phtml',
        null,
        ['default'],
        [],
        0,
    );

    $withoutData = new ComponentDefinition(
        $classWithoutData::class,
        'component.phtml',
        null,
        ['default'],
        [],
        0,
    );

    expect($withData->hasDataMethod())->toBeTrue()
        ->and($withoutData->hasDataMethod())->toBeFalse();
});

it('can determine if it defines sub-slots', function (): void {
    $withSlots = new ComponentDefinition(
        'App\Components\TabsComponent',
        'tabs.phtml',
        null,
        ['default'],
        ['tab.details', 'tab.reviews'],
        0,
    );

    $withoutSlots = new ComponentDefinition(
        'App\Components\HeaderComponent',
        'header.phtml',
        null,
        ['default'],
        [],
        0,
    );

    expect($withSlots->hasSubSlots())->toBeTrue()
        ->and($withoutSlots->hasSubSlots())->toBeFalse();
});
