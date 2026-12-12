<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Tests\PackageApps\PackageCase;
use PackageApps\Search\Entity\Post;
use PackageApps\Search\PostSearch;
use PackageApps\Search\Repository\PostRepository;

return new PackageCase(
    with: ['database-sqlite'],
    files: [
        'config/database.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            return [
                'driver' => 'sqlite',
                'database' => 'storage/database.sqlite',
            ];
            PHP,
        ...packageAppModule('PackageApps\\Search\\'),
        'app/package-app/src/Entity/Post.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\Search\Entity;

            use Marko\Database\Attributes\Column;
            use Marko\Database\Attributes\Table;
            use Marko\Database\Entity\Entity;
            use Marko\Search\Contracts\SearchableInterface;

            #[Table('posts')]
            class Post extends Entity implements SearchableInterface
            {
                #[Column(primaryKey: true, autoIncrement: true)]
                public ?int $id = null;

                #[Column(length: 255)]
                public string $title = '';

                public function getSearchableFields(): array
                {
                    return ['title' => 1.0];
                }
            }
            PHP,
        'app/package-app/src/Repository/PostRepository.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\Search\Repository;

            use Marko\Database\Repository\Repository;
            use PackageApps\Search\Entity\Post;

            /**
             * @extends Repository<Post>
             */
            class PostRepository extends Repository
            {
                protected const string ENTITY_CLASS = Post::class;
            }
            PHP,
        'app/package-app/src/PostSearch.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\Search;

            use Marko\Search\Contracts\SearchDriverFactoryInterface;
            use Marko\Search\Value\SearchCriteria;
            use Marko\Search\Value\SearchResult;
            use PackageApps\Search\Entity\Post;

            readonly class PostSearch
            {
                public function __construct(
                    private SearchDriverFactoryInterface $searchDriverFactory,
                ) {}

                public function find(
                    string $query,
                ): SearchResult {
                    return $this->searchDriverFactory
                        ->create('posts', new Post())
                        ->search($query, SearchCriteria::create($query));
                }
            }
            PHP,
    ],
    use: function (Application $app): void {
        migratePackageApp($app);

        foreach (['Hello world', 'Goodbye'] as $title) {
            $post = new Post();
            $post->title = $title;
            $app->container->get(PostRepository::class)->save($post);
        }

        $result = $app->container->get(PostSearch::class)->find('Hello');

        expect($result->items)->toBe([['title' => 'Hello world']])
            ->and($result->total)->toBe(1);
    },
);
