---
title: marko/authentication-database
description: Database-backed password reset tokens and per-device remember-me tokens --- reset tokens survive cache flushes, and auth:clear-reset-tokens and auth:clear-tokens delete expired rows.
---

Database-backed password reset tokens and per-device remember-me tokens --- reset tokens survive cache flushes, and `auth:clear-reset-tokens` and `auth:clear-tokens` delete expired rows. The package binds `PasswordResetTokenRepositoryInterface` to `DatabasePasswordResetTokenRepository`, which replaces `CachePasswordResetTokenRepository`, the cache fallback of [`marko/authentication`](/docs/packages/authentication/#password-reset). It keeps one hashed token per user in a `password_reset_tokens` table. It also binds `RememberTokenStorageInterface` to `RememberTokenRepository`, which keeps one remember-me token per device in a `remember_tokens` table.

Implements `PasswordResetTokenRepositoryInterface` and `RememberTokenStorageInterface` from [`marko/authentication`](/docs/packages/authentication/) and requires [`marko/database`](/docs/packages/database/) for the database connection.

## Installation

```bash
composer require marko/authentication-database
```

Requires [`marko/database`](/docs/packages/database/) and one of its drivers, such as [`marko/database-mysql`](/docs/packages/database-mysql/) or [`marko/database-pgsql`](/docs/packages/database-pgsql/).

## Configuration

The package has no config file of its own. It reads two keys of `config/authentication.php`:

| Key | Used for |
|---|---|
| `password_reset.provider` | The `provider` column of every row the repository writes, reads or deletes |
| `password_reset.expire_seconds` | How old a token may be before `auth:clear-reset-tokens` deletes it |

`created_at` is written in the database timezone, `database.timezone` in `config/database.php` (UTC by default), so a stored instant never depends on the PHP timezone of the process that wrote it.

## Usage

Installing the package is all that is required. `PasswordResetBrokerInterface` keeps working unchanged: it now stores and redeems tokens through the table instead of the cache. An app module that binds `PasswordResetTokenRepositoryInterface` itself still overrides both repositories.

### Remember-Me Tokens

Installing the package switches on one remember-me token per device for every session guard, with nothing to configure. Logging in with "remember me" on a second browser does not log the first one out, and logging out deletes only that browser's row. The `guard` column keeps the tokens of each guard apart. See [Per-Device Tokens](/docs/packages/authentication/#per-device-tokens) for how the cookie is checked and rotated.

An app module that binds `RememberTokenStorageInterface` itself still wins. Without a binding, guards keep the single token in the user's own column.

:::note
Run `marko db:migrate` to create the `remember_tokens` table before you deploy the new code. Remember-me logins, returning remembered visitors and password resets use the tables, and fail with a `QueryException` without them. Users remembered through the old column stay signed in: their next visit moves them onto a device row and clears the column. Coming from 0.16? See [Login, Sessions and the Admin Area](/docs/guides/upgrading/0-17/#login-sessions-and-the-admin-area) in the upgrade guide.
:::

Schedule `marko auth:clear-tokens` next to `auth:clear-reset-tokens` to delete rows that expired on devices that never came back. Add `--force` to delete every row, which logs every remembered device out.

### Creating the Tables

The package ships two entities, `PasswordResetToken` and `RememberToken` (both in `Marko\Authentication\Database\Entity`), that own the `password_reset_tokens` and `remember_tokens` table schemas. Create the tables with [`marko db:migrate`](/docs/packages/database/):

```bash
marko db:migrate
```

In development, `db:migrate` generates a migration for the tables in `database/migrations/` and applies it. Commit that migration; `db:migrate` on staging and production applies it.

If your app already has a table named `remember_tokens`, `db:migrate` compares it with the `RememberToken` entity and may generate changes to it. Review the generated migration. An app entity for the same table collides with this one. Rename your table or use this one.

The `password_reset_tokens` table has these columns on MySQL, MariaDB and PostgreSQL:

| Column | Type | Notes |
|---|---|---|
| `id` | Integer | Auto-increment primary key |
| `provider` | `VARCHAR(100)` | The `password_reset.provider` the token was issued for |
| `user_id` | `VARCHAR(255)` | The user's auth identifier as a string, so integer, UUID and email identifiers all fit |
| `token_hash` | `VARCHAR(64)` | SHA-256 hash of the token; the token itself is never stored |
| `created_at` | `DATETIME` | When the token was issued, in the database timezone |

A unique index on `(provider, user_id)` keeps one token per user: issuing a new link replaces the old token through a single upsert (`ON DUPLICATE KEY UPDATE` on MySQL, `ON CONFLICT DO UPDATE` on PostgreSQL), so two reset requests racing for one user still leave one row. An index on `created_at` serves the cleanup.

The table stores no expiry. The broker rejects a token once it is `expire_seconds` old, measured from `created_at`, so changing `expire_seconds` applies to tokens already issued.

The entity only owns the schema: `DatabasePasswordResetTokenRepository` reads and writes the table with its own SQL. Because the table belongs to an entity, `db:diff` reports drift in it and [`TruncateDatabase`](/docs/packages/testing/#truncatedatabase) empties it between tests.

The `remember_tokens` table has one row per remembered device:

| Column | Type | Notes |
|---|---|---|
| `id` | Integer | Auto-increment primary key |
| `guard` | `VARCHAR(100)` | The guard the token was issued on |
| `user_id` | `VARCHAR(100)` | The user's auth identifier as a string |
| `selector` | `VARCHAR(64)` | Unique lookup key, kept in the cookie |
| `validator_hash` | `VARCHAR(64)` | SHA-256 hash of the validator; the validator itself is never stored |
| `expires_at` | `DATETIME` | When the token stops being accepted, in the database timezone; indexed |
| `user_agent` | `VARCHAR(255)` | The browser's `User-Agent`, when sent |
| `created_at` | `DATETIME` | When the row was stored |

### Clearing Expired Tokens

A used token is deleted when it is redeemed, but a token nobody redeems stays in the table after it expires. Run the cleanup command on a schedule:

```bash
marko auth:clear-reset-tokens
```

It deletes every token created more than `expire_seconds` ago, of every provider, and reports how many it removed. Tokens left behind by a provider the app no longer resets passwords for are cleared too.

### Providers

Rows are keyed by provider and user id, so a token issued for user 7 of the `users` provider never matches user 7 of `admins`. If you change `password_reset.provider`, tokens issued under the old provider stop matching anyone and `auth:clear-reset-tokens` removes them once they expire.

### Primary Read Scope

Under [read/write splitting](/docs/packages/database-readwrite/), the session guard must not validate a session against a lagging replica: a password reset ends other sessions by changing the session version and revoking remember-me tokens, and a replica that has not caught up would still accept them. This package provides `DatabasePrimaryReadScope`, which implements `PrimaryReadScopeInterface` over the container's `ConnectionInterface`. `SessionGuard` runs its session, remember-me and pending-challenge reads, the credentials lookup in `attempt()`, the user lookup in `loginById()` and the device-token lookup in `logout()` and `logoutOtherDevices()` inside it, so they reach the primary. Nothing needs configuring: [marko/authentication](/docs/packages/authentication/) picks it up when this package is installed. A `PrimaryReadScopeInterface` bound by your app takes precedence.

When the connection has no replicas, the scope just runs the read.

Only providers that read through the container's `ConnectionInterface` are covered. A user provider that queries another connection, such as a second database or an external service, keeps reading wherever that connection routes, and needs its own `PrimaryReadScopeInterface` binding.

## API Reference

### DatabasePasswordResetTokenRepository

Implements `PasswordResetTokenRepositoryInterface`. Takes a `ConnectionInterface`, a `QueryBuilderFactoryInterface` (for the driver's upsert), the `AuthConfig` and the `DatabaseTimezoneConfig`; all four are autowired.

| Method | Description |
|---|---|
| `store(int\|string $userId, string $tokenHash, DateTimeImmutable $createdAt): void` | Upsert the user's row for the configured provider, replacing any token the user already has. |
| `find(int\|string $userId): ?PasswordResetTokenRecord` | The user's token hash and creation time for the configured provider, or `null`. |
| `consume(int\|string $userId, string $tokenHash): ?PasswordResetTokenRecord` | Delete the user's token only when its hash matches and return the deleted record, or `null`. It reads on the primary connection, so a token can't be redeemed twice through a lagging replica. |
| `delete(int\|string $userId): void` | Delete the user's token for the configured provider. |
| `deleteExpired(DateTimeImmutable $before): int` | Delete every token, of every provider, created before `$before`. Returns the number of deleted rows. |

### DatabasePrimaryReadScope

Implements `PrimaryReadScopeInterface`. Takes the `ConnectionInterface`.

| Method | Description |
|---|---|
| `onPrimary(callable $callback): mixed` | Run the callback with reads routed to the primary when the connection supports it, otherwise run it directly. Returns what the callback returns. |

### PasswordResetToken

The entity that owns the `password_reset_tokens` schema. It is not used to read or write rows. Its `tokenHash` is marked `#[Hidden]`, so it stays out of JSON, as does the one in `PasswordResetTokenRecord`.

### RememberTokenRepository

`Marko\Authentication\Database\Repository\RememberTokenRepository` extends the `marko/database` `Repository` and implements `RememberTokenStorageInterface`. The module binds the interface to it. Methods come from `RememberTokenStorageInterface`; see [RememberTokenStorageInterface](/docs/packages/authentication/#remembertokenstorageinterface).

| Method | Description |
|---|---|
| `store(RememberTokenRecord $token): void` | Insert one row for a device. |
| `findBySelector(string $guard, string $selector): ?RememberTokenRecord` | The device's token, or `null`. |
| `rotateValidator(string $guard, string $selector, string $currentValidatorHash, string $newValidatorHash): bool` | Replace the validator hash only when the current one still matches. Returns `false` when another request rotated it first. |
| `deleteBySelector(string $guard, string $selector): void` | Delete one device's row. |
| `deleteAllForUser(string $guard, int\|string $userId, ?string $exceptSelector = null): int` | Delete the user's rows on the guard, except `$exceptSelector`. Returns the number deleted. |
| `clearExpiredTokens(): int` | Delete rows whose `expires_at` has passed, of every guard. Returns the number deleted. |
| `clearAllTokens(): int` | Delete every row. Returns the number deleted. |

### RememberToken

The entity that owns the `remember_tokens` schema. `toRecord()` returns the row as a `RememberTokenRecord`. The `validatorHash` of the entity and of the record is marked `#[Hidden]`, so it stays out of JSON.

## Related Packages

- [marko/authentication](/docs/packages/authentication/) --- the password reset broker and the cache default this package replaces
- [marko/database](/docs/packages/database/) --- connection, entities and `db:migrate`
- [marko/session-database](/docs/packages/session-database/) --- database-backed sessions
