# marko/authentication-database

Database-backed password reset tokens and per-device remember-me tokens --- reset tokens survive cache flushes, and `auth:clear-reset-tokens` and `auth:clear-tokens` delete expired rows.

## Installation

```bash
composer require marko/authentication-database
```

Requires `marko/database` and one of its drivers. Then run `marko db:migrate` to create the `password_reset_tokens` and `remember_tokens` tables from the entities the package ships.

## Quick Example

```php
use Marko\Authentication\Contracts\PasswordResetBrokerInterface;

public function __construct(
    private readonly PasswordResetBrokerInterface $passwordResetBroker,
) {}

public function forgotPassword(string $email): void
{
    $this->passwordResetBroker->sendResetLink(['email' => $email]);
}
```

This package binds `PasswordResetTokenRepositoryInterface`, which replaces the cache-backed fallback of `marko/authentication`, so the broker stores tokens in the table. Schedule `marko auth:clear-reset-tokens` to delete expired ones. It also binds `RememberTokenStorageInterface`, so every session guard keeps one remember-me token per device in `remember_tokens`. Schedule `marko auth:clear-tokens` to delete expired ones.

## Documentation

Full usage, API reference, and examples: [marko/authentication-database](https://marko.build/docs/packages/authentication-database/)
