---
title: Troubleshooting
description: Fix common install failures, MCP/LSP server problems, and agent registration problems for Marko's AI tooling.
---

This page covers the most common issues encountered when setting up `marko/devai`, `marko/mcp`, and `marko/lsp`.

## Installation failures

### "marko command not found" after composer require

The `marko` binary is published to `vendor/bin/`. If you don't already have it on your `PATH` from a global install, add the project's `vendor/bin/` to your shell:

```bash
export PATH="vendor/bin:$PATH"
```

Or invoke the binary by its project-local path: `./vendor/bin/marko ...`.

### devai:install fails with "No AI agents to configure."

The installer detects Claude Code, Codex, Cursor and Gemini CLI by their `claude`, `codex`, `cursor` and `gemini` binaries, Copilot by a `.github/` directory, and Junie by an `.idea/` or `.junie/` directory. If no agents are found, the command exits with code 1 and writes no `.marko/devai.json`. To fix it:

1. Confirm the agent's CLI is on your `PATH`, or the directory exists in the project root.
2. Bypass detection and name the agents with the `--agents` flag (comma-separated). Spaces after the commas are fine when you quote the value:

```bash
marko devai:install --agents=claude-code,codex
```

Supported agent identifiers: `claude-code`, `codex`, `cursor`, `copilot`, `gemini-cli`, `junie`.

### devai:install fails with "Unknown AI agent"

A name in `--agents` is not a supported agent identifier. The command exits with code 1, lists the valid names and writes no `.marko/devai.json`. Fix the spelling and run it again.

`devai:update` fails the same way when the agents list in `.marko/devai.json` is empty or names an unknown agent. Run `marko devai:install --agents=<name,name> --force` to fix the marker.

### A config file cannot be read

`devai:install` and `devai:update` print an error like this and exit with code 1:

```
Cannot read .cursor/mcp.json: it is not valid JSON (Syntax error)
Cannot read .vscode/mcp.json: the file must hold a JSON object, but it holds a list
```

The error names one of these files:

- `.cursor/mcp.json` (Cursor)
- `.vscode/mcp.json` (Copilot)
- `.claude/settings.json` (Claude Code)

devai reads the file as plain JSON. It cannot read a file with comments, trailing commas, or a top-level value that is not a JSON object. It does not guess and it does not replace the file. The file stays as it is, so nothing in it is lost.

The exception is `.cursor/mcp.json` or `.vscode/mcp.json` that is not valid JSON but already has the `marko-mcp` entry outside a comment. devai accepts it: the file stays as it is, a notice says devai did not check the entry, and the command does not fail because of it. Without the entry, it fails as described here. A file that is valid JSON but not an object, a file that may not be read, and `.claude/settings.json` always fail.

The other agents are still installed. The failed agent is only partly installed:

| Agent | Still written | Not done until the file is fixed |
|---|---|---|
| Cursor | Guidelines, skills | The `marko-mcp` entry in `.cursor/mcp.json` |
| Copilot | Guidelines, skills | The `marko-mcp` entry in `.vscode/mcp.json` |
| Claude Code | Guidelines | Marketplace and plugin settings, plugin install, skills |

To fix it, remove the comments and trailing commas, or make the file a JSON object. Then run:

```bash
marko devai:update
```

The marker `.marko/devai.json` still lists the failed agent, so `devai:update` tries it again.

For Cursor and Copilot you can add the entry by hand instead. Use `mcpServers` in `.cursor/mcp.json` and `servers` in `.vscode/mcp.json`. The command is the absolute path to `vendor/bin/marko` in your project:

```json
{
  "mcpServers": {
    "marko-mcp": {
      "type": "stdio",
      "command": "/absolute/path/to/project/vendor/bin/marko",
      "args": ["mcp:serve"]
    }
  }
}
```

With the entry in place, the MCP server works and you can keep your comments. `devai:install` and `devai:update` leave the file as it is and print a notice that they did not check the entry. They do not fail because of it. Because devai does not check the entry, a project that was moved or copied needs its `command` path updated by hand.

Claude Code has no entry to add by hand. Fix `.claude/settings.json` and run `marko devai:update`.

### Permission denied writing agent files

If the installer cannot write `CLAUDE.md` or other files, check directory permissions:

```bash
ls -la . | head -5
```

If running inside a container or mounted volume, ensure the working directory is writable by the PHP process.

## MCP server problems

### Marko MCP, LSP or skills missing even though settings enable them

