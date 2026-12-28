# Contributing to Marko

## Workflow

```
git checkout develop && git pull
git checkout -b feature/my-feature
# make changes, commit, push
git push -u origin feature/my-feature
# open PR targeting develop
```

## Branch Naming

Every branch is `feature/{name}`, created from `develop`, whatever the change is: a feature, a bug fix, a refactor or a docs change. Don't use `fix/`, `docs/`, `chore/` or any other prefix. The commit type (below) says what kind of change it is.

## Commit Format

Marko uses [Conventional Commits](https://www.conventionalcommits.org/).

```
<type>[(<scope>)][!]: <description>
```

| Type | Purpose |
|---|---|
| `feat` | New feature |
| `fix` | Bug fix |
| `docs` | Documentation |
| `refactor` | Code restructure, no behavior change |
| `test` | Tests only |
| `ci` | CI/CD configuration |
| `chore` | Build, deps, maintenance |

Append `!` for breaking changes: `feat(auth)!: remove legacy driver`. A `BREAKING CHANGE:` footer line in the body also marks a change as breaking. A "Breaking changes" heading in the PR description does not, so a section that says "None" never adds the label.

## Pull Requests

- **Title must follow commit format** — e.g. `feat(cache): add Redis driver`
- Reference issues with `Closes #N` in the PR body
- All tests must pass: `./vendor/bin/pest --parallel`
- Changes to driver packages or `module.php` wiring should also pass `composer test:integration`, which runs against real Postgres and Redis. CI runs it in the **Integration** job. See "Integration Tests" in `.claude/testing.md` for how to start the services locally.
- Lint must pass: `./vendor/bin/phpcs`

### Auto-Labeling

Labels are applied automatically from the PR title prefix:

| Prefix | Label |
|---|---|
| `fix` | `bug` |
| `feat` | `enhancement` |
| `docs` | `documentation` |
| `refactor` | `refactor` |
| `test` | `testing` |
| `ci` | `ci` |
| `chore` | `maintenance` |
| `type!` | `breaking` (added alongside type label) |
| `BREAKING CHANGE:` footer line in the body | `breaking` |

A PR title that doesn't follow the commit format fails the **Auto Label PR** check, because an unlabeled PR would land in "Other Changes" in the release notes. The `breaking` label is only ever added automatically, never removed, so maintainers can add it by hand.

### The API compatibility check

The **API compatibility** check compares the public and protected API of every package (`packages/*/src`) in your PR with the commit it merges into. It fails when the PR removes or renames a class or member, changes a method signature (a new parameter counts, even an optional one), adds a method to an interface, or otherwise changes something that code built on Marko depends on. The output names each symbol and what changed.

When it fails, either change the code so nothing breaks (add a new method next to the old one and deprecate the old one), or mark the change as breaking: `!` in the title, a `BREAKING CHANGE:` footer, or the `breaking` label. The check then passes and still lists what breaks, which is what your "Breaking changes" section should cover.

Run it locally with `composer api:check -- origin/develop`. It reads signatures only: it cannot see a change in behaviour, config keys, CLI options, events, or stored data, so a pass is not proof that nothing breaks.

## Release Process (Maintainers)

From a clean `develop` branch:

```bash
./bin/release.sh <version>   # e.g. ./bin/release.sh 1.2.0
```

The script handles everything: merges develop into main, runs tests, tags, pushes, creates a GitHub Release with auto-generated notes, and returns develop to sync with main. Version format is `X.Y.Z` — no `v` prefix.

A minor or major release (`X.Y.0`) first needs its page of upgrade notes, `packages/docs-markdown/docs/guides/upgrading/X-Y.md`, linked from `guides/upgrading.md`. The script refuses to release without it. See [Cutting a Release](.claude/release-process.md#cutting-a-release).

## GitHub Actions

When adding or editing workflows under `.github/workflows/`:

- **Pin third-party actions to the latest stable major.** Currently that means `actions/checkout@v7`, `actions/setup-node@v7`, `ramsey/composer-install@v4` and `shivammathur/setup-php@v2`. Older majors emit Node deprecation warnings as GitHub rolls runners forward.
- **Stay consistent with the rest of the repo.** Before introducing a new action version, grep the existing workflows — if `actions/checkout@v7` is already in use, match it rather than picking a different major.
- **Don't pin to floating refs** (`@main`, `@master`). Majors are stable enough; floating refs are not.

A quick check:

```bash
grep -rh 'uses: actions/' .github/workflows/ | sort -u
```

## Code Standards

See [`.claude/code-standards.md`](.claude/code-standards.md) for PHP-specific conventions (strict types, constructor promotion, type declarations, etc.).

### Git Hooks

`composer install` (and `composer update`) points `core.hooksPath` at `.githooks` automatically, so no manual hook setup is needed. The pre-commit hook auto-fixes formatting (Rector, PHP-CS-Fixer, PHPCBF) and then runs PHPCS. If you already have a custom `core.hooksPath`, the installer leaves it alone and prints a warning.
