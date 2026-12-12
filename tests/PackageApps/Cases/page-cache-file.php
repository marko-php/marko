<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\PageCache\Contracts\PageCacheInterface;
use Marko\PageCache\File\Driver\FilePageCacheDriver;
use Marko\Testing\Http\TestClient;
use Marko\Tests\PackageApps\PackageCase;

return new PackageCase(
    files: [
        ...packageAppModule('PackageApps\\PageCacheFile\\'),
        'app/package-app/src/NewsController.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\PageCacheFile;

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
        $pages = getcwd() . '/storage/page-cache/pages/*.cache';

        $before = glob($pages) ?: [];
        $first = $client->get('/news');
        $stored = glob($pages) ?: [];
        $second = $client->get('/news');

        expect($app->container->get(PageCacheInterface::class))->toBeInstanceOf(FilePageCacheDriver::class)
            ->and($before)->toBeEmpty()
            ->and($stored)->toHaveCount(1)
            ->and(file_get_contents($stored[0]))->toContain('render 1')
            ->and($first->body())->toBe('render 1')
            ->and($second->body())->toBe('render 1')
            ->and(file_get_contents(getcwd() . '/storage/news-renders.txt'))->toBe('1');

        // Without its file the page is rendered again, so the file is what served it.
        unlink($stored[0]);
        $third = $client->get('/news');

        expect($third->body())->toBe('render 2')
            ->and(glob($pages))->toHaveCount(1)
            ->and($client->get('/news')->body())->toBe('render 2');
    },
);
