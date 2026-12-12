<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Tests\PackageApps\PackageCase;

return new PackageCase(
    files: [
        ...packageAppModule('PackageApps\\Api\\'),
        'app/package-app/src/PostResource.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\Api;

            use Marko\Api\Resource\JsonResource;

            class PostResource extends JsonResource
            {
                public function toArray(): array
                {
                    return [
                        'title' => $this->resource->title,
                        'slug' => $this->resource->slug,
                        'edit_url' => $this->when(
                            $this->resource->isEditable,
                            '/posts/' . $this->resource->slug . '/edit',
                        ),
                        'internal' => $this->missing(),
                    ];
                }
            }
            PHP,
        'app/package-app/src/PostController.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\Api;

            use Marko\Api\Resource\ResourceCollection;
            use Marko\Pagination\OffsetPaginator;
            use Marko\Routing\Attributes\Get;
            use Marko\Routing\Http\Response;

            class PostController
            {
                #[Get('/posts')]
                public function index(): Response
                {
                    $posts = [self::post('hello-world', 'Hello World', true), self::post('locked', 'Locked', false)];
                    $paginator = new OffsetPaginator($posts, total: 2, perPage: 15, currentPage: 1);

                    return new ResourceCollection($paginator->items(), PostResource::class)
                        ->withPagination($paginator)
                        ->additional(['category' => 'news'])
                        ->toResponse();
                }

                #[Get('/posts/{slug}')]
                public function show(
                    string $slug,
                ): Response {
                    $post = $slug === 'hello-world'
                        ? self::post('hello-world', 'Hello World', true)
                        : self::post('locked', 'Locked', false);

                    return new PostResource($post)->toResponse();
                }

                private static function post(
                    string $slug,
                    string $title,
                    bool $isEditable,
                ): object {
                    return (object) ['slug' => $slug, 'title' => $title, 'isEditable' => $isEditable];
                }
            }
            PHP,
    ],
    use: function (Application $app): void {
        $editable = $app->router->handle(integrationRequest('GET', '/posts/hello-world'));
        $locked = $app->router->handle(integrationRequest('GET', '/posts/locked'));
        $index = $app->router->handle(integrationRequest('GET', '/posts'));

        expect($editable->statusCode())->toBe(200)
            ->and($editable->headers()['Content-Type'])->toContain('application/json')
            ->and(json_decode($editable->body(), true, flags: JSON_THROW_ON_ERROR))->toBe([
                'data' => [
                    'title' => 'Hello World',
                    'slug' => 'hello-world',
                    'edit_url' => '/posts/hello-world/edit',
                ],
            ])
            ->and(json_decode($locked->body(), true, flags: JSON_THROW_ON_ERROR))->toBe([
                'data' => [
                    'title' => 'Locked',
                    'slug' => 'locked',
                ],
            ])
            ->and(json_decode($index->body(), true, flags: JSON_THROW_ON_ERROR))->toBe([
                'data' => [
                    ['title' => 'Hello World', 'slug' => 'hello-world', 'edit_url' => '/posts/hello-world/edit'],
                    ['title' => 'Locked', 'slug' => 'locked'],
                ],
                'meta' => [
                    'page' => 1,
                    'per_page' => 15,
                    'total' => 2,
                    'total_pages' => 1,
                    'category' => 'news',
                ],
            ]);
    },
);
