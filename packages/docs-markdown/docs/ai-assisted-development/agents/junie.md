---
title: JetBrains Junie
description: Set up Marko's AI tooling with JetBrains Junie — guidelines and skill distribution inside PhpStorm and IntelliJ.
---

[JetBrains Junie](https://www.jetbrains.com/junie/) is JetBrains' agentic AI assistant built into PhpStorm, IntelliJ IDEA, and other JetBrains IDEs. `devai:install` configures it with a project guidelines file and Marko skills.

## Prerequisites

- PhpStorm 2024.1+ or IntelliJ IDEA 2024.1+ with Junie enabled
- Junie plugin activated in your IDE
- `marko/devai` installed (see [Installation](/docs/ai-assisted-development/installation/))

## What devai:install writes

Running `marko devai:install` with Junie detected produces the following files:

```
.junie/guidelines.md               # Junie-specific guidelines (older format)
.junie/skills/                     # Marko skill files distributed for Junie
AGENTS.md                          # Shared guidelines file (devai-managed marker block)
```

Junie does not implement MCP registration or LSP registration.

### guidelines.md

Junie reads the root `AGENTS.md` first. `.junie/guidelines.md` is the older format, and the installer still writes it. Both files hold the same merged Marko guidelines:

- Marko's core coding conventions
- Package guidelines from every installed Marko module's `resources/ai/guidelines.md`

### Skills

Marko skill bundles are written to `.junie/skills/` so Junie can reference them during agentic tasks.

### Moving from the old junie/ folder

Older devai versions wrote Junie's files to `junie/`, which Junie does not read. devai never touches that folder. If it holds a `guidelines.md` with devai's markers, `devai:install` prints a notice.

1. Run `marko devai:update`.
2. Move any text you added to `junie/guidelines.md` into `.junie/guidelines.md`.
3. Delete `junie/`.

### AGENTS.md

`devai:install` writes the shared `AGENTS.md` guidelines inside a `<!-- BEGIN/END marko:devai -->` marker block: created if absent, and on later runs only the marked region is refreshed, so content you add outside the markers is preserved. Remove the markers to take full ownership — devai then leaves the file alone. See [Editing generated files](/docs/ai-assisted-development/#editing-generated-files).

## Manual verification

1. Open your project in PhpStorm with Junie enabled.
2. Open the Junie panel and ask: `What conventions should I follow for this project?` — Junie should describe the Marko guidelines from `AGENTS.md`.
3. Verify `.junie/guidelines.md` exists in the project root.
4. Verify `.junie/skills/` contains skill files.

## Agent-specific tips

- **Agentic tasks**: Junie excels at longer, multi-step tasks. Keep `AGENTS.md` focused on conventions and put step-by-step skill instructions in `.junie/skills/` so they are only loaded when relevant.

## Package READMEs

- [`marko/devai`](https://github.com/marko-php/marko/tree/develop/packages/devai)
