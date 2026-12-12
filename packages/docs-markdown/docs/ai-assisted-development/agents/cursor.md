---
title: Cursor
description: Set up Marko's AI tooling with Cursor — .cursor/rules/marko.mdc guidelines and MCP tools.
---

[Cursor](https://cursor.sh) is an AI-first code editor built on VS Code. `devai:install` configures it with a `.cursor/rules/marko.mdc` project rules file and MCP server registration.

## Prerequisites

- Cursor installed: [cursor.sh/download](https://cursor.sh/download)
- `marko/devai` installed (see [Installation](/docs/ai-assisted-development/installation/))

## What devai:install writes

Running `marko devai:install` with Cursor detected produces the following files:

```
.cursor/rules/marko.mdc            # Project guidelines and conventions (alwaysApply: true)
.cursor/mcp.json                   # MCP server registration (marko mcp:serve)
AGENTS.md                          # Shared guidelines file (devai-managed marker block)
.agents/skills/<skill-name>/       # Skills shipped by your installed packages
```

Cursor does not implement LSP registration.

### Skills

Skills that your installed packages ship in `resources/ai/skills/` are copied to `.agents/skills/`. Codex uses the same folder, so the two agents share one copy.

Cursor also reads `.claude/skills/` for compatibility. When Claude Code is installed too, Cursor can list a skill twice.

devai keeps a record of what it wrote in `.marko/devai.json`. A folder it has no record of is never overwritten or deleted. It prints a notice instead.

### .cursor/rules/marko.mdc

The `.cursor/rules/marko.mdc` file is written with `alwaysApply: true` frontmatter so it is always included in Cursor's context. The YAML frontmatter stays the first line of the file; the devai-managed guidelines sit below it inside a `<!-- BEGIN/END marko:devai -->` marker block, so you can add your own rules outside the markers without losing them on re-run. It contains merged Marko guidelines:

- Marko's core coding conventions, with a pointer to the `search_docs` MCP tool
- Package guidelines from every installed Marko module's `resources/ai/guidelines.md`

### MCP registration

The `.cursor/mcp.json` file registers `marko mcp:serve` as an MCP server using the `mcpServers` key. Cursor's AI can invoke tools like `find_event_observers` and `validate_module` during chat and Composer sessions. The entry has `"type": "stdio"`, the absolute path to `vendor/bin/marko` as the command, and `["mcp:serve"]` as the args.

If `.cursor/mcp.json` has comments or trailing commas but already has the `marko-mcp` entry, devai leaves it as it is, prints a notice that it did not check the entry, and does not fail. Without the entry, or if the file is not a JSON object, devai leaves it as it is, prints the error and exits with code 1. The guidelines and skills are still written, and the other agents are still installed. Fix the file and run `marko devai:update`, or add the entry by hand. See [A config file cannot be read](/docs/ai-assisted-development/troubleshooting/#a-config-file-cannot-be-read).

### AGENTS.md

`devai:install` writes the shared `AGENTS.md` guidelines inside a `<!-- BEGIN/END marko:devai -->` marker block: created if absent, and on later runs only the marked region is refreshed, so content you add outside the markers is preserved. Remove the markers to take full ownership — devai then leaves the file alone. See [Editing generated files](/docs/ai-assisted-development/#editing-generated-files).

## Manual verification

1. Open your project in Cursor.
2. Open the AI chat panel and ask: `What Marko MCP tools are available?`
3. Ask: `Search Marko docs for "events"` — `search_docs` should return results if a docs driver is installed.
4. Confirm `.cursor/rules/marko.mdc` exists and contains `alwaysApply: true`.
5. Check that `.cursor/mcp.json` references `marko mcp:serve` under `mcpServers`.

## Agent-specific tips

- **Composer sessions**: Use Cursor's Composer for multi-file Marko tasks. The `validate_module` tool lets it verify its own output before presenting it to you.
- **MCP in chat**: Type `@mcp` in the Cursor chat to surface available MCP tools. The Marko tools appear automatically once `.cursor/mcp.json` is in place.

## Package READMEs

- [`marko/devai`](https://github.com/marko-php/marko/tree/develop/packages/devai)
- [`marko/mcp`](https://github.com/marko-php/marko/tree/develop/packages/mcp)
