<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Tests\PackageApps\PackageCase;

return new PackageCase(
    files: [
        ...packageAppModule('PackageApps\\Routing\\'),
        'app/package-app/src/ShowController.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\Routing;

            use Marko\Routing\Attributes\Get;
            use Marko\Routing\Http\Response;
            use Marko\Routing\UrlGeneratorInterface;

            readonly class ShowController
            {
                public function __construct(
                    private UrlGeneratorInterface $urlGenerator,
                ) {}

                #[Get('/shows/{id:\d+}', name: 'shows.show')]
                public function show(
                    int $id,
                ): Response {
                    return new Response("Show $id");
                }

                #[Get('/shows/{id:\d+}/link')]
                public function link(
                    int $id,
                ): Response {
                    return new Response($this->urlGenerator->route('shows.show', ['id' => $id]));
                }
            }
            PHP,
    ],
    use: function (Application $app): void {
        $show = $app->router->handle(integrationRequest('GET', '/shows/42'));
        $link = $app->router->handle(integrationRequest('GET', '/shows/7/link'));
        $notANumber = $app->router->handle(integrationRequest('GET', '/shows/abc'));
        $unknown = $app->router->handle(integrationRequest('GET', '/nothing-here'));

        expect($show->statusCode())->toBe(200)
            ->and($show->body())->toBe('Show 42')
            ->and($link->body())->toBe('/shows/7')
            ->and($notANumber->statusCode())->toBe(404)
            ->and($unknown->statusCode())->toBe(404);
    },
);
