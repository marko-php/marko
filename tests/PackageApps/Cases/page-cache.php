<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Testing\Http\TestClient;
use Marko\Tests\PackageApps\PackageCase;

return new PackageCase(
    with: ['page-cache-file'],
    files: [
        ...packageAppModule('PackageApps\\PageCache\\'),
        'app/package-app/src/NewsController.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\PageCache;

            use Marko\PageCache\Attributes\Cacheable;
            use Marko\Routing\Attributes\Get;
            use Marko\Routing\Http\Response;

            class NewsController
            {
                #[Get('/news')]
                #[Cacheable(ttlSeconds: 60, tags: ['news'])]
                public function index(): Response
                {
                    $file = getcwd() . '/storage/news-renders.txt';
                    $renders = is_file($file) ? (int) file_get_contents($file) : 0;
                    $renders++;
                    file_put_contents($file, (string) $renders);

                    return new Response("render $renders");
                }
            }
            PHP,
    ],
    use: function (Application $app): void {
        $client = TestClient::forApplication($app);

        $first = $client->get('/news');
        $second = $client->get('/news');

        expect($first->body())->toBe('render 1')
            ->and($second->body())->toBe('render 1')
            ->and(file_get_contents(getcwd() . '/storage/news-renders.txt'))->toBe('1');

        $status = runIntegrationCommand($app, 'page-cache:status', ['--no-interaction']);
        $byTag = runIntegrationCommand($app, 'page-cache:purge', ['--tag=news', '--no-interaction']);
        $third = $client->get('/news');
        $fourth = $client->get('/news');

        expect($status['output'])->toContain('Driver: marko/page-cache-file')
            ->and($byTag['exitCode'])->toBe(0)
            ->and($byTag['output'])->toContain("Tag 'news' purged.")
            ->and($third->body())->toBe('render 2')
            ->and($fourth->body())->toBe('render 2');

        // A URL purge also removes the page; the test client serves https://localhost.
        $byUrl = runIntegrationCommand($app, 'page-cache:purge', ['https://localhost/news', '--no-interaction']);
        $fifth = $client->get('/news');

        expect($byUrl['exitCode'])->toBe(0)
            ->and($fifth->body())->toBe('render 3')
            ->and(file_get_contents(getcwd() . '/storage/news-renders.txt'))->toBe('3');
    },
);
