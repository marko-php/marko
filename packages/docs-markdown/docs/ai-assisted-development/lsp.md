---
title: LSP Reference
description: Complete reference for marko/lsp — wired LSP methods, advertised capabilities, per-feature behavior, and editor setup.
---

`marko/lsp` is a Language Server Protocol implementation that gives any LSP-capable editor (or AI agent) Marko-specific code intel: completions, go-to-definition, hover, diagnostics, and code lenses for config keys, templates, translations, and Marko attributes.

Start it with:

```bash
marko lsp:serve
```

The server speaks JSON-RPC over stdio. For Claude Code, the `marko-lsp` plugin (shipped via the `marko` marketplace at `packages/claude-plugins/plugins/marko-lsp/`) registers the server through its `.lsp.json` and a POSIX shim at `bin/marko-lsp` that locates `vendor/bin/marko` and execs `marko lsp:serve`. `marko/devai` writes the marketplace registration into `.claude/settings.json` (`extraKnownMarketplaces.marko` + `enabledPlugins`) and installs the plugin with `claude plugin marketplace add` followed by `claude plugin install marko-lsp@marko --scope project`, failing loudly if it does not show up in `claude plugin list`. Teammates who clone the repo get the plugin at Claude Code's folder-trust prompt; if they skip that prompt, they run the same install command and restart Claude Code.

## Wired LSP methods

| Method | Purpose |
|---|---|
| `initialize` | Lifecycle handshake. Returns capabilities (see below) |
| `initialized` | Lifecycle notification — no response |
| `shutdown` | Graceful shutdown request |
| `textDocument/didOpen` | Track an opened document in the in-memory store |
| `textDocument/didChange` | Update the tracked document |
| `textDocument/didClose` | Drop the document |
| `textDocument/completion` | Symbol completion at a cursor position |
| `textDocument/definition` | Go-to-definition for a quoted string under the cursor |
| `textDocument/hover` | Hover documentation for a quoted string under the cursor |
| `textDocument/diagnostic` | Full-document diagnostics for the active file |
| `textDocument/codeLens` | Observer and plugin counts above each class in a PHP file |

Anything outside this set is unimplemented and will return a JSON-RPC method-not-found error. The server also pushes diagnostics itself: after every `didOpen` and `didChange` it sends a `textDocument/publishDiagnostics` notification.

## Advertised capabilities

The server's `initialize` response declares:

```json
{
  "textDocumentSync": 1,
  "completionProvider": {
    "triggerCharacters": ["\"", "'", ":", ".", "(", "[", "/", "\\"],
    "resolveProvider": false
  },
  "definitionProvider": true,
  "hoverProvider": true,
  "codeLensProvider": { "resolveProvider": false },
  "diagnosticProvider": {
    "interFileDependencies": false,
    "workspaceDiagnostics": false
  }
}
```

`textDocumentSync: 1` means full-document sync (the editor sends the entire document on each change, no incremental ranges).

## Features

Five feature classes route the LSP methods. For `definition` and `hover`, the server tries config keys, templates and translations in that order and returns the first non-null result (first-feature-wins). For `completion` and `diagnostic`, results from several features merge.

### ConfigKeyFeature

