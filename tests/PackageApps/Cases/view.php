<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Tests\PackageApps\PackageCase;
use Marko\View\TemplateResolverInterface;
use PackageApps\View\Storefront;

return new PackageCase(
    with: ['view-latte'],
    files: [
        // The app module supplies templates for the shop module, so `shop::greeting` has two candidates.
        'app/package-app/composer.json' => <<<'JSON'
            {
                "name": "app/package-app",
                "autoload": {"psr-4": {"PackageApps\\View\\": "src/"}},
                "extra": {"marko": {"module": true, "templates_for": "acme/shop"}}
            }
            JSON,
        'app/package-app/resources/views/greeting.latte' => 'Hello from the app, {$name}!',
        'app/package-app/src/Storefront.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\View;

            use Marko\View\ViewInterface;

            readonly class Storefront
            {
                public function __construct(
                    private ViewInterface $view,
                ) {}

                public function greet(
                    string $name,
                ): string {
                    return $this->view->renderToString('shop::greeting', ['name' => $name]);
                }

                public function footer(): string
                {
                    return $this->view->renderToString('shop::footer');
                }
            }
            PHP,
        'modules/shop/composer.json' => <<<'JSON'
            {
                "name": "acme/shop",
                "extra": {"marko": {"module": true}}
            }
            JSON,
        'modules/shop/resources/views/greeting.latte' => 'Hello from the module, {$name}!',
        'modules/shop/resources/views/footer.latte' => 'Footer of the shop module',
    ],
    use: function (Application $app): void {
        $storefront = $app->container->get(Storefront::class);
        $resolver = $app->container->get(TemplateResolverInterface::class);

        expect($storefront->greet('Ada'))->toBe('Hello from the app, Ada!')
            ->and($storefront->footer())->toBe('Footer of the shop module')
            ->and($resolver->resolve('shop::greeting'))->toEndWith('/app/package-app/resources/views/greeting.latte')
            ->and($resolver->resolve('shop::footer'))->toEndWith('/modules/shop/resources/views/footer.latte')
            ->and($resolver->all())->toContain('shop::greeting', 'shop::footer');
    },
);
