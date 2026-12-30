---
title: marko/mcp
description: MCP server exposing Marko codebase introspection to AI coding agents.
---

Model Context Protocol (MCP) server that exposes Marko codebase introspection to AI coding agents (Claude Code, Cursor, Codex, and any MCP client). It speaks JSON-RPC over stdio (`marko mcp:serve`) and answers structured questions about the project — modules, routes, observers, plugins, config, templates — so an agent can reason about a Marko app without grepping.

Like [`marko/lsp`](/docs/packages/lsp/), it builds on [`marko/codeindexer`](/docs/packages/codeindexer/): tools read the cached symbol index rather than re-parsing. (Installing `marko/mcp` pulls codeindexer in automatically.)

## Installation

```bash
composer require marko/mcp
```

## Usage

```bash
marko mcp:serve
```

Register it with your agent, e.g. for Claude Code:

```bash
claude mcp add marko-mcp -- marko mcp:serve
```

`mcp:serve` refuses to start when the app environment is production, and an unset `APP_ENV`/`MARKO_ENV` counts as production. Set `APP_ENV=local` (or `development`) on development machines. To serve a production environment on purpose, set `MCP_ALLOW_PRODUCTION=true`.

## Tools

Always available (14 total):

Index-backed tools (10):

| Tool | Purpose |
|------|---------|
| `list_modules`, `list_commands`, `list_routes` | Enumerate the module graph |
| `find_event_observers` | Observers listening to an event |
| `find_plugins_targeting` | Plugins intercepting a class, listed by class name (`marko plugin:list` shows the run order) |
| `resolve_preference` | Find the `#[Preference]` that replaces a class (`module.php` bindings are not looked up) |
| `resolve_template` | Resolve a `module::template` to an absolute path, preferring the file of the engine the app renders |
| `get_config_schema`, `check_config_key` | Inspect config keys |
| `validate_module` | Validate a module's structure |

Runtime tools (4):

