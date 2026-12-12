---
title: MCP Tools Reference
description: Complete reference for all tools exposed by marko/mcp — what each tool does, what it returns, and when it is available.
---

`marko/mcp` exposes tools to AI agents via the [Model Context Protocol](https://modelcontextprotocol.io/). Thirteen tools are always registered when the MCP server starts. Two additional tools are registered conditionally depending on which packages are installed.

## Always-registered tools

### IndexCache-backed tools

These ten tools read from the `IndexCache`. The cache is loaded lazily on first access and rebuilt automatically if stale.

| Tool | Description |
|---|---|
| `check_config_key` | Check whether a given dot-notation config key exists in the project index |
| `find_event_observers` | Return all observers registered for a given event class |
| `find_plugins_targeting` | Return all plugins targeting a given class |
| `get_config_schema` | List every indexed config key with its type, default value and source location |
| `list_commands` | List all console commands registered across installed modules |
| `list_modules` | List all installed Marko modules with their paths |
| `list_routes` | List all routes registered across installed modules |
| `resolve_preference` | Return the `#[Preference]` class that replaces a given class or interface. It does not look up `module.php` bindings |
| `resolve_template` | Return the resolved file path for a given template name |
| `validate_module` | Run consistency checks on a module, given its Composer name (e.g. `app/blog`), such as preferences whose class does not exist, and plugins that hook the same method with the same timing (before or after) and sort order, even when the other plugin is in another module. A plugin whose sort order is written as a constant or expression, or whose target cannot be read, is not checked |

### Runtime tools

These three tools are always registered and do not depend on the index.

| Tool | Description |
|---|---|
| `app_info` | Return the PHP version, the available PDO drivers and the versions of all installed Marko packages (reads `composer.json` and `vendor/composer/installed.json`) |
| `read_log_entries` | Return the last `count` lines (default 50, at most 500) of the most recent log file in `storage/logs/` |
| `run_console_command` | Run an allowlisted Marko console command and return its output as a string (see [`run_console_command` Safety](/docs/packages/mcp/#run_console_command-safety)) |

## Conditional tools

### query_database

Registered when a `marko/database` driver (such as `marko/database-pgsql`) is installed and configured. Allows agents to run read-only SQL queries against the application database and receive results as structured data.

Without a database driver, this tool does not appear in the MCP tool list.

To run it on a least-privilege database user instead of the app's main connection, see [A read-only database user](/docs/packages/mcp/#a-read-only-database-user).

### search_docs

Registered when a `DocsSearchInterface` binding is present in the container. That binding comes from a docs search driver — `marko/docs-fts` (SQLite FTS5 full-text search), or any other package that binds `DocsSearchInterface`.

When you run `marko devai:install` in an interactive terminal and no docs driver is installed, it prompts:

```
No docs search driver installed. Install marko/docs-fts to enable search_docs? [Y/n]
```

Answering yes runs `composer require --dev marko/docs-fts` and then builds the index automatically. In non-interactive mode, CI, or when `--no-interaction` is passed, the prompt is skipped — the install never blocks.

To install and build manually:

```bash
composer require --dev marko/docs-fts
marko docs-fts:build
```

`marko devai:install` builds the index for you when a driver is already installed. If no docs driver is installed and the prompt is declined (or skipped), `search_docs` does not appear in the MCP tool list — the install still completes and logs how to add one.

## Fetching the most recent error

There is no dedicated "last error" tool. Agents fetch the most recent log lines with `read_log_entries(count: 50)` and find the error in them; the tool has no level filter. This works against any log driver that implements `LogReaderInterface` (the default `FileLogReader` reads `storage/logs/`), so it keeps working when the log backend changes.

## Package READMEs

- [`marko/mcp`](https://github.com/marko-php/marko/tree/develop/packages/mcp)
