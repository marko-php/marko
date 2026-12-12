<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Tests\PackageApps\PackageCase;

return new PackageCase(
    with: ['view-latte'],
    files: [
        ...packageAppModule('PackageApps\\Layout\\'),
        'app/package-app/resources/views/layouts/default.latte' => <<<'LATTE'
            <html><body>{slot header/}{slot content/}</body></html>
            LATTE,
        'app/package-app/resources/views/components/header.latte' => '<header>Marko Shop</header>',
        'app/package-app/resources/views/components/product.latte' => '<main><h1>Product {$productId}: {$name}</h1></main>',
        'app/package-app/resources/views/components/imprint.latte' => '<footer>Imprint</footer>',
        'app/package-app/src/DefaultLayout.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\Layout;

            use Marko\Layout\Attributes\Component;

            #[Component(
                template: 'package-app::layouts/default',
                slots: ['header', 'content'],
            )]
            class DefaultLayout {}
            PHP,
        'app/package-app/src/HeaderComponent.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\Layout;

            use Marko\Layout\Attributes\Component;

            #[Component(
                template: 'package-app::components/header',
                slot: 'header',
            )]
            class HeaderComponent {}
            PHP,
        'app/package-app/src/ProductComponent.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\Layout;

            use Marko\Layout\Attributes\Component;

            #[Component(
                template: 'package-app::components/product',
                handle: 'products_*',
                slot: 'content',
            )]
            class ProductComponent
            {
                /**
                 * @return array<string, int|string>
                 */
                public function data(
                    int $id,
                ): array {
                    return ['productId' => $id, 'name' => 'Widget <3'];
                }
            }
            PHP,
        'app/package-app/src/ImprintComponent.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\Layout;

            use Marko\Layout\Attributes\Component;

            #[Component(
                template: 'package-app::components/imprint',
                handle: 'about_*',
                slot: 'content',
            )]
            class ImprintComponent {}
            PHP,
        'app/package-app/src/ProductController.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\Layout;

            use Marko\Layout\Attributes\Layout;
            use Marko\Routing\Attributes\Get;

            #[Layout(component: DefaultLayout::class)]
            class ProductController
            {
                #[Get('/products/{id}')]
                public function show(
                    int $id,
                ): void {}
            }
            PHP,
    ],
    use: function (Application $app): void {
        $response = $app->router->handle(integrationRequest('GET', '/products/42'));

        expect($response->statusCode())->toBe(200)
            ->and($response->body())->toContain('<header>Marko Shop</header>')
            ->toContain('<main><h1>Product 42: Widget &lt;3</h1></main>')
            ->not->toContain('Imprint')
            ->not->toContain('slot');
    },
);
