<?php

declare(strict_types=1);

use Marko\Admin\Contracts\AdminSectionRegistryInterface;
use Marko\Admin\Discovery\DiscoveredAdminSections;
use Marko\Core\Application;
use Marko\Tests\PackageApps\PackageCase;

return new PackageCase(
    with: ['session-file'],
    files: [
        ...packageAppModule('PackageApps\\Admin\\'),
        'app/package-app/src/CatalogSection.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\Admin;

            use Marko\Admin\Attributes\AdminPermission;
            use Marko\Admin\Attributes\AdminSection;
            use Marko\Admin\Contracts\AdminSectionInterface;
            use Marko\Admin\MenuItem;

            #[AdminSection(id: 'catalog', label: 'Catalog', icon: 'box', sortOrder: 20)]
            #[AdminPermission(id: 'catalog.products.view', label: 'View Products')]
            class CatalogSection implements AdminSectionInterface
            {
                public function getId(): string
                {
                    return 'catalog';
                }

                public function getLabel(): string
                {
                    return 'Catalog';
                }

                public function getIcon(): string
                {
                    return 'box';
                }

                public function getSortOrder(): int
                {
                    return 20;
                }

                public function getMenuItems(): array
                {
                    return [
                        new MenuItem(
                            id: 'products',
                            label: 'Products',
                            url: '/admin/catalog/products',
                            icon: 'package',
                            sortOrder: 10,
                            permission: 'catalog.products.view',
                        ),
                    ];
                }
            }
            PHP,
    ],
    use: function (Application $app): void {
        $registry = $app->container->get(AdminSectionRegistryInterface::class);
        $sections = $registry->all();
        $section = $registry->get('catalog');
        $items = $section->getMenuItems();
        $definitions = $app->container->get(DiscoveredAdminSections::class)->all();

        expect($sections)->toHaveCount(1)
            ->and($section->getLabel())->toBe('Catalog')
            ->and($section->getIcon())->toBe('box')
            ->and($section->getSortOrder())->toBe(20)
            ->and($items)->toHaveCount(1)
            ->and($items[0]->getId())->toBe('products')
            ->and($items[0]->getUrl())->toBe('/admin/catalog/products')
            ->and($items[0]->getPermission())->toBe('catalog.products.view')
            ->and($definitions)->toHaveCount(1)
            ->and($definitions[0]->id)->toBe('catalog')
            ->and($definitions[0]->permissions[0]->id)->toBe('catalog.products.view');
    },
);
