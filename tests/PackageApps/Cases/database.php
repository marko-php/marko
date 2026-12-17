<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Database\Connection\ConnectionInterface;
use Marko\Database\Connection\TransactionInterface;
use Marko\Testing\Http\TestClient;
use Marko\Tests\PackageApps\PackageCase;
use PackageApps\Database\Entity\Author;
use PackageApps\Database\Entity\Post;
use PackageApps\Database\Repository\AuthorRepository;
use PackageApps\Database\Repository\PostRepository;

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
        ...packageAppModule('PackageApps\\Database\\'),
        'app/package-app/src/Entity/Author.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\Database\Entity;

            use Marko\Database\Attributes\Column;
            use Marko\Database\Attributes\HasMany;
            use Marko\Database\Attributes\Table;
            use Marko\Database\Entity\Entity;
            use Marko\Database\Entity\EntityCollection;

            #[Table('authors')]
            class Author extends Entity
            {
                #[Column(primaryKey: true, autoIncrement: true)]
                public ?int $id = null;

                #[Column(length: 255)]
                public string $name = '';

                #[HasMany(entityClass: Post::class, foreignKey: 'authorId')]
                public EntityCollection $posts;
            }
            PHP,
        'app/package-app/src/Entity/Post.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\Database\Entity;

            use Marko\Database\Attributes\BelongsTo;
            use Marko\Database\Attributes\Column;
            use Marko\Database\Attributes\Table;
            use Marko\Database\Entity\Entity;

            #[Table('posts')]
            class Post extends Entity
            {
                #[Column(primaryKey: true, autoIncrement: true)]
                public ?int $id = null;

                #[Column]
                public int $authorId = 0;

                #[Column(length: 255)]
                public string $title = '';

                #[BelongsTo(entityClass: Author::class, foreignKey: 'authorId')]
                public ?Author $author = null;
            }
            PHP,
        'app/package-app/src/Repository/AuthorRepository.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\Database\Repository;

            use Marko\Database\Repository\Repository;
            use PackageApps\Database\Entity\Author;

            /**
             * @extends Repository<Author>
             */
            class AuthorRepository extends Repository
            {
                protected const string ENTITY_CLASS = Author::class;
            }
            PHP,
        'app/package-app/src/Repository/PostRepository.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\Database\Repository;

            use Marko\Database\Repository\Repository;
            use PackageApps\Database\Entity\Post;

            /**
             * @extends Repository<Post>
             */
            class PostRepository extends Repository
            {
                protected const string ENTITY_CLASS = Post::class;
            }
            PHP,
        'app/package-app/src/Http/AuthorController.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\Database\Http;

            use Marko\Database\Attributes\BindEntity;
            use Marko\Routing\Attributes\Get;
            use Marko\Routing\Http\Response;
            use PackageApps\Database\Entity\Author;
            use PackageApps\Database\Repository\AuthorRepository;

            class AuthorController
            {
                #[Get('/authors/{author}')]
                public function show(
                    #[BindEntity(AuthorRepository::class)] Author $author,
                ): Response {
                    return Response::html($author->name);
                }
            }
            PHP,
    ],
    use: function (Application $app): void {
        migratePackageApp($app);

        $authors = $app->container->get(AuthorRepository::class);
        $posts = $app->container->get(PostRepository::class);
        $connection = $app->container->get(ConnectionInterface::class);

        $ada = new Author();
        $ada->name = 'Ada';
        $authors->save($ada);

        $grace = new Author();
        $grace->name = 'Grace';
        $authors->save($grace);

        foreach ([[$ada, 'Engines'], [$ada, 'Notes'], [$grace, 'Compilers']] as [$author, $title]) {
            $post = new Post();
            $post->authorId = $author->id;
            $post->title = $title;
            $posts->save($post);
        }

        // Without with(), the relationship is not loaded.
        $plain = $authors->find($ada->id);
        $plainLoaded = new ReflectionProperty(Author::class, 'posts')->isInitialized($plain);

        // With with(), one batch query fills the relationship of every author.
        $loaded = $authors->query()->with('posts')->orderBy('id')->getEntities()->toArray();

        // Rows deleted after the load prove nothing is loaded lazily afterwards.
        $connection->execute('DELETE FROM posts');

        expect($plainLoaded)->toBeFalse()
            ->and($loaded)->toHaveCount(2)
            ->and(array_map(fn (Post $post): string => $post->title, $loaded[0]->posts->toArray()))->toBe(
                ['Engines', 'Notes'],
            )
            ->and(array_map(fn (Post $post): string => $post->title, $loaded[1]->posts->toArray()))->toBe(
                ['Compilers'],
            );

        $connection->execute('INSERT INTO posts (author_id, title) VALUES (?, ?)', [$grace->id, 'Debugging']);
        $post = $posts->query()->with('author')->getEntities()->toArray()[0];

        expect($post->author->name)->toBe('Grace');

        $transaction = $app->container->get(TransactionInterface::class);

        $transaction->transaction(function () use ($authors): void {
            $kept = new Author();
            $kept->name = 'Kept';
            $authors->save($kept);
        });

        $rolledBack = null;

        try {
            $transaction->transaction(function () use ($authors): void {
                $lost = new Author();
                $lost->name = 'Lost';
                $authors->save($lost);

                throw new RuntimeException('abort');
            });
        } catch (RuntimeException $exception) {
            $rolledBack = $exception->getMessage();
        }

        expect($rolledBack)->toBe('abort')
            ->and($authors->findBy(['name' => 'Kept'])->count())->toBe(1)
            ->and($authors->findBy(['name' => 'Lost'])->count())->toBe(0)
            ->and($transaction->inTransaction())->toBeFalse();

        $client = TestClient::forApplication($app);

        $client->get("/authors/$ada->id")->assertOk()->assertSee('Ada');
        $client->get('/authors/9999')->assertStatus(404);
    },
);
