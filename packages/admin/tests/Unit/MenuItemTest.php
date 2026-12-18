<?php

declare(strict_types=1);

use Marko\Admin\Contracts\MenuItemInterface;
use Marko\Admin\MenuItem;
use Marko\Core\Support\JsonEncoder;

it('creates MenuItem value object implementing MenuItemInterface', function (): void {
    $item = new MenuItem(
        id: 'products',
        label: 'Products',
        url: '/admin/products',
        icon: 'package',
        sortOrder: 10,
        permission: 'catalog:view',
    );

    expect($item)->toBeInstanceOf(MenuItemInterface::class)
        ->and($item->getId())->toBe('products')
        ->and($item->getLabel())->toBe('Products')
        ->and($item->getUrl())->toBe('/admin/products')
        ->and($item->getIcon())->toBe('package')
        ->and($item->getSortOrder())->toBe(10)
        ->and($item->getPermission())->toBe('catalog:view');

    // Verify defaults
    $simple = new MenuItem(
        id: 'dashboard',
        label: 'Dashboard',
        url: '/admin/dashboard',
    );

    expect($simple->getIcon())->toBe('')
        ->and($simple->getSortOrder())->toBe(0)
        ->and($simple->getPermission())->toBe('');

    // Verify readonly
    $reflection = new ReflectionClass(MenuItem::class);
    expect($reflection->isReadOnly())->toBeTrue();
});

it('writes a menu item in JSON in the form of the admin API', function (): void {
    $item = new MenuItem(
        id: 'products',
        label: 'Products',
        url: '/admin/products',
        icon: 'package',
        sortOrder: 10,
        permission: 'catalog:view',
    );

    expect(json_encode($item, JSON_UNESCAPED_SLASHES))->toBe(
        '{"id":"products","label":"Products","url":"/admin/products","icon":"package","sort_order":10,"permission":"catalog:view"}',
    );
});

it('writes a menu item the same way with json_encode and JsonEncoder inside a list', function (): void {
    $items = [
        new MenuItem(
            id: 'products',
            label: 'Products',
            url: '/admin/products',
            icon: 'package',
            sortOrder: 10,
            permission: 'catalog:view',
        ),
        new MenuItem(
            id: 'dashboard',
            label: 'Dashboard',
            url: '/admin/dashboard',
        ),
    ];

    expect(JsonEncoder::encode($items))->toBe(json_encode($items))
        ->and(json_decode(JsonEncoder::encode($items), true))->toBe([
            [
                'id' => 'products',
                'label' => 'Products',
                'url' => '/admin/products',
                'icon' => 'package',
                'sort_order' => 10,
                'permission' => 'catalog:view',
            ],
            [
                'id' => 'dashboard',
                'label' => 'Dashboard',
                'url' => '/admin/dashboard',
                'icon' => '',
                'sort_order' => 0,
                'permission' => '',
            ],
        ]);
});

it('uses the getters a subclass overrides', function (): void {
    $item = new readonly class (id: 'products', label: 'Products', url: '/admin/products') extends MenuItem
    {
        public function getLabel(): string
        {
            return 'Catalog';
        }
    };

    expect(json_decode(json_encode($item), true))->toHaveKey('label', 'Catalog');
});