In Claude Code, the Marko MCP server, LSP and skills come from three plugins: `marko-mcp@marko`, `marko-lsp@marko` and `marko-skills@marko`. `.claude/settings.json` can list them under `enabledPlugins` while they are not actually installed. This happens when the `claude` CLI was not on your `PATH` during `devai:install` (it prints a warning), or when a teammate cloned the repo and skipped or interrupted Claude Code's one-time folder-trust prompt. The only symptom is that the tools are missing: `search_docs` and the other MCP tools don't exist in the session, there are no LSP diagnostics, and `/marko-skills:*` commands are unknown.

Check from the project root:

```bash
claude plugin list
claude mcp list
```

If the three `@marko` plugins are missing from `claude plugin list`, or `plugin:marko-mcp:marko` is missing from `claude mcp list`, install them from the project root. Replace `<version>` with the `ref` under `extraKnownMarketplaces.marko` in `.claude/settings.json`:

```bash
claude plugin marketplace add marko-php/marko@<version> --scope project
claude plugin install marko-skills@marko --scope project
claude plugin install marko-lsp@marko --scope project
claude plugin install marko-mcp@marko --scope project
```

Then restart Claude Code. `claude mcp list` should now show `plugin:marko-mcp:marko` as connected. The MCP entries below assume the server is registered, so start here if it isn't.

### MCP tools not available on the first session after install

On a brand-new project, `mcp:serve` boots the framework for the first time during the agent's session-init handshake. If the discovery cache and code index have not been compiled yet, this cold-boot can exceed the agent's probe timeout and the MCP server appears unavailable.

`devai:install` now pre-warms these caches automatically (runs `marko discovery:cache` and `marko indexer:rebuild`) so the first session starts on the fast path. If you still see missing tools on first launch, run the warm-up manually and restart the agent:

```bash
marko discovery:cache
marko indexer:rebuild
```

Then reload the MCP connection (e.g., `/mcp` in Claude Code) or restart the agent session.

### Agent reports "MCP server failed to start"

1. Confirm `marko mcp:serve` runs without error:

```bash
marko mcp:serve
# Should block waiting for stdin — press Ctrl+C to exit
```

If it prints `Refusing to start the MCP server in the 'production' environment`, set `APP_ENV=local` in the project's `.env`. An unset `APP_ENV` counts as production.

2. Check the agent's MCP configuration file references the correct command. `devai:install` registers the absolute path of the project's own binary, so a project that was moved or copied points at the old location. Run `marko devai:update` to rewrite it. If the file has comments and you added the entry by hand, devai does not rewrite it: update the `command` path yourself.

3. If you registered the server by hand as plain `marko`, ensure the `marko` binary is on the `PATH` the agent uses. Some agents launch their MCP servers in a restricted environment. If `marko` is not on the agent's `PATH`, point the registration at the absolute path of the binary:

```json
{
  "command": "/absolute/path/to/marko",
  "args": ["mcp:serve"]
}
```

### "Tool not found" when calling search_docs

The `search_docs` tool is only registered when a `DocsSearchInterface` binding is present. This requires installing a docs driver package such as `marko/docs-fts`. If no driver is installed, the tool will not appear in the MCP tool list regardless of the index state.

If the tool is listed but reports that the FTS5 index was not found, or returns outdated results after an update, rebuild the docs index. It is separate from the code index:

```bash
marko docs-fts:build
```

For the tools backed by the code index, the running MCP/LSP server re-checks staleness on every read for `app/`, `modules/`, the project-root `config/`, and Composer installs — changes there, including `composer require`, `update`, and `remove`, are visible on the next tool call with no manual rebuild needed. Hand edits to files inside `vendor/` are not tracked; run `marko indexer:rebuild` after making one.

### "Tool not found" when calling query_database

The `query_database` tool is only registered when a `marko/database` driver can be built. Install a driver such as `marko/database-pgsql` and create `config/database.php` before expecting this tool to appear.

### Multiple Claude Code instances disconnect MCP servers

