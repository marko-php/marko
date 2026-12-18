---
title: marko/lsp
description: Language Server Protocol implementation for Marko-aware editor completions, diagnostics, and navigation.
---

Language Server Protocol implementation for Marko — powers editor completions, diagnostics, go-to-definition, hover, and code lenses for Marko-specific semantics. `marko/lsp` runs as a stdio JSON-RPC server (`marko lsp:serve`) that any LSP-capable editor can connect to.

It builds on [`marko/codeindexer`](/docs/packages/codeindexer/): rather than re-parsing the project, the language server reads the cached symbol index, so completions and navigation reflect the same module graph the rest of the tooling sees. (Installing `marko/lsp` pulls in `marko/codeindexer` automatically.)

## Installation

```bash
composer require marko/lsp
```

## Usage

Start the server (editors launch this for you once configured):

```bash
marko lsp:serve
```

Configure your editor to launch it. Example for Neovim with `nvim-lspconfig`:

```lua
require('lspconfig.configs').marko_lsp = {
  default_config = {
    cmd = { 'marko', 'lsp:serve' },
    filetypes = { 'php' },
    root_dir = require('lspconfig.util').root_pattern('composer.json'),
  },
}
require('lspconfig').marko_lsp.setup{}
```

`nvim-lspconfig` has no built-in Marko entry, so the first statement defines one.

If the server runs out of memory, it stops and says so on stderr. See [Memory limit](/docs/ai-assisted-development/lsp/#memory-limit) for how to raise it in Claude Code or in an editor.

## Capabilities

The server advertises the following on `initialize`:

| Capability | What it provides |
|------------|------------------|
| `completionProvider` | Completion for config keys, template names, translation keys, middleware classes in `#[Middleware(...)]`, the classes in `#[Observer(event: ...)]` and `#[Plugin(target: ...)]`, and route paths in `#[Get]`, `#[Post]` and the other route attributes |
| `definitionProvider` | Go-to-definition for config keys, templates, and translations |
| `diagnosticProvider` | Diagnostics for unknown config keys, unresolved templates, missing translations, and badly formatted command names |
| `codeLensProvider` | Counts above each class: how many observers listen for it and how many plugins target it |
| `hoverProvider` | Hover details for config keys, templates, and translation keys |

For templates, go-to-definition, hover, and completion use the file of the engine the app renders.

Feature coverage is implemented by focused feature classes — config keys, templates, translations, attributes, and code lenses — each wired into the protocol dispatch.

## Related Packages

- [`marko/codeindexer`](/docs/packages/codeindexer/) — the cached index the language server reads
- [`marko/mcp`](/docs/packages/mcp/) — the MCP server peer that exposes the same index to AI agents
