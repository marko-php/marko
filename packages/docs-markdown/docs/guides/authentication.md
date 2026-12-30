---
title: Authentication
description: Guard-based authentication with sessions, tokens, and custom strategies.
---

Marko's authentication system uses a guard-based architecture. Guards handle the "how" of authentication (sessions, tokens, API keys), while user providers handle the "where" (database, LDAP, external API).

## Setup

Install the package with a session driver and a cache driver. The `session` guard keeps the login in the session, and login throttling, which is on by default, counts failed attempts in the cache:

```bash
composer require marko/authentication marko/session-file marko/cache-file
```

Cached values are signed, so the app needs an encryption key. Generate one and write it to `.env` as `ENCRYPTION_KEY`:

```bash
marko encryption:key --write
```

Configure guards in `config/authentication.php`:

```php title="config/authentication.php"
<?php

declare(strict_types=1);

return [
    'default' => [
        'guard' => 'web',
    ],
    'guards' => [
        'web' => [
            'driver' => 'session',
            'provider' => 'users',
        ],
        'api' => [
            'driver' => 'token',
            'provider' => 'users',
        ],
    ],
    'providers' => [
        'users' => [], // no 'class': your UserProviderInterface binding
    ],
];
```

Each guard loads its users through the provider it names. A provider entry without a `class` uses the `UserProviderInterface` your module binds; give an entry a `class` to back a guard with its own provider. Marko ships no default provider, so a guard throws until you bind one. Your user class implements `AuthenticatableInterface`. See [Making Users Authenticatable](/docs/packages/authentication/#making-users-authenticatable) and [User Providers](/docs/packages/authentication/#user-providers).

The `session` driver is built in. The `token` driver comes from [marko/authentication-token](/docs/packages/authentication-token/) (`composer require marko/authentication-token`); until it is installed, resolving the `api` guard throws an error telling you so. Other drivers can be registered with `GuardDriverRegistry`. See [Guard Drivers](/docs/packages/authentication/#guard-drivers).

## Using Authentication

Put `#[CurrentUser]` on an action parameter to receive the logged-in user with the type you declare:

```php title="app/dashboard/src/Controller/DashboardController.php"
<?php

declare(strict_types=1);

namespace App\Dashboard\Controller;

use App\Dashboard\Entity\User;
use Marko\Authentication\Attributes\CurrentUser;
use Marko\Authentication\Middleware\AuthMiddleware;
use Marko\Routing\Attributes\Get;
use Marko\Routing\Attributes\Middleware;
use Marko\Routing\Http\Response;

readonly class DashboardController
{
    #[Get('/dashboard')]
    #[Middleware(AuthMiddleware::class)]
    public function index(
        #[CurrentUser] User $user,
    ): Response {
        return Response::json([
            'message' => "Welcome, $user->name",
        ]);
    }
}
```

A guest on a required parameter is a mistake in the route, not a login failure: the action throws an `AuthException` that tells you to add `AuthMiddleware`. Make the parameter nullable (`?User $user`) to serve guests, and the parameter is `null` for them. See [The Current User in Controllers](/docs/packages/authentication/#the-current-user-in-controllers).

Inject `AuthManager` when the action logs a user in or out, or checks authentication state itself.

## Guards

### Session Guard

For traditional web applications with cookie-based sessions:

```php
// Login
$this->authManager->guard('web')->attempt([
    'email' => $email,
    'password' => $password,
]);

// Check if authenticated
$this->authManager->guard('web')->check(); // bool

// Get the authenticated user
$this->authManager->guard('web')->user(); // AuthenticatableInterface|null

// Logout
$this->authManager->guard('web')->logout();
```

### Token Guard

For APIs using bearer tokens:

```php
// Authenticate from the request's Authorization header
#[Get('/api/me')]
#[Middleware(AuthMiddleware::class)]
public function me(
    #[CurrentUser(guard: 'api')] User $user,
): Response { /* ... */ }
```

The token guard is stateless: `login()`, `logout()` and `attempt()` throw, and you issue or revoke tokens with `TokenManager` instead. `AuthMiddleware` answers an unauthenticated token request with a `401` and `WWW-Authenticate: Bearer`, never a login redirect. A `#[Can]` route on the token guard sends the same `401` and header.

## Middleware

Two of the authentication middleware classes cover most routes:

```php
use Marko\Authentication\Middleware\AuthMiddleware;   // Must be logged in
use Marko\Authentication\Middleware\GuestMiddleware;   // Must NOT be logged in

#[Get('/dashboard')]
#[Middleware(AuthMiddleware::class)]
public function dashboard(): Response { /* ... */ }

#[Get('/login')]
#[Middleware(GuestMiddleware::class)]
public function loginForm(): Response { /* ... */ }
```

## Custom Guard

Create your own authentication strategy by implementing `GuardInterface`, or `StatelessGuardInterface` for a guard that authenticates each request from credentials it carries:

```php title="app/myapp/src/Auth/ApiKeyGuard.php"
<?php

declare(strict_types=1);

namespace App\MyApp\Auth;

use Marko\Authentication\AuthenticatableInterface;
use Marko\Authentication\Contracts\StatelessGuardInterface;
use Marko\Authentication\Contracts\UserProviderInterface;
use Marko\Authentication\Exceptions\AuthException;
use SensitiveParameter;

class ApiKeyGuard implements StatelessGuardInterface
{
    public function __construct(
        public UserProviderInterface $provider {
            set {
                $this->provider = $value;
            }
        },
        private string $name = 'api-key',
    ) {}

    public function check(): bool
    {
        return $this->user() !== null;
    }

    public function guest(): bool
    {
        return !$this->check();
    }

    public function user(): ?AuthenticatableInterface
    {
        // Look up user by API key from request header
    }

    public function id(): int|string|null
    {
        return $this->user()?->getAuthIdentifier();
    }

    public function attempt(
        #[SensitiveParameter] array $credentials,
        bool $remember = false,
    ): bool {
        throw new AuthException(
            message: "Cannot call attempt() on API key guard '$this->name': it is stateless",
            suggestion: 'Issue an API key to the client instead',
        );
    }

    // login(), loginById() and logout() throw the same way

    public function getName(): string
    {
        return $this->name;
    }

    public function getChallenge(): string
    {
        return 'ApiKey';
    }
}
```

Register it as a guard driver from your module's `boot` callback, then point a guard at it in your authentication config (`'partner' => ['driver' => 'api-key']`):

```php title="module.php"
<?php

declare(strict_types=1);

use App\MyApp\Auth\ApiKeyGuard;
use Marko\Authentication\Contracts\GuardInterface;
use Marko\Authentication\Contracts\UserProviderInterface;
use Marko\Authentication\Guard\GuardDriverRegistry;

return [
    'boot' => function (GuardDriverRegistry $guardDriverRegistry): void {
        $guardDriverRegistry->extend(
            'api-key',
            fn (string $name, array $config, UserProviderInterface $provider): GuardInterface => new ApiKeyGuard(
                $provider,
                $name,
            ),
        );
    },
];
```

Every framework `401` for a guest on a stateless guard (from `AuthMiddleware`, `#[Can]` or `AdminAuthMiddleware`) carries its `getChallenge()` value as `WWW-Authenticate`, because all of them throw `UnauthenticatedException::forGuard()`. See [Guard Drivers](/docs/packages/authentication/#guard-drivers).

## Events

The authentication system dispatches events you can observe:

| Event | When |
|---|---|
| `LoginEvent` | Successful login |
| `LogoutEvent` | User logs out |
| `FailedLoginEvent` | Login attempt fails |
| `PasswordResetEvent` | Password is reset |
| `ImpersonationStartedEvent`, `ImpersonationStoppedEvent` | An administrator starts or stops [acting as another user](/docs/packages/authentication/#impersonating-a-user) |

Token guards have no login or logout. [marko/authentication-token](/docs/packages/authentication-token/#events) dispatches token lifecycle events instead (`TokenCreatedEvent`, `TokenRevokedEvent`, `AllTokensRevokedEvent`, `TokenAuthenticationFailedEvent`).

```php title="app/security/src/Observer/LockoutAfterFailures.php"
<?php

declare(strict_types=1);

namespace App\Security\Observer;

use Marko\Authentication\Event\FailedLoginEvent;
use Marko\Core\Attributes\Observer;

#[Observer(event: FailedLoginEvent::class)]
class LockoutAfterFailures
{
    public function handle(FailedLoginEvent $event): void
    {
        // Lock the account after repeated failures...
    }
}
```

## Testing

In an HTTP test, `actingAs()` logs a user in without the login form:

```php title="tests/Feature/DashboardTest.php"
use App\Dashboard\Entity\User;

it('greets the user', function () {
    $user = new User();
    $user->id = 7;
    $user->name = 'Ada';

    $this->http->actingAs($user)
        ->get('/dashboard')
        ->assertOk()
        ->assertSee('Welcome, Ada');
});
```

`User` is the entity of your app that implements `AuthenticatableInterface`. `$this->http` is the `TestClient` from [HTTP Tests](/docs/guides/testing/#http-tests) in the testing guide. For another guard, pass its name: `actingAs($user, 'api')`.

## Next Steps

- [Routing](/docs/guides/routing/) — protect routes with middleware
- [Authorization](/docs/packages/authorization/) — role-based access control
- [Testing](/docs/guides/testing/) — test authentication flows
- [Authentication package reference](/docs/packages/authentication/) — full API details