Covers every config key declared across installed packages and the project-root `config/` directory (read from the codeindexer's `IndexCache`).

| LSP feature | Behavior |
|---|---|
| Completion | Inside the quotes of a config getter (`->get('`, `->getString('`, `->getInt('`, `->getBool('`, `->getFloat('`, `->getArray('`), suggest known config keys with their type and default |
| Definition | Jump to the source location where the config key was declared |
| Hover | Markdown popup with the key's type, default value, and source location |
| Diagnostic | Flag a config key only when the index proves that it does not exist (see below) |

The typed getters `getString`, `getInt`, `getBool`, `getFloat` and `getArray` are checked on any object. `get` is checked only when the variable or `$this->` property is typed as `ConfigRepositoryInterface` or `ConfigRepository` in the same file. `has` is never flagged.

A key is not flagged when it is:

- not one plain string, such as `"mail.$driver"` or `'mail.' . $driver`
- a whole config file (`getArray('session')`) or a section of it (`getArray('session.cookie')`)
- present under `default` or `scopes` in its file, because the call does not show which scope applies
- in a config file, or a section of one, that the indexer cannot read completely (for example a file that returns `array_merge(...)`, or an array with a spread or a list), or below a value that is computed
- checked with `has()` in the same file

### TemplateFeature

Indexes every Latte and Twig template in `resources/views/` across the enabled modules. Templates of disabled modules are left out. Definition and hover point to the file the renderer picks when several modules supply the same name.

| LSP feature | Behavior |
|---|---|
| Completion | Inside `->render('` or `->renderToString('`, suggest known template names using `module::path/to/template` syntax |
| Definition | Jump to the resolved template file |
| Hover | Markdown popup with the resolved file path |
| Diagnostic | Flag `->render('...')` and `->renderToString('...')` template names that resolve to nothing |

Names resolve the way the renderer resolves them: `web::page`, the full `app/web::page`, and `admin-panel::page` for a module that declares `extra.marko.templates_for`.

### TranslationFeature

Reads translation keys from the `lang/` folder of every enabled module and of the project. A module's key is offered in two forms: `group.key` and `module::group.key`, where `module` is the module's short name (`blog` for `app/blog`). For `group.key` the project's file wins over a module's, the way `marko/translation-file` merges them.

| LSP feature | Behavior |
|---|---|
| Completion | Inside the quotes of a translator call (`->get('`, `->choice('`), suggest known translation keys from the `en` locale, each in its plain and its namespaced form |
| Definition | Jump to the translation file whose value is used. This is the `en` file when it has the key, else the first other locale that does |
| Hover | Markdown popup listing every locale that defines the key, with its file and line |
| Diagnostic | Flag references to translation keys that don't exist in the `en` locale. `choice` is checked on any object. `get` is checked only on a variable or `$this->` property typed as `TranslatorInterface` or `Translator` in the same file. Only plain string keys are checked. A key with a namespace that no module has is not reported, because `addNamespace()` may register it at runtime |

### AttributeFeature

Targets a few of Marko's PHP attributes.

| LSP feature | Behavior |
|---|---|
| Completion | Suggest middleware classes inside `#[Middleware(...)]`, already observed event classes inside `#[Observer(event: ...)]`, already targeted classes inside `#[Plugin(target: ...)]`, and route paths inside the quotes of the route attributes |
| Diagnostic | Flag a `#[Command(name: ...)]` whose name is not lowercase `name` or `group:command` |

`#[Middleware(...)]` offers every class of the indexed modules that implements `MiddlewareInterface`, directly or through a parent class. Abstract classes are left out. A class is offered even when no route uses it yet. It works for a positional argument, a named one, inside an array, over several lines, and in a group. `#[Observer]` and `#[Plugin]` also complete a positional argument.

A class is inserted as `AuthMiddleware::class`, and the `use` line is added when the file needs it. If the short name already means something else in the file, the full name is inserted, such as `\App\Http\AuthMiddleware::class`. Inside quotes the full class name is inserted as a string.

The route attributes `Get`, `Post`, `Put`, `Patch`, `Delete`, `Head` and `Options` complete the path inside the quotes, one segment at a time, from the paths of the route attributes that exist. A `#[RoutePrefix]` is not part of those paths.

Nothing is offered in comments, in other strings or in other attributes. `#[WithoutMiddleware]` and the `middleware:` argument of the route attributes have no completion.

### CodeLensFeature

Adds two counts above every class declaration.

| LSP feature | Behavior |
|---|---|
| Code lens | Show "N observers listen" (observers of this class as an event) and "N plugins intercept" (plugins targeting this class). The lenses carry the commands `marko.showObservers` and `marko.showPlugins` with the class name; clicking one does something only if your editor defines those commands |

## How the LSP reads the index

Every feature reads from the `IndexCache` provided by `marko/codeindexer`. The cache loads lazily on first access and rebuilds automatically when source files change. No editor restart is needed when you add new config keys, templates, translations, or plugin/observer classes — the next LSP query rebuilds and returns fresh data.

## Memory limit

The server runs with PHP's own `memory_limit`, 128M by default. That is enough for most projects: the index of a real app with 79 modules needs about 10 MB. What counts is the largest single PHP file in a Marko module, because parsing a file takes roughly 270 times its size. A generated file of half a megabyte or more can exceed 128M.

When the server runs out of memory, it stops and writes a message to stderr that names the limit.

With the Claude Code plugin, set `MARKO_LSP_MEMORY_LIMIT` in the environment Claude Code starts in, or in `.claude/settings.json`. Then restart Claude Code:

```json title=".claude/settings.json"
{
    "env": {
        "MARKO_LSP_MEMORY_LIMIT": "512M"
    }
}
```

The value is a PHP memory size: bytes, or a whole number with `K`, `M` or `G`. `-1` means no limit. The launcher refuses anything else, such as `512MB`. Without the variable, PHP's own setting applies.

In an editor config, pass the limit to PHP instead: `php -d memory_limit=512M vendor/bin/marko lsp:serve`.

## Editor setup

`marko/devai` sets up the language server for Claude Code through the `marko-lsp` plugin; it does not register it with the other agents. For any other editor, point your LSP client at `marko lsp:serve` over stdio.

**Neovim (with `nvim-lspconfig`)**:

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

**VS Code**: any generic LSP client extension pointed at `marko lsp:serve`.

## Verification

Send an `initialize` request over stdio to confirm capabilities. LSP messages need a `Content-Length` header with the length of the JSON body:

```bash
printf 'Content-Length: 58\r\n\r\n{"jsonrpc":"2.0","method":"initialize","params":{},"id":1}' | marko lsp:serve
```

You should see a JSON response with the capabilities object listed above.

## Package READMEs

- [`marko/lsp`](https://github.com/marko-php/marko/tree/develop/packages/lsp)
- [`marko/codeindexer`](https://github.com/marko-php/marko/tree/develop/packages/codeindexer) — provides the index every LSP feature reads from