| Tool | Notes |
|------|-------|
| `app_info` | PHP version, available PDO drivers, the Marko version, and installed `marko/*` package versions |
| `upgrade_guide` | The official [upgrade notes](/docs/ai-assisted-development/mcp/#upgrade_guide) between two versions. Reads the released versions from Packagist and the notes from GitHub |
| `read_log_entries` | Returns the last `count` lines (default 50, clamped to 1–500) of the most recent log in `storage/logs`. The file is read backwards from the end, so a large log is never loaded into memory |
| `run_console_command` | Runs an allowlisted `marko` CLI command and captures output (see below) |

Conditional tools (registered only when their dependency is present):

| Tool | Requires | Notes |
|------|----------|-------|
| `query_database` | a `marko/database` driver | Read-only unless the server config enables writes (see below); registered only when a DB connection is available |
| `search_docs` | a docs driver (`marko/docs-fts`) | Registered only when a `DocsSearchInterface` is bound. The `limit` argument is an integer from 1 to 50 (the schema declares `minimum` and `maximum`) and defaults to 10 when omitted; a non-integer or out-of-range limit returns an error result without searching |

> There is intentionally **no `last_error` tool** and no global error-capture plugin. Read the most recent errors with `read_log_entries`, with no production-time side effects.

## `run_console_command` Safety

An agent can be steered by content it reads, and it controls the command name and every argument, including `--force`. So the server operator, not the agent, decides what `run_console_command` may run:

1. **Allowlist.** Only commands named in `mcp.console.allowed_commands` run (an alias of an allowed command also runs). Every other command is refused before it is dispatched. The default list is read-only: `list`, `module:list`, `plugin:list`, `route:list`, `db:status`, `db:diff`, `cache:status`, `page-cache:status`, `queue:status` and `queue:failed`.
2. **Destructive commands.** A command marked `#[Command(destructive: true)]` is refused even when it is allowlisted, unless `mcp.console.allow_destructive` is `true` (`MCP_ALLOW_DESTRUCTIVE=true`). Passing `--force` cannot enable it. Every shipped command that changes or deletes stored state carries the marker: `db:migrate`, `db:reset`, `db:rollback`, `db:rebuild`, `db:seed`, `cache:clear`, `page-cache:clear`, `page-cache:purge`, `view:clear`, `queue:clear`, `log:clear`, `session:gc`, `auth:clear-tokens`, `auth:clear-reset-tokens`, `discovery:clear`, `indexer:rebuild`, `admin-auth:permissions:sync` and `devai:install`. The tool reads the marker from the command's definition; it does not guess from option names, so a destructive command without a `--force` flag (such as `cache:clear`) is refused too. Mark your own state-changing commands the same way (see [marko/cli](/docs/packages/cli/#destructive-commands)).

To allow more commands, override the list in your app's `config/mcp.php`:

```php title="config/mcp.php"
<?php

declare(strict_types=1);

return [
    'console' => [
        'allowed_commands' => ['list', 'module:list', 'route:list', 'db:status', 'cache:clear'],
        'allow_destructive' => true,
    ],
];
```

`cache:clear` is destructive, so it needs both settings: the allowlist entry and `allow_destructive`. Turning on `allow_destructive` enables only the destructive commands that are also in the allowlist.

## `query_database` Safety

An agent can be steered by content it reads (database rows, log lines, repository files), so `query_database` does not trust the agent to stay read-only. Every read passes two guards:

1. **SQL check.** The statement must be a single `SELECT`, `WITH`, `SHOW`, `EXPLAIN` or `DESCRIBE` statement. Comments (`--`, `#`, `/* */`) and string literals are stripped first, and the statement is checked under the lexical rules of MySQL, PostgreSQL and SQLite, so a quote or comment that one database reads differently cannot hide a second statement. The tool rejects:
    - any `;` outside a string literal, except one trailing `;`
    - `INSERT`, `UPDATE`, `DELETE`, `MERGE` and `INTO` anywhere in the statement, which covers data-modifying CTEs (`WITH d AS (DELETE ...) SELECT ...`), `EXPLAIN ANALYZE DELETE ...` and `SELECT ... INTO OUTFILE`
    - functions with side effects, such as `dblink_exec()`, `pg_read_file()`, `setval()` and `load_file()`. The list also covers advisory locks and try-locks (`pg_advisory_*`), `pg_ls_*`, `pg_read_*`, `pg_file_*`, `pg_create_*`, large-object `lo_*` functions, `pg_sleep`, MySQL `sleep()` and `benchmark()`, `query_to_xml*`, `xpath_table`, `ts_stat`, `ts_rewrite` and `crosstab*`
    - a forbidden function call (a name followed by `(`) found inside a string literal or comment, because a function such as `query_to_xml()` can run its string argument as SQL
    - MySQL and MariaDB executable comments (`/*! ... */`, `/*M! ... */`), whose content runs as SQL
    - nested block comments (`/* /* */ */`), which PostgreSQL and MySQL read differently
    - `U&'...'` and `U&"..."` Unicode-escape strings and identifiers, which can spell a forbidden name the check cannot see
    - unterminated strings, identifiers or comments
    - a statement the regular expression engine fails on, which is rejected rather than allowed

    PostgreSQL `--` comments end at a carriage return or a line feed, and dollar-quote tags that contain non-ASCII letters (`$日$ ... $日$`) are recognised. Each rejection returns its own message saying why, such as `SQL statement not permitted: the function sleep() is called inside a string literal or comment ...`.
2. **Read-only transaction.** The statement runs inside a read-only transaction that is always rolled back: `START TRANSACTION READ ONLY` on MySQL and MariaDB, `BEGIN READ ONLY` on PostgreSQL, and `PRAGMA query_only = ON` plus a transaction on SQLite. The database refuses any write the SQL check missed. On any other driver the tool refuses to run the query.

The SQL check is defence in depth, not the durable protection. It is deliberately strict and conservative across dialects, so a few harmless reads are rejected too: a PostgreSQL dollar-quoted string that contains a `;`, or a plain string such as `'sleep (8h)'`, which looks like a call to `sleep()`. The error message says why the statement was refused. Rewrite the query, for example with a plain string literal or different wording. The durable protection is a least-privilege, read-only database user for the MCP connection (see below).

### Enabling writes

Writes are off by default. The `allowWrite` and `confirm` tool arguments come from the agent, so on their own they cannot enable writes. To let the agent run writes, set the server-side flag:

```bash
MCP_ALLOW_WRITES=true
```

or set it in your app's `config/mcp.php`:

```php title="config/mcp.php"
<?php

declare(strict_types=1);

return [
    'database' => [
        'allow_writes' => true,
    ],
];
```

With writes enabled, the tool advertises the `allowWrite` and `confirm` arguments. A call with both set to `true` runs the statement outside the read-only transaction, with no SQL check, and prefixes the result with `WARNING: WRITE OPERATION executed.` Calls without `allowWrite` still go through both read guards.

For the strongest guarantee, run `query_database` on a least-privilege database user, whether or not writes are enabled. See [A read-only database user](#a-read-only-database-user).

### A read-only database user

The SQL check is defence in depth, and the read-only transaction blocks writes but not reads, so a privileged user can still read anything the connection can see. The durable protection is a database user that can only read what the agent needs. Set `mcp.database.connection` and `query_database` runs on that user instead of the app's main connection:

```php title="config/mcp.php"
<?php

declare(strict_types=1);

use Marko\Config\Env;

return [
    'database' => [
        'connection' => [
            'driver' => 'pgsql',
            'host' => Env::string('DB_HOST', '127.0.0.1'),
            'port' => Env::int('DB_PORT', 5432),
            'database' => Env::string('DB_DATABASE', 'app'),
            'username' => Env::string('MCP_DB_USERNAME', 'mcp_readonly'),
            'password' => Env::string('MCP_DB_PASSWORD', ''),
        ],
    ],
];
```

The setting takes the same keys as `config/database.php`, and nothing is inherited from it except `timezone`. A few rules apply:

- Unset (`null`, the default), `query_database` uses the app's main connection.
- `driver` must be the driver you have installed: `pgsql`, `mysql` or `sqlite`. MariaDB uses `mysql`. Name the installed driver, not `readwrite`. Settings with `'driver' => 'readwrite'` and a `connections.write` block use that write node, as a single connection without replicas. Without a valid `connections.write`, the setting is rejected.
- A setting that is not valid stops `mcp:serve` with an error naming `mcp.database.connection`. The tool is never dropped silently, and the server never falls back to the app connection. Error messages never contain the password.
- Enabled writes run on this connection too, so a read-only user makes the database refuse them.
- SQLite has no users, so a dedicated SQLite connection does not add protection.

#### PostgreSQL

Run as a user that can create roles:

```sql
CREATE ROLE mcp_readonly LOGIN PASSWORD 'choose-a-strong-password';
GRANT CONNECT ON DATABASE app TO mcp_readonly;
GRANT USAGE ON SCHEMA public TO mcp_readonly;
GRANT SELECT ON ALL TABLES IN SCHEMA public TO mcp_readonly;

-- Tables created by later migrations, run by the user that owns them
ALTER DEFAULT PRIVILEGES FOR ROLE migration_user IN SCHEMA public GRANT SELECT ON TABLES TO mcp_readonly;

-- Optional: make every transaction of this role read-only
ALTER ROLE mcp_readonly SET default_transaction_read_only = on;
```

PostgreSQL 14 and older grant `CREATE` on schema `public` to every role, so a "read-only" user could still create tables and functions. On those versions also run `REVOKE CREATE ON SCHEMA public FROM PUBLIC;`. PostgreSQL 15 and newer already do this by default.

#### MySQL and MariaDB

```sql
CREATE USER 'mcp_readonly'@'%' IDENTIFIED BY 'choose-a-strong-password';
GRANT SELECT, SHOW VIEW ON app.* TO 'mcp_readonly'@'%';
```

A grant on `app.*` also covers tables created later. Replace `'%'` with the host the MCP server connects from to narrow who can use the account.

#### Keep secrets out of reach

Grant only the tables the agent needs, with table-level or column-level grants (`GRANT SELECT (id, name) ON users TO ...`), so password hashes and tokens stay unreadable.

## Configuration

| Key | Env | Default | Purpose |
|-----|-----|---------|---------|
| `mcp.allow_production` | `MCP_ALLOW_PRODUCTION` | `false` | Let `mcp:serve` start when the app environment is production |
| `mcp.console.allowed_commands` | — | read-only commands (see above) | Commands `run_console_command` may run, by name or alias |
| `mcp.console.allow_destructive` | `MCP_ALLOW_DESTRUCTIVE` | `false` | Let `run_console_command` run allowlisted commands marked `#[Command(destructive: true)]` |
| `mcp.database.allow_writes` | `MCP_ALLOW_WRITES` | `false` | Let `query_database` run writes when the agent passes `allowWrite` and `confirm` |
| `mcp.database.connection` | — | `null` (the app connection) | Connection settings for a dedicated, least-privilege database user that `query_database` runs on (see [A read-only database user](#a-read-only-database-user)) |

## Related Packages

- [`marko/codeindexer`](/docs/packages/codeindexer/) — the cached index the tools read
- [`marko/lsp`](/docs/packages/lsp/) — the editor-facing peer that reads the same index
- [`marko/docs-fts`](/docs/packages/docs-fts/) — enables `search_docs`
