# marko-skills

Claude Code plugin providing skills to scaffold Marko modules and plugins, and to upgrade an app.

## Skills

- `create-module` — scaffold a new Marko module
- `create-plugin` — scaffold a new Marko plugin, a class that intercepts methods of another class
- `upgrade-marko` — upgrade an app to a newer Marko version

## Usage

Skills are invoked with the plugin namespace prefix:

```
/marko-skills:create-module
/marko-skills:create-plugin
/marko-skills:upgrade-marko
```

## Install

Install via the marko marketplace:

```
/plugin install marko-skills@marko
```

## Skill content

Each skill's full description lives in `skills/<skill-name>/SKILL.md` once populated by the build process.
