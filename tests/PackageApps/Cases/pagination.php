<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Routing\Http\Request;
use Marko\Tests\PackageApps\PackageCase;

return new PackageCase(
    files: [
        ...packageAppModule('PackageApps\\Pagination\\'),
        'config/pagination.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            return [
                'max_per_page' => 10,
            ];
            PHP,
        'app/package-app/src/ItemController.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\Pagination;

            use Marko\Pagination\Config\PaginationConfig;
            use Marko\Pagination\OffsetPaginator;
            use Marko\Routing\Attributes\Get;
            use Marko\Routing\Http\Request;
            use Marko\Routing\Http\Response;

            readonly class ItemController
            {
                private const int TOTAL = 25;

                public function __construct(
                    private PaginationConfig $paginationConfig,
                ) {}

                #[Get('/items')]
                public function list(
                    Request $request,
                ): Response {
                    $perPage = $this->paginationConfig->clampPerPage(
                        (int) $request->query('per_page', $this->paginationConfig->perPage()),
                    );
                    $page = (int) $request->query('page', 1);
                    $items = array_slice(range(1, self::TOTAL), ($page - 1) * $perPage, $perPage);

                    return Response::json(new OffsetPaginator($items, self::TOTAL, $perPage, $page)->toArray());
                }
            }
            PHP,
    ],
    use: function (Application $app): void {
        $list = fn (array $query): Request => new Request(
            server: ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/items', 'REMOTE_ADDR' => '127.0.0.1'],
            query: $query,
        );

        $response = $app->router->handle($list(['page' => '2', 'per_page' => '500']));
        $page = json_decode($response->body(), true);

        expect($response->statusCode())->toBe(200)
            ->and($page['items'])->toBe([11, 12, 13, 14, 15, 16, 17, 18, 19, 20])
            ->and($page['meta'])->toBe(['total' => 25, 'per_page' => 10, 'current_page' => 2, 'last_page' => 3])
            ->and($page['links'])->toBe(['previous' => 1, 'next' => 3]);

        $last = json_decode($app->router->handle($list(['page' => '3', 'per_page' => '4']))->body(), true);

        expect($last['items'])->toBe([9, 10, 11, 12])
            ->and($last['meta']['per_page'])->toBe(4)
            ->and($last['links']['next'])->toBe(4);
    },
);