If you run several Claude Code instances at once (multiple terminals or windows) and notice MCP servers — `marko-mcp` included — repeatedly disconnecting and reconnecting, the cause is **not** Marko. Every Claude Code instance shares a single global `~/.claude.json`, and Claude Code rewrites that file constantly (history, tool-usage counters, session state). Concurrent writes to the one file make Claude Code tear down and reconnect its **entire** MCP fleet in lockstep, so all servers flap together (a known Claude Code issue — see [anthropics/claude-code#25768](https://github.com/anthropics/claude-code/issues/25768), [#28829](https://github.com/anthropics/claude-code/issues/28829)). `marko-mcp` is often the one you notice because it boots a PHP process and is the slowest to re-handshake after each bounce.

You cannot make Marko stop this — it is Claude Code behavior — but you can shrink the blast radius so a reload barely matters, and avoid making it worse.

**1. Scope every MCP server to the project that needs it (the important one).**

The worst amplifier is loading MCP servers into *every* project. A server enabled globally is started — and bounced — in all your projects, including ones that can't even use it (where it just shows "✘ Failed to connect"). Keep each server scoped to where it belongs:

- **`marko-mcp` (and `marko-lsp`, `marko-skills`):** these are enabled **per project** by `marko devai:install`, which writes the marketplace registration and `enabledPlugins` into the project's `.claude/settings.json`. Do **not** also enable them in your global `~/.claude/settings.json` — that makes marko-mcp launch (and fail) in every non-Marko project. If an older global enablement is lurking, remove the `marko-*@marko` entries from `~/.claude/settings.json`; each Marko project still loads them from its own committed `.claude/settings.json`.
- **Other project-specific servers** (a database tool, an internal API, an n8n instance, …): add them to a `.mcp.json` at that project's root so they load only there:

  ```json
  {
    "mcpServers": {
      "n8n-mcp": {
        "type": "stdio",
        "command": "npx",
        "args": ["-y", "n8n-mcp"],
        "env": { "N8N_API_URL": "https://n8n.example.com", "N8N_API_KEY": "…" }
      }
    }
  }
  ```

  Reserve **user (global) scope** (`claude mcp add --scope user`) for tools you genuinely want everywhere.

**2. Reduce the write churn / contention.**

- Run fewer concurrent Claude Code instances against the same global config when you can.
- `export CLAUDE_CODE_SKIP_PROMPT_HISTORY=1` cuts how often `~/.claude.json` is rewritten, which lowers the contention that triggers fleet reloads. Zero downside for most workflows.

**Advanced (rarely worth it): full config isolation.** You can give each project its own `~/.claude.json` via the `CLAUDE_CONFIG_DIR` environment variable, which eliminates the contention entirely. **The catch:** Claude Code stores its login in a way tied to the default config directory (the macOS Keychain item is not shared across `CLAUDE_CONFIG_DIR` values), so each isolated config requires its own `/login` — there is no clean way to share one session across them. Because of that re-login friction, prefer scoping (step 1) and churn reduction (step 2); only reach for `CLAUDE_CONFIG_DIR` isolation if fleet reloads are genuinely disrupting you and you accept logging in per project.

## LSP problems

### No completions appearing in the editor

1. Confirm `marko lsp:serve` runs:

```bash
marko lsp:serve
# Should block waiting for stdin — press Ctrl+C
```

2. Check the editor's LSP configuration points to `marko lsp:serve`.

3. In VS Code: open the Output panel, select "Marko Language Server" from the dropdown — connection errors appear here.

4. In PhpStorm: check **Settings > Languages & Frameworks > Language Servers** for connection status.

### The language server stops with an out-of-memory message

The project has a PHP file that is too large for PHP's `memory_limit`, often a generated one. With the Claude Code plugin, set `MARKO_LSP_MEMORY_LIMIT`, for example to `512M`, and restart Claude Code. In an editor config, start the server with `php -d memory_limit=512M vendor/bin/marko lsp:serve`. See [Memory limit](/docs/ai-assisted-development/lsp/#memory-limit).

### Completions appear but are stale or incorrect

The running MCP and LSP servers re-check staleness on every read for `app/`, `modules/`, the project-root `config/`, and Composer installs, so completions self-heal without any manual step, including after `composer require` or `composer update`. If you hand-edited a file inside `vendor/`, or you want to force a clean rebuild for any other reason, run:

```bash
marko indexer:rebuild
```

## Agent registration problems

### CLAUDE.md / AGENTS.md not updated after re-running devai:install

A second `marko devai:install` run is a no-op once `.marko/devai.json` exists — the orchestrator prints "Prior install detected at .marko/devai.json. Use `marko devai:update` to update, or pass --force to re-run." To force a refresh:

```bash
marko devai:install --force
```

This regenerates the Marko section in every agent guidelines file based on the current set of installed packages.

### Guidelines from a newly installed package are not appearing

After adding a new package, run the updater:

```bash
composer require my-vendor/my-package
marko devai:update
```

It reads `resources/ai/guidelines.md` from every installed Marko module each time it runs. A package whose `composer.json` does not set `extra.marko.module` to `true` is skipped.

## Getting more help

- [Verification checklist](/docs/ai-assisted-development/verification-checklist/) — step-by-step smoke test to isolate where the problem is
- [Architecture](/docs/ai-assisted-development/architecture/) — understand how the components connect
- [GitHub Issues](https://github.com/marko-php/marko/issues) — search for known issues or file a new one
