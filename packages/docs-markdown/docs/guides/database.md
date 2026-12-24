---
title: Database
description: Entity-driven schema, migrations, and querying with the Data Mapper pattern.
---

Marko's database layer uses an entity-driven approach with the Data Mapper pattern. Your PHP entities define the schema — no separate migration files to write by hand.

## Setup

```bash
composer require marko/database marko/database-pgsql
```

Configure your connection in `config/database.php`:

```php title="config/database.php"
<?php

declare(strict_types=1);

use Marko\Config\Env;
use Marko\Config\Range;

return [
    'driver' => 'pgsql',
    'host' => Env::string('DB_HOST', 'localhost'),
    'port' => Env::int('DB_PORT', 5432, Range::between(1, 65535)),
    'database' => Env::string('DB_DATABASE', 'marko'),
    'username' => Env::string('DB_USERNAME', 'marko'),
    'password' => Env::string('DB_PASSWORD', ''),
];
```

## Defining Entities

Entities are plain PHP classes. Marko infers the database schema from PHP types:

```php title="app/blog/src/Entity/Post.php"
<?php

declare(strict_types=1);

namespace App\Blog\Entity;

use DateTimeImmutable;
use Marko\Database\Attributes\Column;
use Marko\Database\Attributes\Table;
use Marko\Database\Entity\Entity;

#[Table('posts')]
class Post extends Entity
{
    #[Column(primaryKey: true, autoIncrement: true)]
    public ?int $id = null;

    #[Column]
    public string $title;

    #[Column(type: 'text')]
    public string $body;

    #[Column]
    public bool $published = false;

    #[Column]
    public ?DateTimeImmutable $createdAt = null;
}
```

### Type Inference

Marko maps PHP types to database columns automatically:

| PHP Type | PostgreSQL | MySQL |
|---|---|---|
| `int` | `INTEGER` | `INT` |
| `string` | `VARCHAR(255)` | `VARCHAR(255)` |
| `bool` | `BOOLEAN` | `TINYINT(1)` |
| `float` | `DECIMAL(10,2)` | `DECIMAL(10,2)` |
| `array` | `JSONB` | `JSON` |
| `DateTimeImmutable` | `TIMESTAMP` | `DATETIME` |
| Int-backed enum | `INTEGER` | `INT` |
| String-backed enum | `VARCHAR(255)` | `VARCHAR(255)` |

Set `type` on the attribute to override the inferred column, such as `#[Column(type: 'text')]` for long text or `#[Column(type: 'double')]` for a floating-point column. A property of any other type needs a `#[Cast]`, and a `type` unless `VARCHAR(255)` fits what the cast stores. With neither, Marko throws an `EntityException`.

## Migrations

Generate and run migrations from your entity definitions:

```bash
# Generate a migration from entity changes and apply it
marko db:migrate

# Roll back the last batch of migrations
marko db:rollback

# Roll back all migrations
marko db:reset

# Reset and re-run all migrations
marko db:rebuild

# Check migration status
marko db:status
```

