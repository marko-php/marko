# marko/authentication-token

Stateless API token authentication --- issue personal access tokens with scoped abilities for mobile apps, SPAs, and third-party integrations.

## Installation

```bash
composer require marko/authentication-token
```

The package ships no token storage: bind your own `TokenRepositoryInterface` implementation in your module's `module.php`.

## Quick Example

```php
use Marko\AuthenticationToken\Service\TokenManager;

$newToken = $tokenManager->createToken(
    user: $user,
    name: 'mobile-app',
    abilities: ['posts:read', 'posts:write'],
); // expires after token_expiration_days (365 by default)

// Plain-text token is ONLY available at creation time
$newToken->plainTextToken;
```

## Documentation

Full usage, API reference, and examples: [marko/authentication-token](https://marko.build/docs/packages/authentication-token/)
