# marko/lsp

Language Server Protocol implementation for Marko — powers editor completions, diagnostics, go-to-definition, and hover for Marko-specific semantics.

## Installation

```bash
composer require marko/lsp
```

## Quick Example

```bash
marko lsp:serve
```

Configure your editor (example for Neovim with `nvim-lspconfig`):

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

## Documentation

Supported `textDocument/*` methods, feature coverage, and editor setup: [marko/lsp](https://marko.build/docs/packages/lsp/)