`db:migrate` generates migrations only when `APP_ENV` is `development`, `dev` or `local`. In every other environment, including an unset `APP_ENV`, it applies the committed files and warns about drift; `db:rollback`, `db:reset`, `db:rebuild` and `db:seed` run freely only in development and testing (`testing`, `test`), need `--force` in any other environment such as `staging`, and are always refused in production. See [Environment Behaviour](/docs/packages/database/#environment-behaviour).

On PostgreSQL, each migration runs in its own transaction, so a failure rolls that migration back; mark one that needs `CREATE INDEX CONCURRENTLY` or similar with `#[WithoutTransaction]`. MySQL and SQLite run migrations without a transaction. See [Migration Transactions](/docs/packages/database/#migration-transactions).

## Querying

### Query Builder

Use `QueryBuilderInterface` for fluent query building:

```php title="app/blog/src/Repository/PostRepository.php"
<?php

declare(strict_types=1);

namespace App\Blog\Repository;

use Marko\Database\Query\QueryBuilderInterface;
use DateTimeImmutable;
use SortDirection;

readonly class PostRepository
{
    public function __construct(
        private QueryBuilderInterface $queryBuilder,
    ) {}

    public function findById(int $id): ?array
    {
        return $this->queryBuilder->table('posts')
            ->where('id', '=', $id)
            ->first();
    }

    public function findPublished(): array
    {
        return $this->queryBuilder->table('posts')
            ->where('published', '=', true)
            ->orderBy('created_at', SortDirection::Descending)
            ->get();
    }

    public function create(
        string $title,
        string $body,
    ): int {
        return $this->queryBuilder->table('posts')->insert([
            'title' => $title,
            'body' => $body,
            'published' => false,
            'created_at' => new DateTimeImmutable(),
        ]);
    }
}
```

A date is stored in the [database timezone](/docs/packages/database/#datetimes-and-timezones) and a backed enum as its backing value, in conditions too. See [Dates and enums](/docs/packages/database/#dates-and-enums-in-queries).

### Repositories

Extend `Repository` for entity-aware queries. `findAll()` and `findBy()` return an `EntityCollection` — an iterable, countable collection with `filter`, `map`, `sortBy`, `groupBy`, `chunk`, and `pluck` methods.

```php title="app/blog/src/Repository/PostRepository.php"
<?php

declare(strict_types=1);

namespace App\Blog\Repository;

use App\Blog\Entity\Post;
use Marko\Database\Entity\EntityCollection;
use Marko\Database\Repository\Repository;
use SortDirection;

class PostRepository extends Repository
{
    protected const string ENTITY_CLASS = Post::class;

    public function findByTitle(string $title): ?Post
    {
        return $this->findOneBy(['title' => $title]);
    }

    public function findPublished(): EntityCollection
    {
        return $this->query()
            ->where('published', '=', true)
            ->orderBy('created_at', SortDirection::Descending)
            ->getEntities();
    }
}
```

`query()` returns a `RepositoryQueryBuilder` pre-scoped to the repository's table. It exposes the full query builder (`where`, `whereIn`, `whereNotNull`, joins, `orderBy`, `limit`, etc.), filters on relationships with `whereHas()` / `whereDoesntHave()`, and terminates with `getEntities()` for an `EntityCollection` or `firstEntity()` for a single hydrated entity. Fall back to `get()` / `first()` only when you want raw arrays (reports, aggregates).

`find()` and `findOneBy()` return `null` when no row matches. When the row must exist, use `findOrFail()` or `findOneByOrFail()`: they throw `EntityNotFoundException`, which is a `404`.

### Narrow Repository Contracts

A service that only reads posts does not have to depend on `save()` and `delete()`. Declare an interface with just the methods the service needs, and let the repository implement it:

```php title="app/blog/src/Repository/PublishedPostsInterface.php"
<?php

declare(strict_types=1);

namespace App\Blog\Repository;

use Marko\Database\Entity\EntityCollection;

interface PublishedPostsInterface
{
    public function findPublished(): EntityCollection;
}
```

Add `implements PublishedPostsInterface` to `PostRepository`, then bind the interface to it:

```php title="app/blog/module.php"
<?php

declare(strict_types=1);

use App\Blog\Repository\PostRepository;
use App\Blog\Repository\PublishedPostsInterface;

return [
    'bindings' => [
        PublishedPostsInterface::class => PostRepository::class,
    ],
];
```

The service injects `PublishedPostsInterface`, and a test double for it has one method to write. The interface does not need to extend `RepositoryInterface`.

When a repository implements several interfaces, plugins on each of them and on the class all run. See [Plugins on a Class and Its Interfaces](/docs/concepts/plugins/#plugins-on-a-class-and-its-interfaces).

### Entities in Controllers

A controller action that shows or changes one record does not need to load it. Put `#[BindEntity]` on the parameter, and the action gets the entity that the route names, or the visitor gets a `404`:

```php title="app/blog/src/Controller/PostController.php"
use App\Blog\Entity\Post;
use App\Blog\Repository\PostRepository;
use Marko\Database\Attributes\BindEntity;
use Marko\Routing\Attributes\Get;
use Marko\Routing\Http\Response;

#[Get('/posts/{post}')]
public function show(
    #[BindEntity(PostRepository::class)] Post $post,
): Response {
    return Response::json(data: ['title' => $post->title]);
}
```

See [Entities from Route Parameters](/docs/packages/database/#entities-from-route-parameters).

### Relationships

Use `with()` to eager-load relationships and avoid N+1 queries. Nested relationships use dot notation:

```php
$posts = $postRepository->with('comments', 'tags')->findAll();
$posts = $postRepository->with('comments.author')->findAll();
```

A collection can go into `Response::json()` as it is, with the relations you loaded. See [Collections in JSON](/docs/packages/database/#collections-in-json). Mark a property such as a password hash with `#[Hidden]` to keep it out of that JSON. See [Hidden Properties](/docs/packages/database/#hidden-properties).

Use `matching()` with `QuerySpecification` objects to compose reusable query logic:

```php
use App\Blog\Query\PublishedSpec;
use App\Blog\Query\RecentSpec;

$posts = $postRepository->matching(
    new PublishedSpec(),
    new RecentSpec(5),
);
```

See the [Database package reference](/docs/packages/database/) for the full Relationships, EntityCollection, and Query Specifications API.

## Writing Rows

To add or change one record, set its properties and save it with the repository:

```php
$post = new Post();
$post->title = 'Hello';
$post->body = 'First post';
$postRepository->save($post);

$post->published = true;
$postRepository->save($post);  // writes only the changed columns

$postRepository->delete($post);
```

To change or delete many rows, use the query builder. `update()` and `delete()` return the number of rows. The conditions decide which rows: without one, every row of the table changes.

```php
// In a repository: $this->query(). With QueryBuilderInterface: $queryBuilder->table('posts')
$this->query()
    ->where('created_at', '<', new DateTimeImmutable('-1 year'))
    ->update(['published' => false]);

$this->query()->where('published', '=', false)->delete();
```

`increment()` adds to a column. For any other value the database should compute, pass `Sql::expr()`:

```php
use Marko\Database\Query\Sql;

$this->query()->where('id', '=', $id)->increment('views');

$this->query()
    ->where('id', '=', $id)
    ->update(['slug' => Sql::expr('LOWER(slug)')]);
```

These need no raw SQL. Unlike `save()`, they dispatch no entity events and do not set a `#[Timestamps]` updated-at.

### Rows Several Processes Change

When two requests or workers may change the same row, do not check the row and then save it: the other one can change it in between. `saveIf()` does both in one step. It saves only if the row still holds the values you expect, and returns whether it did. Here a worker claims a loaded `$job` that must still be `Queued`:

```php
$job->status = JobStatus::Running;

if (!$this->jobRepository->saveIf($job, ['status' => JobStatus::Queued])) {
    return; // another worker took the job
}
```

See [Guarded Updates](/docs/packages/database/#guarded-updates) and [Updating with expressions](/docs/packages/database/#updating-with-expressions).

## Seeders

Populate your database with test or default data. Seeders live in a `src/Seed/` directory of the module and are discovered by their `#[Seeder]` attribute. A `Seed/` directory next to `src/` also works:

```php title="app/blog/src/Seed/PostSeeder.php"
<?php

declare(strict_types=1);

namespace App\Blog\Seed;

use Marko\Database\Query\QueryBuilderInterface;
use Marko\Database\Seed\Seeder;
use Marko\Database\Seed\SeederInterface;
use DateTimeImmutable;

#[Seeder(name: 'posts', order: 10)]
readonly class PostSeeder implements SeederInterface
{
    public function __construct(
        private QueryBuilderInterface $queryBuilder,
    ) {}

    public function run(): void
    {
        $this->queryBuilder->table('posts')->insert([
            'title' => 'Hello World',
            'body' => 'Welcome to Marko.',
            'published' => true,
            'created_at' => new DateTimeImmutable(),
        ]);
    }
}
```

```bash
marko db:seed
```

Data migrations live in a `Data/` directory next to `src/`, or in `src/Data/` of a Marko module. A named class in `src/Data/` is an ordinary class and is skipped. See [Data Migration Location](/docs/packages/database/#data-migration-location) for the full rule. `db:rollback` runs a data migration's `down()`; undoing a whole `db:migrate` that ran data migrations takes `db:rollback --step=2` (see [CLI Commands](/docs/packages/database/#cli-commands)).

## Switching Database Drivers

Thanks to the interface/implementation split, switching from MySQL to PostgreSQL (or vice versa) is a Composer swap. Each driver package automatically binds `ConnectionInterface` to its implementation via its `module.php`:

```bash
# Remove the old driver, install the new one
composer remove marko/database-mysql
composer require marko/database-pgsql
```

That's it — no binding changes needed. The driver package handles the wiring. Update your `config/database.php` connection settings to match the new driver, and your application code stays the same since it depends on `ConnectionInterface`, not a specific driver.

## Next Steps

- [Authentication](/docs/guides/authentication/) — user management and guards
- [Caching](/docs/guides/caching/) — cache query results
- [Testing](/docs/guides/testing/#test-data) — build test data with factories
- [Database package reference](/docs/packages/database/) — full API details
