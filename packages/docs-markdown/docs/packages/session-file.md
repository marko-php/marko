---
title: marko/session-file
description: File-based session driver — stores session data as files on disk with file locking for concurrent request safety.
---

File-based session driver --- stores session data as files on disk with file locking for concurrent request safety. Sessions are stored as individual files (`sess_{id}`) in a configurable directory. Reads use shared locks and writes use exclusive locks to prevent corruption under concurrent requests. Garbage collection removes files older than the configured session lifetime. No external dependencies required.

Implements `SessionHandlerInterface` from [`marko/session`](/docs/packages/session/).

## Installation

```bash
composer require marko/session-file
```

This automatically installs `marko/session`.

## Configuration

Set the session file directory in your config:

```php title="config/session.php"
<?php

declare(strict_types=1);

return [
    'path' => 'storage/sessions', // Relative to project root, or absolute path
];
```

The `path` directory is created automatically if it does not exist.

A relative `path` resolves against the project root (`ProjectPaths->base`), not the process working directory, so it lands in the same place under the CLI, PHP-FPM, CGI, and Apache `mod_php`. Absolute paths are used as-is.

Session files must never be web-reachable. If the resolved `path` is the project's `public/` directory or anything inside it, `FileSessionHandler` throws `InsecureSessionPathException` instead of starting.

## Usage

Installing `marko/session-file` is all that is required to activate file-based sessions. The package registers `FileSessionHandler` as the `SessionHandlerInterface` implementation, binds `SessionInterface` to `Session` as a singleton, and adds `SessionMiddleware` globally --- no manual configuration is needed.

Use `SessionInterface` as usual --- the file driver handles storage:

```php
use Marko\Session\Contracts\SessionInterface;

public function __construct(
    private readonly SessionInterface $session,
) {}

public function handle(): void
{
    $this->session->start();
    $this->session->set('key', 'value');
    $this->session->save();
}
```

### Garbage Collection

Expired session files are cleaned up by the `session:gc` command:

```bash
marko session:gc
```

## API Reference

### FileSessionHandler

Implements all methods from `SessionHandlerInterface`. See [`marko/session`](/docs/packages/session/) for the full contract. The constructor takes the `SessionConfig`, a PSR-20 clock, `ProjectPaths` and a `SessionIdGenerator` (for `create_sid()`); all four are autowired.

| Method | Description |
|---|---|
| `open(string $path, string $name): bool` | Prepare the storage directory (created with mode `0700` if absent); throws `SessionWriteException` when the directory cannot be created |
| `close(): bool` | Close the session (no-op for file driver) |
| `read(string $id): string\|false` | Read session data using a shared lock (`LOCK_SH`) |
| `write(string $id, string $data): bool` | Write session data using an exclusive lock (`LOCK_EX`); sets file mode `0600`; throws `SessionWriteException` on partial or failed write |
| `update(string $id, string $data): bool` | Rewrite an existing session file under an exclusive lock; returns `false` and creates nothing when the file is gone; throws `SessionWriteException` when an existing file cannot be opened or written |
| `destroy(string $id): bool` | Delete a session file from disk under an exclusive lock |
| `gc(int $max_lifetime): int\|false` | Remove session files older than `$max_lifetime` seconds, returns count of deleted files |
| `create_sid(): string` | Create a new session ID with `SessionIdGenerator`: 32 lowercase hexadecimal characters from a CSPRNG |
| `validateId(string $id): bool` | `true` only when `sess_{id}` exists and was last modified within the configured `lifetime`; unknown and expired IDs get a fresh session |
| `updateTimestamp(string $id, string $data): bool` | Touch an existing session file to the current time without rewriting it; never creates a file; throws `SessionWriteException` when an existing file cannot be opened |

### Exceptions

| Exception | Description |
|---|---|
| `SessionWriteException` | Thrown when the session directory cannot be created, an existing session file cannot be opened for an update or truncated, or the write is incomplete (e.g. disk full, permissions error) |
| `InsecureSessionPathException` | Thrown on construction when the resolved `session.path` is inside the project's `public/` directory |

### Storage Details

- Each session is stored as `sess_{id}` in the configured path.
- The session directory is created with mode `0700` (owner-only access).
- Each session file is created/written with mode `0600` (owner read/write only).
- Reads acquire a shared lock (`LOCK_SH`) so multiple requests can read concurrently.
- Writes acquire an exclusive lock (`LOCK_EX`) with truncate-then-write to prevent corruption. If the truncation or write fails (e.g. disk full or permission error), a `SessionWriteException` is thrown immediately --- no silent partial writes.
- `update()`, `updateTimestamp()`, `destroy()` and `gc()` take the same exclusive lock, and the first two check under it that the file is still there. A session that [another request destroyed](/docs/packages/session/#sessions-destroyed-by-another-request) is therefore never created again. This needs a file system with working `flock()`.
- `read()`, `destroy()` and `gc()` report a failure by their return value and raise no PHP warning. A session file that another request removed first counts as a missing session.
- A session's age is its file's modification time. `write()`, `update()` and `updateTimestamp()` stamp it with the current time from the injected PSR-20 clock, and `validateId()` and garbage collection compare against the same clock.
- Garbage collection compares file modification times against the max lifetime and removes expired files. It checks again under the lock, so a session refreshed meanwhile is kept.
- `validateId()` clears PHP's stat cache for the file first, so a long-running worker (RoadRunner) never sees a stale modification time.
