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
    marko/authentication marko/authentication-token marko/session-file
cp .env.example .env
```

`marko/session-file` is here because `AuthManager` needs a session driver to be installed, even when every request authenticates with a token. For MySQL, install `marko/database-mysql` instead of `marko/database-pgsql`.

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

Marko reads `#[Table]`, `#[Column]`, and `#[Index]` to auto-generate migrations. `DateTimeImmutable` properties are hydrated from and persisted to the database automatically.

```php title="app/api/src/Entity/Article.php"
<?php

declare(strict_types=1);

namespace App\Api\Entity;

use DateTimeImmutable;
use Marko\Database\Attributes\Column;
use Marko\Database\Attributes\Index;
use Marko\Database\Attributes\Table;
use Marko\Database\Entity\Entity;

#[Table('articles')]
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

Extend the base `Repository` class. It provides `find()`, `findAll()`, `findBy()`, `findOneBy()`, `save()`, and `delete()` with automatic entity hydration, dirty-field tracking on updates, and lifecycle events.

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

The controller is a stateless service, so it's a `readonly class`. Every mutation validates input, enforces ownership, and returns proper HTTP status codes.

```php title="app/api/src/Controller/ArticleController.php"
<?php

declare(strict_types=1);

namespace App\Api\Controller;

use App\Api\Entity\Article;
use App\Api\Repository\ArticleRepository;
use DateTimeImmutable;
use JsonException;
use Marko\Authentication\AuthManager;
use Marko\Authentication\Middleware\AuthMiddleware;
use Marko\Routing\Attributes\Delete;
use Marko\Routing\Attributes\Get;
use Marko\Routing\Attributes\Middleware;
use Marko\Routing\Attributes\Post;
use Marko\Routing\Attributes\Put;
use Marko\Routing\Http\Request;
use Marko\Routing\Http\Response;
use Marko\Validation\Contracts\ValidatorInterface;

readonly class ArticleController
{
    public function __construct(
        private ArticleRepository $articleRepository,
        private ValidatorInterface $validator,
        private AuthManager $authManager,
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
    #[Get('/api/articles/{id}')]
    public function show(int $id): Response
    {
        $article = $this->articleRepository->find($id);

        if ($article === null) {
            return Response::json(
                data: ['error' => 'Article not found'],
                statusCode: 404,
            );
        }

        return Response::json(data: $article);
    }

    /**
     * @throws JsonException
     */
    #[Post('/api/articles')]
    #[Middleware(AuthMiddleware::class)]
    public function store(Request $request): Response
    {
        $data = $this->decodeBody($request);

        if ($data === null) {
            return Response::json(
                data: ['error' => 'Invalid JSON body'],
                statusCode: 400,
            );
        }

        $errors = $this->validator->validate($data, [
            'title' => ['required', 'string', 'min:3', 'max:200'],
            'body' => ['required', 'string'],
        ]);

        if ($errors->isNotEmpty()) {
            return Response::json(
                data: ['errors' => $errors->all()],
                statusCode: 422,
            );
        }

        $now = new DateTimeImmutable();
        $article = new Article();
        $article->title = $data['title'];
        $article->body = $data['body'];
        $article->authorId = (int) $this->authManager->id();
        $article->createdAt = $now;
        $article->updatedAt = $now;

        $this->articleRepository->save($article);

        return Response::json(data: $article, statusCode: 201);
    }

    /**
     * @throws JsonException
     */
    #[Put('/api/articles/{id}')]
    #[Middleware(AuthMiddleware::class)]
    public function update(
        int $id,
        Request $request,
    ): Response {
        $article = $this->articleRepository->find($id);

        if ($article === null) {
            return Response::json(
                data: ['error' => 'Article not found'],
                statusCode: 404,
            );
        }

        if ($article->authorId !== $this->authManager->id()) {
            return Response::json(
                data: ['error' => 'Forbidden'],
                statusCode: 403,
            );
        }

        $data = $this->decodeBody($request);

        if ($data === null) {
            return Response::json(
                data: ['error' => 'Invalid JSON body'],
                statusCode: 400,
            );
        }

        $errors = $this->validator->validate($data, [
            'title' => ['string', 'min:3', 'max:200'],
            'body' => ['string'],
        ]);

        if ($errors->isNotEmpty()) {
            return Response::json(
                data: ['errors' => $errors->all()],
                statusCode: 422,
            );
        }

        if (isset($data['title'])) {
            $article->title = $data['title'];
        }

        if (isset($data['body'])) {
            $article->body = $data['body'];
        }

        $article->updatedAt = new DateTimeImmutable();

        $this->articleRepository->save($article);

        return Response::json(data: $article);
    }

    /**
     * @throws JsonException
     */
    #[Delete('/api/articles/{id}')]
    #[Middleware(AuthMiddleware::class)]
    public function destroy(int $id): Response
    {
        $article = $this->articleRepository->find($id);

        if ($article === null) {
            return Response::json(
                data: ['error' => 'Article not found'],
                statusCode: 404,
            );
        }

        if ($article->authorId !== $this->authManager->id()) {
            return Response::json(
                data: ['error' => 'Forbidden'],
                statusCode: 403,
            );
        }

        $this->articleRepository->delete($article);

        return new Response(statusCode: 204);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decodeBody(Request $request): ?array
    {
        try {
            $decoded = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        return is_array($decoded) ? $decoded : null;
    }
}
```

## Step 6: Set Up Token Authentication

`marko/authentication-token` provides the token guard, but your application owns the users and the token storage. Make the `token` guard the default, so `AuthMiddleware` and `AuthManager` read the `Authorization: Bearer` header:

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

Replace `YOUR_TOKEN` with the token from Step 6:

```bash
# Create (with auth token)
curl -X POST http://localhost:8000/api/articles \
    -H "Authorization: Bearer YOUR_TOKEN" \
    -H "Content-Type: application/json" \
    -d '{"title": "My First Article", "body": "Hello from Marko!"}'

# List articles
curl http://localhost:8000/api/articles

# Get one article
curl http://localhost:8000/api/articles/1

# Update (owner only)
curl -X PUT http://localhost:8000/api/articles/1 \
    -H "Authorization: Bearer YOUR_TOKEN" \
    -H "Content-Type: application/json" \
    -d '{"title": "Updated"}'

# Delete (owner only)
curl -X DELETE http://localhost:8000/api/articles/1 \
    -H "Authorization: Bearer YOUR_TOKEN"
```

## What You've Learned

- Minimal Marko installation for APIs (no views)
- Entity-driven database schemas with `#[Table]` and `#[Column]` attributes
- Base `Repository` class with automatic entity hydration and lifecycle events
- RESTful controller as a `readonly class` (stateless service)
- Request validation with [`ValidatorInterface`](/docs/packages/validation/)
- Token-based authentication with [`AuthMiddleware`](/docs/packages/authentication/)
- Ownership enforcement on mutations
- Proper HTTP status codes using [`Response::json()`](/docs/packages/routing/)
- Declared `@throws` on every method that propagates a checked exception

## Next Steps

- [Build a Blog](/docs/tutorials/build-a-blog/) --- build a full blog application
- [Create a Custom Module](/docs/tutorials/custom-module/) --- build a reusable Composer package
