<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Pagination\Cursor;
use Marko\Testing\Http\TestClient;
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
            use Marko\Pagination\Cursor;
            use Marko\Pagination\OffsetPaginator;
            use Marko\Routing\Attributes\FromQuery;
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

                #[Get('/shows')]
                public function shows(
                    #[FromQuery] ?string $cursor = null,
                ): Response {
                    $id = $cursor === null ? null : Cursor::decode($cursor)->parameter('id');

                    return Response::json(['id' => $id]);
                }
            }
            PHP,
    ],
    use: function (Application $app): void {
        $client = TestClient::forApplication($app);

        $response = $client->get('/items', ['page' => '2', 'per_page' => '500']);
        $page = $response->json();

        expect($response->status())->toBe(200)
            ->and($page['items'])->toBe([11, 12, 13, 14, 15, 16, 17, 18, 19, 20])
            ->and($page['meta'])->toBe(['total' => 25, 'per_page' => 10, 'current_page' => 2, 'last_page' => 3])
            ->and($page['links'])->toBe(['previous' => 1, 'next' => 3]);

        $last = $client->get('/items', ['page' => '3', 'per_page' => '4'])->json();

        expect($last['items'])->toBe([9, 10, 11, 12])
            ->and($last['meta']['per_page'])->toBe(4)
            ->and($last['links']['next'])->toBe(4);

        $valid = $client->withHeader('Accept', 'application/json')
            ->get('/shows', ['cursor' => new Cursor(['id' => 12])->encode()]);
        $malformed = $client->withHeader('Accept', 'application/json')
            ->get('/shows', ['cursor' => 'not-a-cursor']);

        expect($valid->status())->toBe(200)
            ->and($valid->json())->toBe(['id' => 12])
            ->and($malformed->status())->toBe(400)
            ->and($malformed->json())->toBe(['message' => 'Invalid cursor.']);
    },
);
