<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Testing\Http\TestClient;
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
        $client = TestClient::forApplication($app);
        $show = $client->get('/shows/42');
        $link = $client->get('/shows/7/link');
        $notANumber = $client->get('/shows/abc');
        $unknown = $client->get('/nothing-here');

        expect($show->status())->toBe(200)
            ->and($show->body())->toBe('Show 42')
            ->and($link->body())->toBe('/shows/7')
            ->and($notANumber->status())->toBe(404)
            ->and($unknown->status())->toBe(404);
    },
);
