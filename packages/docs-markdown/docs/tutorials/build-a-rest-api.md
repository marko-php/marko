---
title: Build a REST API
description: Create a JSON API with Marko --- routing, validation, and authentication.
---

Build a RESTful API for managing articles, complete with authentication, validation, and proper HTTP responses.

## What You'll Build

- A full CRUD JSON API for articles
- Token-based authentication for protected endpoints
- Request validation with meaningful error responses
- Proper HTTP status codes (200, 201, 204, 400, 401, 403, 404, 422)

## Prerequisites

- PHP 8.6.0+
- Composer 2.x
- PostgreSQL (or MySQL)
- The `marko` command (see [Install the CLI](/docs/getting-started/installation/#install-the-cli))

## Step 1: Create a Minimal Project

```bash
composer create-project marko/skeleton my-api
cd my-api
composer require marko/core marko/routing marko/config marko/env \
    marko/database marko/database-pgsql marko/validation \
    marko/authentication marko/authentication-token
cp .env.example .env
```

For MySQL, install `marko/database-mysql` instead of `marko/database-pgsql`.

Create an empty `my_api` database on your server, then add its connection settings to the end of your `.env`:

```bash title=".env"
DB_HOST=localhost
DB_PORT=5432
DB_DATABASE=my_api
DB_USERNAME=marko
DB_PASSWORD=secret
```

Keep the `APP_ENV=local` line that came from `.env.example`: `marko db:migrate` only generates migrations in a development environment.

Marko reads the connection from `config/database.php`:

```php title="config/database.php"
<?php

declare(strict_types=1);

use Marko\Config\Env;

return [
    'driver' => 'pgsql',
    'host' => Env::string('DB_HOST', 'localhost'),
    'port' => Env::int('DB_PORT', 5432, min: 1, max: 65535),
    'database' => Env::string('DB_DATABASE', 'my_api'),
    'username' => Env::string('DB_USERNAME', 'marko'),
    'password' => Env::string('DB_PASSWORD', ''),
];
```

For MySQL, set `driver` to `mysql` and `DB_PORT` to `3306`.

## Step 2: Define the Entity

Marko reads `#[Table]`, `#[Column]`, and `#[Index]` to auto-generate migrations. `DateTimeImmutable` properties are hydrated from and persisted to the database automatically. `#[Timestamps]` fills `createdAt` when an article is created and `updatedAt` each time it changes.

```php title="app/api/src/Entity/Article.php"
<?php

declare(strict_types=1);

namespace App\Api\Entity;

use DateTimeImmutable;
use Marko\Database\Attributes\Column;
use Marko\Database\Attributes\Index;
use Marko\Database\Attributes\Table;
use Marko\Database\Attributes\Timestamps;
use Marko\Database\Entity\Entity;

#[Table('articles')]
#[Timestamps]
#[Index(['author_id'])]
class Article extends Entity
{
    #[Column(primaryKey: true, autoIncrement: true)]
    public ?int $id = null;

    #[Column(length: 200)]
    public string $title = '';

    #[Column(type: 'TEXT')]
    public string $body = '';

    #[Column]
    public int $authorId = 0;

    #[Column]
    public ?DateTimeImmutable $createdAt = null;

    #[Column]
    public ?DateTimeImmutable $updatedAt = null;
}
```

Generate and run the migration:

```bash
marko db:migrate
```

## Step 3: Create the Repository

Extend the base `Repository` class. It provides `find()`, `findOrFail()`, `findAll()`, `findBy()`, `findOneBy()`, `save()`, and `delete()` with automatic entity hydration, dirty-field tracking on updates, and lifecycle events.

```php title="app/api/src/Repository/ArticleRepository.php"
<?php

declare(strict_types=1);

namespace App\Api\Repository;

use App\Api\Entity\Article;
use Marko\Database\Repository\Repository;
use SortDirection;

class ArticleRepository extends Repository
{
    protected const string ENTITY_CLASS = Article::class;

    /**
     * @return array<Article>
     */
    public function findLatest(): array
    {
        return $this->query()
            ->orderBy('created_at', SortDirection::Descending)
            ->getEntities()
            ->toArray();
    }
}
```

## Step 4: Register the Module

```json title="app/api/composer.json"
{
    "name": "app/api",
    "type": "marko-module",
    "autoload": {
        "psr-4": {
            "App\\Api\\": "src/"
        }
    },
    "extra": {
        "marko": {
            "module": true
        }
    }
}
```

Marko only discovers a module whose `composer.json` sets `extra.marko.module` to `true`. The controller and repository need no `module.php` --- they are autowired from their constructor signatures. You'll add one in Step 6 to bind the authentication interfaces.

## Step 5: Build the Controller

The controller is a stateless service, so it's a `readonly class`. Every write action requires a token, and only the author can change or delete an article. The `User` class is the entity you add in Step 6.

```php title="app/api/src/Controller/ArticleController.php"
<?php

declare(strict_types=1);

namespace App\Api\Controller;

use App\Api\Entity\Article;
use App\Api\Entity\User;
use App\Api\Repository\ArticleRepository;
use JsonException;
use Marko\Authentication\Attributes\CurrentUser;
use Marko\Authentication\Middleware\AuthMiddleware;
use Marko\Database\Attributes\BindEntity;
use Marko\Routing\Attributes\Delete;
use Marko\Routing\Attributes\Get;
use Marko\Routing\Attributes\Middleware;
use Marko\Routing\Attributes\Post;
use Marko\Routing\Attributes\Put;
use Marko\Routing\Exceptions\HttpException;
use Marko\Routing\Exceptions\MalformedJsonException;
use Marko\Routing\Http\Request;
use Marko\Routing\Http\Response;
use Marko\Validation\Contracts\ValidatorInterface;
use Marko\Validation\Exceptions\ValidationException;

readonly class ArticleController
{
    public function __construct(
        private ArticleRepository $articleRepository,
        private ValidatorInterface $validator,
    ) {}

    /**
     * @throws JsonException
     */
    #[Get('/api/articles')]
    public function index(): Response
    {
        return Response::json(data: $this->articleRepository->findLatest());
    }

    /**
     * @throws JsonException
     */
    #[Get('/api/articles/{article}')]
    public function show(
        #[BindEntity(ArticleRepository::class)] Article $article,
    ): Response {
        return Response::json(data: $article);
    }

    /**
     * @throws JsonException|MalformedJsonException|ValidationException
     */
    #[Post('/api/articles')]
    #[Middleware(AuthMiddleware::class)]
    public function store(
        Request $request,
        #[CurrentUser] User $user,
    ): Response {
        $data = $request->input();

        $this->validator->validateOrFail($data, [
            'title' => 'required|string|min:3|max:200',
            'body' => 'required|string',
        ]);

        $article = new Article();
        $article->title = $data['title'];
        $article->body = $data['body'];
        $article->authorId = $user->id;

        $this->articleRepository->save($article);

        return Response::json(data: $article, statusCode: 201);
    }

    /**
     * @throws HttpException|JsonException|MalformedJsonException|ValidationException
     */
    #[Put('/api/articles/{article}')]
    #[Middleware(AuthMiddleware::class)]
    public function update(
        #[BindEntity(ArticleRepository::class)] Article $article,
        Request $request,
        #[CurrentUser] User $user,
    ): Response {
        $this->ensureAuthor($article, $user);

        $data = $request->input();

        $this->validator->validateOrFail($data, [
            'title' => 'sometimes|required|string|min:3|max:200',
            'body' => 'sometimes|required|string',
        ]);

        $article->title = $data['title'] ?? $article->title;
        $article->body = $data['body'] ?? $article->body;

        $this->articleRepository->save($article);

        return Response::json(data: $article);
    }

    /**
     * @throws HttpException
     */
    #[Delete('/api/articles/{article}')]
    #[Middleware(AuthMiddleware::class)]
    public function destroy(
        #[BindEntity(ArticleRepository::class)] Article $article,
        #[CurrentUser] User $user,
    ): Response {
        $this->ensureAuthor($article, $user);

        $this->articleRepository->delete($article);

        return new Response(statusCode: 204);
    }

    /**
     * @throws HttpException
     */
    private function ensureAuthor(
        Article $article,
        User $user,
    ): void {
        if ($article->authorId !== $user->id) {
            throw HttpException::forbidden('Only the author can change this article.');
        }
    }
}
```

The actions contain no error responses of their own, because Marko creates them:

- **Missing article:** `#[BindEntity]` loads the article whose id is in the URL. The route parameter `{article}` and the PHP parameter `$article` share a name. When there is no such article, the answer is a `404` and the action doesn't run. See [Entities from Route Parameters](/docs/packages/database/#entities-from-route-parameters).
- **No valid token:** `AuthMiddleware` answers with a `401`. It is on the three write actions only, so anyone can read articles. To protect every action of a controller, put `#[Middleware(AuthMiddleware::class)]` on the class instead.
- **Wrong user:** `#[CurrentUser]` passes the user the token belongs to. `HttpException::forbidden()` becomes a `403`.
- **Invalid input:** `$request->input()` returns the request's input: the query string and the JSON body, where the body wins. `validateOrFail()` stops the action with a `422` that lists the errors for each field. A body that isn't valid JSON is a `400`.

In `update`, `sometimes` skips a field the client didn't send, so a request can change the title only.

## Step 6: Set Up Token Authentication

`marko/authentication-token` provides the token guard, but your application owns the users and the token storage. Make the `token` guard the default, so `AuthMiddleware` and `#[CurrentUser]` read the `Authorization: Bearer` header:

```php title="config/authentication.php"
<?php

declare(strict_types=1);

return [
    'default' => [
        'guard' => 'token',
    ],
];
```

Add a user entity. The API only uses tokens, so the password and "remember me" methods have nothing to return or store:

```php title="app/api/src/Entity/User.php"
<?php

declare(strict_types=1);

namespace App\Api\Entity;

use DateTimeImmutable;
use Marko\Authentication\AuthenticatableInterface;
use Marko\Database\Attributes\Column;
use Marko\Database\Attributes\Table;
use Marko\Database\Entity\Entity;

#[Table('users')]
class User extends Entity implements AuthenticatableInterface
{
    #[Column(primaryKey: true, autoIncrement: true)]
    public ?int $id = null;

    #[Column(unique: true)]
    public string $email = '';

    public function getAuthIdentifier(): int|string
    {
        return (int) $this->id;
    }

    public function getAuthIdentifierName(): string
    {
        return 'id';
    }

    public function getAuthPassword(): string
    {
        return '';
    }

    public function getRememberToken(): ?string
    {
        return null;
    }

    public function setRememberToken(?string $token): void {}

    public function getRememberTokenExpiresAt(): ?DateTimeImmutable
    {
        return null;
    }

    public function setRememberTokenExpiresAt(?DateTimeImmutable $expiresAt): void {}

    public function getRememberTokenName(): string
    {
        return '';
    }
}
```

```php title="app/api/src/Repository/UserRepository.php"
<?php

declare(strict_types=1);

namespace App\Api\Repository;

use App\Api\Entity\User;
use Marko\Database\Repository\Repository;

class UserRepository extends Repository
{
    protected const string ENTITY_CLASS = User::class;
}
```

The user provider loads the user a token belongs to. Only `retrieveById()` does any work, because a token guard never logs in with credentials:

```php title="app/api/src/Auth/UserProvider.php"
<?php

declare(strict_types=1);

namespace App\Api\Auth;

use App\Api\Entity\User;
use App\Api\Repository\UserRepository;
use DateTimeImmutable;
use Marko\Authentication\AuthenticatableInterface;
use Marko\Authentication\Contracts\UserProviderInterface;
use SensitiveParameter;

readonly class UserProvider implements UserProviderInterface
{
    public function __construct(
        private UserRepository $userRepository,
    ) {}

    public function retrieveById(int|string $identifier): ?AuthenticatableInterface
    {
        /** @var User|null */
        return $this->userRepository->find($identifier);
    }

    public function retrieveByCredentials(
        #[SensitiveParameter] array $credentials,
    ): ?AuthenticatableInterface {
        return null;
    }

    public function validateCredentials(
        AuthenticatableInterface $user,
        #[SensitiveParameter] array $credentials,
    ): bool {
        return false;
    }

    public function rehashPasswordIfNeeded(
        AuthenticatableInterface $user,
        #[SensitiveParameter] array $credentials,
    ): void {}

    public function retrieveByRememberToken(
        int|string $identifier,
        string $token,
    ): ?AuthenticatableInterface {
        return null;
    }

    public function updateRememberToken(
        AuthenticatableInterface $user,
        ?string $token,
        ?DateTimeImmutable $expiresAt,
    ): void {}
}
```

The token repository stores the package's `PersonalAccessToken` entity:

```php title="app/api/src/Repository/TokenRepository.php"
<?php

declare(strict_types=1);

namespace App\Api\Repository;

use Marko\AuthenticationToken\Contracts\TokenRepositoryInterface;
use Marko\AuthenticationToken\Entity\PersonalAccessToken;
use Marko\Database\Repository\Repository;

class TokenRepository extends Repository implements TokenRepositoryInterface
{
    protected const string ENTITY_CLASS = PersonalAccessToken::class;

    public function find(int|string $id): ?PersonalAccessToken
    {
        /** @var PersonalAccessToken|null */
        return parent::find($id);
    }

    public function findByToken(string $tokenHash): ?PersonalAccessToken
    {
        /** @var PersonalAccessToken|null */
        return $this->findOneBy(['tokenHash' => $tokenHash]);
    }

    public function create(PersonalAccessToken $token): PersonalAccessToken
    {
        $this->save($token);

        return $token;
    }

    public function revoke(int $id): void
    {
        $token = $this->find($id);

        if ($token !== null) {
            $this->delete($token);
        }
    }

    public function revokeAllForUser(
        string $type,
        int|string $id,
    ): void {
        $tokens = $this->findBy([
            'tokenableType' => $type,
            'tokenableId' => $id,
        ]);

        foreach ($tokens as $token) {
            $this->delete($token);
        }
    }
}
```

Bind both interfaces:

```php title="app/api/module.php"
<?php

declare(strict_types=1);

use App\Api\Auth\UserProvider;
use App\Api\Repository\TokenRepository;
use Marko\Authentication\Contracts\UserProviderInterface;
use Marko\AuthenticationToken\Contracts\TokenRepositoryInterface;

return [
    'bindings' => [
        UserProviderInterface::class => UserProvider::class,
        TokenRepositoryInterface::class => TokenRepository::class,
    ],
];
```

Finally, add a command that issues a token for an email address, creating the user the first time:

```php title="app/api/src/Command/CreateTokenCommand.php"
<?php

declare(strict_types=1);

namespace App\Api\Command;

use App\Api\Entity\User;
use App\Api\Repository\UserRepository;
use Marko\AuthenticationToken\Service\TokenManager;
use Marko\Core\Attributes\Command;
use Marko\Core\Command\CommandInterface;
use Marko\Core\Command\Input;
use Marko\Core\Command\Output;

#[Command(name: 'api:token', description: 'Create an API token for a user')]
readonly class CreateTokenCommand implements CommandInterface
{
    public function __construct(
        private UserRepository $userRepository,
        private TokenManager $tokenManager,
    ) {}

    public function execute(
        Input $input,
        Output $output,
    ): int {
        $email = $input->getArgument(0);

        if ($email === null) {
            $output->writeLine('Usage: marko api:token <email>');

            return 1;
        }

        /** @var User|null $user */
        $user = $this->userRepository->findOneBy(['email' => $email]);

        if ($user === null) {
            $user = new User();
            $user->email = $email;
            $this->userRepository->save($user);
        }

        $newToken = $this->tokenManager->createToken(
            user: $user,
            name: 'cli',
        );

        $output->writeLine($newToken->plainTextToken);

        return 0;
    }
}
```

Create the `users` table, then issue yourself a token. Only its hash is stored, so copy it now:

```bash
marko db:migrate
marko api:token ada@example.com
```

## Step 7: Start the Server

```bash
marko up
```

## Step 8: Test with cURL

Replace `YOUR_TOKEN` with the token from Step 6. The `Accept: application/json` header asks for JSON errors. Without it, an error can come back as an HTML page:

```bash
# Create (with auth token)
curl -X POST http://localhost:8000/api/articles \
    -H "Accept: application/json" \
    -H "Authorization: Bearer YOUR_TOKEN" \
    -H "Content-Type: application/json" \
    -d '{"title": "My First Article", "body": "Hello from Marko!"}'

# List articles
curl http://localhost:8000/api/articles \
    -H "Accept: application/json"

# Get one article
curl http://localhost:8000/api/articles/1 \
    -H "Accept: application/json"

# Update (author only)
curl -X PUT http://localhost:8000/api/articles/1 \
    -H "Accept: application/json" \
    -H "Authorization: Bearer YOUR_TOKEN" \
    -H "Content-Type: application/json" \
    -d '{"title": "Updated"}'

# Delete (author only)
curl -X DELETE http://localhost:8000/api/articles/1 \
    -H "Accept: application/json" \
    -H "Authorization: Bearer YOUR_TOKEN"
```

The date properties of an article arrive as RFC 3339 strings, in UTC, such as `"createdAt": "2026-12-18T14:30:00+00:00"`. See [Dates in JSON](/docs/packages/routing/#dates-in-json).

Now try some errors. Ask for an article that doesn't exist:

```bash
curl http://localhost:8000/api/articles/999 \
    -H "Accept: application/json"
```

```json
{"message": "Not found."}
```

Send a title that is too short, and no body:

```bash
curl -X POST http://localhost:8000/api/articles \
    -H "Accept: application/json" \
    -H "Authorization: Bearer YOUR_TOKEN" \
    -H "Content-Type: application/json" \
    -d '{"title": "Hi"}'
```

```json
{
    "message": "The given data was invalid.",
    "errors": {
        "title": ["The title field must be at least 3 characters."],
        "body": ["The body field is required."]
    }
}
```

## What You've Learned

- Minimal Marko installation for APIs (no views)
- Entity-driven database schemas with `#[Table]` and `#[Column]` attributes
- Base `Repository` class with automatic entity hydration and lifecycle events
- RESTful controller as a `readonly class` (stateless service)
- Loading an entity from the URL with [`#[BindEntity]`](/docs/packages/database/#entities-from-route-parameters)
- Request validation with [`validateOrFail()`](/docs/packages/validation/#throw-on-failure)
- Token-based authentication with [`AuthMiddleware`](/docs/packages/authentication/) and [`#[CurrentUser]`](/docs/packages/authentication/#the-current-user-in-controllers)
- Ownership enforcement on mutations
- Proper HTTP status codes using [`Response::json()`](/docs/packages/routing/) and [`HttpException`](/docs/packages/routing/#errors-and-http-exceptions)
- Declared `@throws` on every method that propagates a checked exception

## Next Steps

- [Build a Blog](/docs/tutorials/build-a-blog/) --- build a full blog application
- [Create a Custom Module](/docs/tutorials/custom-module/) --- build a reusable Composer package
