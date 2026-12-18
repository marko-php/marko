# marko-lsp

Marko-aware language server for Claude Code. It runs `marko lsp:serve` for `.php` files. The server knows Marko: config keys, templates, translation keys, and Marko attributes. It does not know PHP in general.

## What marko-lsp provides in Claude Code

- **Live diagnostics via `textDocument/publishDiagnostics`**: as you open or edit a PHP file, marko-lsp pushes diagnostics to the client immediately. Unknown config keys (`config('not.real.key')`) and unknown translation keys are flagged in real time with `source: marko-lsp`.
- **Navigation tied to Marko semantics**: go-to-definition jumps from config keys, templates and translation keys to where they are defined.
- **Hover** on config keys, templates and translation keys.

Claude Code asks a language server for diagnostics, definitions and hover. It does not ask for completions. The completions of `marko lsp:serve` (config keys, templates, translation keys, middleware, observer and plugin classes, route paths) are for editors that connect to the server. See the [LSP reference](https://marko.build/docs/ai-assisted-development/lsp/).

## Use it with php-lsp@claude-plugins-official

marko-lsp does not replace a PHP language server. For PHP in general (classes, methods, types), Claude Code needs one too: `php-lsp@claude-plugins-official`, which runs `intelephense`.

Keep both installed. Claude Code loads all registered LSP servers at the same time, and each one answers for what it knows. Do not uninstall `php-lsp@claude-plugins-official`.

`marko devai:install` offers to install the `intelephense` npm package (required by `php-lsp@claude-plugins-official`) if it is not already on `PATH`. It asks in a terminal and is skipped without one unless `--yes` is passed. Pass `--skip-lsp-deps` to opt out.

## Installation

Install via the Marko marketplace:

```
/plugin install marko-lsp@marko
```

If the Marko marketplace is not yet registered, add it first:

```
/plugin marketplace add marko-php/marko
```

## Verify installation

```
claude plugin list
```

You should see `marko-lsp` in the output with status `enabled`.

## Memory limit

If the server stops because it ran out of memory, set `MARKO_LSP_MEMORY_LIMIT` (for example `512M`) in the environment Claude Code starts in, and restart Claude Code. Without the variable, PHP's own `memory_limit` applies. See the [LSP reference](https://marko.build/docs/ai-assisted-development/lsp/#memory-limit).

## Requirements

- `marko/devai` installed in your project (`composer require marko/devai`)
- The `vendor/bin/marko` binary must be present, or `marko` must be on your `PATH`
