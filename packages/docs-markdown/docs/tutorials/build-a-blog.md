---
title: Build a Blog
description: Step-by-step tutorial --- build a blog with Marko from scratch.
---

This tutorial walks you through building a blog from scratch using Marko's core packages. You'll define entities, routes, templates, and extend behavior with plugins.

## What You'll Build

- A Post entity with database persistence
- A repository with query builder
- Controllers with attribute-based, named routes
- Latte templates for rendering
- A plugin to add reading time to posts

## Prerequisites

- PHP 8.6.0+
- Composer 2.x
- PostgreSQL (or MySQL)
- The `marko` command (see [Install the CLI](/docs/getting-started/installation/#install-the-cli))

## Step 1: Create the Project

```bash
composer create-project marko/skeleton my-blog
cd my-blog
composer require marko/database-pgsql marko/view-latte
cp .env.example .env
```

The skeleton ships without a database or view driver, so this installs the PostgreSQL driver and the Latte view driver. For MySQL, install `marko/database-mysql` instead.

## Step 2: Configure the Database

Create an empty `my_blog` database on your server, then add its connection settings to the end of your `.env`:

```bash title=".env"
DB_HOST=localhost
DB_PORT=5432
DB_DATABASE=my_blog
DB_USERNAME=marko
DB_PASSWORD=secret
```

Keep the `APP_ENV=local` line that came from `.env.example`: `marko db:migrate` only generates migrations in a development environment.

Marko reads the connection from `config/database.php`:

```php title="config/database.php"
<?php

declare(strict_types=1);

use Marko\Config\Env;
use Marko\Config\Range;

return [
    'driver' => 'pgsql',
    'host' => Env::string('DB_HOST', 'localhost'),
    'port' => Env::int('DB_PORT', 5432, Range::between(1, 65535)),
    'database' => Env::string('DB_DATABASE', 'my_blog'),
    'username' => Env::string('DB_USERNAME', 'marko'),
    'password' => Env::string('DB_PASSWORD', ''),
];
```

For MySQL, set `driver` to `mysql` and `DB_PORT` to `3306`.

## Step 3: Define the Post Entity

The blog lives in its own module, `app/blog`. Marko only discovers a module whose `composer.json` sets `extra.marko.module` to `true`:

```json title="app/blog/composer.json"
{
    "name": "app/blog",
    "type": "marko-module",
    "autoload": {
        "psr-4": {
            "App\\Blog\\": "src/"
        }
    },
    "extra": {
        "marko": {
            "module": true
        }
    }
}
```

Create an entity with database attributes. Marko reads `#[Table]`, `#[Column]`, and `#[Index]` to auto-generate migrations --- no SQL by hand.

```php title="app/blog/src/Entity/Post.php"
<?php

declare(strict_types=1);

namespace App\Blog\Entity;

use DateTimeImmutable;
use Marko\Database\Attributes\Column;
use Marko\Database\Attributes\Index;
use Marko\Database\Attributes\Table;
use Marko\Database\Entity\Entity;

#[Table('posts')]
#[Index(['slug'])]
#[Index(['published_at'])]
class Post extends Entity
{
    #[Column(primaryKey: true, autoIncrement: true)]
    public ?int $id = null;

    #[Column(unique: true)]
    public string $slug;

    #[Column]
    public string $title = '';

    #[Column(type: 'TEXT')]
    public string $content = '';

    #[Column]
    public bool $published = false;

    #[Column]
    public ?DateTimeImmutable $publishedAt = null;

    #[Column]
    public ?DateTimeImmutable $createdAt = null;
}
```

Marko reads a `DateTimeImmutable` property from the database and writes it back for you. Times are stored in UTC.

Run the migration:

```bash
marko db:migrate
```

## Step 4: Create a Repository

Extend the base `Repository` class and use the query builder for custom queries:

```php title="app/blog/src/Repository/PostRepository.php"
<?php

declare(strict_types=1);

namespace App\Blog\Repository;

use App\Blog\Entity\Post;
use Marko\Database\Repository\Repository;
use SortDirection;

class PostRepository extends Repository
{
    protected const string ENTITY_CLASS = Post::class;

    /**
     * @return array<Post>
     */
    public function findPublished(): array
    {
        return $this->query()
            ->whereNotNull('published_at')
            ->where('published', '=', true)
            ->orderBy('published_at', SortDirection::Descending)
            ->getEntities()
            ->toArray();
    }
}
```

The base `Repository` gives you `find()`, `findAll()`, `findBy()`, `findOneBy()`, `save()`, and `delete()` out of the box. `findOrFail()` and `findOneByOrFail()` work like `find()` and `findOneBy()`, but a missing row becomes a `404` response instead of `null`.

The `query()` method returns a fluent query builder with automatic entity hydration via `getEntities()`, which returns an `EntityCollection`; `toArray()` turns it into a plain array for the template.

## Step 5: Add Routes and Controllers

A draft must not be visible to a visitor who guesses its slug. First add a class that decides which posts the public page may show. It applies the same two conditions as `findPublished()`:

```php title="app/blog/src/Routing/PublishedPost.php"
<?php

declare(strict_types=1);

namespace App\Blog\Routing;

use App\Blog\Entity\Post;
use Marko\Database\Entity\Entity;
use Marko\Database\Routing\RouteBindingScopeInterface;
use Marko\Routing\Http\Request;

class PublishedPost implements RouteBindingScopeInterface
{
    public function allows(
        Entity $entity,
        Request $request,
    ): bool {
        return $entity instanceof Post
            && $entity->published
            && $entity->publishedAt !== null;
    }
}
```

Then add the controller:

```php title="app/blog/src/Controller/PostController.php"
<?php

declare(strict_types=1);

namespace App\Blog\Controller;

use App\Blog\Entity\Post;
use App\Blog\Repository\PostRepository;
use App\Blog\Routing\PublishedPost;
use Marko\Database\Attributes\BindEntity;
use Marko\Routing\Attributes\Get;
use Marko\Routing\Http\Response;
use Marko\View\ViewInterface;

readonly class PostController
{
    public function __construct(
        private PostRepository $postRepository,
        private ViewInterface $view,
    ) {}

    #[Get('/blog', name: 'blog.index')]
    public function index(): Response
    {
        return $this->view->render('blog::post/index', [
            'posts' => $this->postRepository->findPublished(),
        ]);
    }

    #[Get('/blog/{slug}', name: 'blog.show')]
    public function show(
        #[BindEntity(PostRepository::class, by: 'slug', param: 'slug', scope: PublishedPost::class)] Post $post,
    ): Response {
        return $this->view->render('blog::post/show', [
            'post' => $post,
        ]);
    }
}
```

`#[BindEntity]` loads the post for you. `param` names the route parameter, `by` names the entity property to look it up with, and `scope` names the class that decides whether the visitor may have the post. When no post has that slug, or the post is not published, the visitor gets a `404` page and `show` doesn't run. See [Entities from Route Parameters](/docs/packages/database/#entities-from-route-parameters).

Each route has a `name`. Templates use it to build links, so the path is written in one place only.

## Step 6: Create Templates

```latte title="app/blog/resources/views/post/index.latte"
<main>
    <h1>Blog</h1>
    <ul n:if="$posts">
        {foreach $posts as $post}
            <li>
                <article>
                    <h2><a href={route('blog.show', [slug: $post->slug])}>{$post->title}</a></h2>
                    <time datetime="{$post->publishedAt|date:'Y-m-d'}">{$post->publishedAt|date:'F j, Y'}</time>
                </article>
            </li>
        {/foreach}
    </ul>
    <p n:if="!$posts">No posts yet.</p>
</main>
```

```latte title="app/blog/resources/views/post/show.latte"
<article>
    <h1>{$post->title}</h1>
    <time datetime="{$post->publishedAt|date:'Y-m-d'}">{$post->publishedAt|date:'F j, Y'}</time>
    <div class="content">{$post->content|noescape}</div>
    <a href={route('blog.index')}>All posts</a>
</article>
```

`route()` builds the URL of a named route, and Latte adds the quotes around the attribute. The `date` filter formats the publish date: one format for the `datetime` attribute, one for the reader.

## Step 7: Start the Server

```bash
marko up
```

Visit `http://localhost:8000/blog` to see your blog. It has no posts yet, so add one with your database client:

```sql
INSERT INTO posts (slug, title, content, published, published_at)
VALUES ('hello-marko', 'Hello, Marko', 'My first post.', TRUE, '2026-01-01 09:00:00');
```

Reload the page, then follow the link to `/blog/hello-marko`.

Now add a draft:

```sql
INSERT INTO posts (slug, title, content, published)
VALUES ('my-draft', 'My Draft', 'Not ready yet.', FALSE);
```

It is not in the list, and `/blog/my-draft` is a `404`.

## Step 8: Extend with a Plugin

Add reading time to a post without modifying the repository. First give `Post` a property to hold it. Without a `#[Column]` attribute it is not stored in the database, so there is nothing to migrate:

```php
    public int $readingTimeMinutes = 0;
```

Then set it in a plugin. With `by: 'slug'`, `#[BindEntity]` loads the post with the repository's `findOneByOrFail()` method, so that is the method to hook. An `#[After]` plugin method has the same name as the method it hooks. It receives the result and returns it:

```php title="app/blog/src/Plugin/AddReadingTimePlugin.php"
<?php

declare(strict_types=1);

namespace App\Blog\Plugin;

use App\Blog\Entity\Post;
use App\Blog\Repository\PostRepository;
use Marko\Core\Attributes\After;
use Marko\Core\Attributes\Plugin;

#[Plugin(target: PostRepository::class)]
class AddReadingTimePlugin
{
    #[After]
    public function findOneByOrFail(Post $result): Post
    {
        $wordCount = str_word_count($result->content);
        $result->readingTimeMinutes = max(1, (int) ceil($wordCount / 200));

        return $result;
    }
}
```

Show it in `app/blog/resources/views/post/show.latte`, below the publish date:

```latte
    <p>{$post->readingTimeMinutes} min read</p>
```

Reload the post: it now says "1 min read". The controller and the repository didn't change.

## What You've Learned

- Entity-driven database schema with `#[Table]`, `#[Column]`, and `#[Index]` attributes
- Repositories with built-in CRUD and fluent query builder
- Attribute-based routing with `#[Get]` on controller methods, and links built from [route names](/docs/packages/routing/#named-routes-and-url-generation)
- Loading an entity from the URL with [`#[BindEntity]`](/docs/packages/database/#entities-from-route-parameters), and hiding drafts with a [`scope`](/docs/packages/database/#scope)
- Latte templates for rendering views
- [Plugins](/docs/concepts/plugins/) for modifying existing functionality without editing source

## Next Steps

- [Database guide](/docs/guides/database/) --- deep dive into entities, migrations, and querying
- [Build a REST API](/docs/tutorials/build-a-rest-api/) --- create a JSON API
- [Create a Custom Module](/docs/tutorials/custom-module/) --- build a reusable Composer package
