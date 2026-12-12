---
title: GitHub Copilot
description: Set up Marko's AI tooling with GitHub Copilot — workspace instructions and MCP tools.
---

[GitHub Copilot](https://github.com/features/copilot) is available in VS Code, JetBrains IDEs, and the terminal via the `gh copilot` extension. `devai:install` configures it with workspace instructions and MCP server registration.

## Prerequisites

- GitHub Copilot subscription active on your GitHub account
- VS Code with the [GitHub Copilot extension](https://marketplace.visualstudio.com/items?itemName=GitHub.copilot), or a JetBrains IDE with the Copilot plugin
- `marko/devai` installed (see [Installation](/docs/ai-assisted-development/installation/))

## What devai:install writes

Running `marko devai:install` with Copilot detected produces the following files:

```
.github/copilot-instructions.md    # Workspace-level guidelines for Copilot Chat
.vscode/mcp.json                   # MCP server registration (marko mcp:serve)
AGENTS.md                          # Shared guidelines file (devai-managed marker block)
.github/skills/<skill-name>/       # Skills shipped by your installed packages
```

Copilot does not implement LSP registration.

### Skills

Skills that your installed packages ship in `resources/ai/skills/` are copied to `.github/skills/`.

devai keeps a record of what it wrote in `.marko/devai.json`. A folder it has no record of is never overwritten or deleted. It prints a notice instead.

### copilot-instructions.md

The `.github/copilot-instructions.md` file is read by Copilot Chat for every workspace session. The installer writes merged Marko guidelines inside a `<!-- BEGIN/END marko:devai -->` marker block, so your own edits outside the markers survive re-runs (see [Editing generated files](/docs/ai-assisted-development/#editing-generated-files)):

- Marko's core coding conventions, with a pointer to the `search_docs` MCP tool
- Package guidelines from every installed Marko module's `resources/ai/guidelines.md`

### MCP registration

The `.vscode/mcp.json` file registers `marko mcp:serve` as an MCP server using the `servers` key (not `mcpServers`). Each entry includes a `type` field for the transport. Copilot Chat's agent mode can call tools like `find_event_observers` and `validate_module` when answering questions about your project.

If `.vscode/mcp.json` has comments or trailing commas but already has the `marko-mcp` entry, devai leaves it as it is, prints a notice that it did not check the entry, and does not fail. Without the entry, or if the file is not a JSON object, devai leaves it as it is, prints the error and exits with code 1. The guidelines and skills are still written, and the other agents are still installed. Fix the file and run `marko devai:update`, or add the entry by hand. See [A config file cannot be read](/docs/ai-assisted-development/troubleshooting/#a-config-file-cannot-be-read).

### AGENTS.md

`devai:install` writes the shared `AGENTS.md` guidelines inside a `<!-- BEGIN/END marko:devai -->` marker block: created if absent, and on later runs only the marked region is refreshed, so content you add outside the markers is preserved. Remove the markers to take full ownership — devai then leaves the file alone. See [Editing generated files](/docs/ai-assisted-development/#editing-generated-files).

## Manual verification

1. Open your project in VS Code with Copilot enabled.
2. Open Copilot Chat and ask: `What Marko MCP tools are available?`
3. In agent mode, ask: `Search Marko docs for "dependency injection"` — `search_docs` should run and return results if a docs driver is installed.
4. Check that `.github/copilot-instructions.md` exists and `.vscode/mcp.json` uses the `servers` key.

## Agent-specific tips

- **Agent mode**: MCP tool calls require Copilot Chat to be in agent mode (`#agent`). Switch to it by clicking the agent icon in the chat panel.
- **`gh copilot`**: The terminal extension does not yet support MCP. Guidelines from `copilot-instructions.md` are not loaded in the terminal context.

## Package READMEs

- [`marko/devai`](https://github.com/marko-php/marko/tree/develop/packages/devai)
- [`marko/mcp`](https://github.com/marko-php/marko/tree/develop/packages/mcp)
