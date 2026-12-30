# Marko Framework

Marko is the modular PHP framework (PHP 8.6+). It is pragmatically opinionated: it guides toward better patterns, grounded in real-world needs, and nothing is locked.

## Core Principles

The first five are the public principles, in the order and wording the README and docs use.

1. **True modularity** - Everything is a module, including the framework. Interface/implementation split, clean boundaries
2. **Extensibility built in** - Plugins and preferences work on every class, and observers react to any event. No list of approved extension points
3. **Explicit over implicit** - No magic, no hidden conventions, no generated code. Everything discoverable
4. **One opinionated way** - Every job has one recommended way to do it, and the docs show that way. Don't add a second form of an API, an alternative syntax, or an option that does what an existing one does, unless it replaces the first (which is then deprecated and removed at the next breaking release). Preferences and plugins are how a project does something else; they are not a reason to offer two forms
5. **Loud errors** - No silent failures, helpful messages
6. **No pseudo-functionality** - Don't build fake features to demonstrate concepts; only build real functionality when core supports it. If there's nothing meaningful to build, build nothing.

## Commands

```bash
# Run tests (fast — excludes slow destructive integration tests)
composer test

# Run all tests including destructive integration tests
composer test:all

# Run with coverage
./vendor/bin/pest -c phpunit.xml --parallel --exclude-group=integration-destructive --coverage --min=80

# Lint (check)
./vendor/bin/phpcs

# Lint (fix)
./vendor/bin/php-cs-fixer fix

# Argument style check (positional arguments; the pre-commit hook fixes it, CI fails on it)
composer rector:check

# API compatibility check — lists breaking changes to the public and protected API of
# packages/*/src since the branch left develop; a CI check runs it on every PR
composer api:check -- origin/develop

# Static analysis (PHPStan level 6) — NOT part of composer test; must be zero errors.
# Covers the src directory of every package, not tests, module.php or config files
composer phpstan

# Docs lint — fails on any Marko class in a README/docs PHP example that does not exist, and on
# a whole-file example in the docs without <?php, strict types, or a namespace
composer docs:lint

# Everything the CI gate runs (tests + lint + static analysis + docs lint)
composer ci

# Dependency advisories + major-version drift — NOT part of composer ci; runs nightly
composer deps:check

# Real-service suite: fixture app + pgsql/mysql drivers + live Redis (needs the
# services from tests/Integration/compose.yml; see .claude/testing.md)
composer test:integration
```

Every PR is gated by the `CI` workflow on `Tests`, `Lint`, `Static analysis` and `Integration`, all required status checks. A red check blocks the merge; `develop` never carries a failing test, lint error, or PHPStan error. The `Integration` job runs the real-service suite against Postgres, MySQL, Redis and RabbitMQ.

## Key Conventions

- **Branch naming** - all branches use `feature/{name}` format, regardless of change type (fix, feature, refactor, docs, etc.). Never use `fix/`, `chore/`, or other prefixes
- **No hardcoded versions in composer.json** - never add `"version"` to package composer.json files; let Composer infer from the branch
- **Constructor property promotion** - always use it
- **Strict types** - every file needs `declare(strict_types=1)`
- **No magic methods** - be explicit
- **No final classes** - blocks Preferences (extensibility)
- **readonly** - use when appropriate for immutability, not as blanket rule
- **Type declarations** - required on all parameters, returns, properties
- **Tests never read documentation** - no test may open, assert on, or depend on a docs page, README, `CLAUDE.md`, `.claude/` file, or any other prose written for readers. Docs explain how things work; they are not a spec for the implementation. Test the code's behavior instead. Files the code itself ships or emits (templates, generated config, skill files a package installs) are product, not docs, and may be tested.

## Feature Development

For simple fixes and quick changes, use TDD (when at all possible). Quick fixes happen in a worktree too (`claude --worktree <name>`), never on main's checkout.

For any feature or request beyond simple ones, use the `hcf:plan-create` skill to trigger the autonomous development workflow. NEVER use Claude Code's built-in plan mode. After writing a plan, ask user if they would like to execute it. Also provide the command to run it later with the `hcf:plan-orchestrate` skill.

Use this workflow for new features, multi-file changes, or anything requiring multiple steps or tests.

Plans are created in the main checkout, never in a worktree. Skip plan-create's "Create feature branch" step so main stays on `develop`. When the plan starts executing, run `bin/worktree create <plan> --plan <plan>`, which copies main's plan into the worktree and keeps main's copy as a backup (`bin/worktree reap` deletes it only after verifying the run merged). Then run `hcf:plan-orchestrate` in that worktree: by default from the current session after `EnterWorktree` with `path` set to the worktree, or from a session started there. Workers edit the worktree's copy, never main's backup. Code changes happen in the worktree.

Plans are ephemeral: they live in `.claude/plans/` (gitignored), in main and, during a run, as the worktree's working copy. They are never committed, and are deleted once the work merges (the worktree's copy goes with the worktree; `bin/worktree reap` deletes main's backup after verifying the merge). The code is the source of truth.

## Worktrees

Every change is made in a worktree, so several features can run at once. Marko is a plain-mode project of the shared worktree tool (`~/Sites/claude-dev-env/worktree/README.md`, see its "Plain projects" section): a worktree is a git checkout, a cloned `vendor/`, a copy of main's `composer.lock` and a `composer install`. Nothing is served, so there are no ports, routes or `.env`. Config is `.worktree.conf`.

```bash
claude --worktree <name>            # start a worktree session
bin/worktree create <name>          # or create one from the shell
bin/worktree remove|list|status|wait|reap
```

- Branches are `feature/<name>`, created from `develop`.
- Provisioning runs in the background. Run `bin/worktree wait <name>` before `composer test` (or any other command that needs `vendor/`).
- `bin/worktree remove` keeps the `feature/` branch; `bin/worktree reap` deletes worktrees and branches whose work has merged.
- The integration services (the single `marko-integration` compose stack on fixed host ports, see `.claude/testing.md`) are shared, not per-worktree. Concurrent `composer test:integration` runs against them would collide on the same databases, so never run two at once.

## Project Overview 

<project-overview>
@.claude/project-overview.md
</project-overview>

## Architecture

<architecture>
@.claude/architecture.md
</architecture>

## Reviewing PRs

When reviewing or merging a pull request, read `.claude/pr-review-process.md` first. It has the full review workflow, code-quality checklist, package-PR-specific checks (module.php minimalism, required docs page, composer.json conventions, cross-cutting updates), and the merge policy. Not auto-loaded — pull it into context only when actively reviewing.

## Detailed Configuration

Project configuration files are in `.claude/`:
- `project-overview.md` — Project identity and tech stack
- `architecture.md` — Technical patterns and directory structure
- `testing.md` — Test configuration, TDD workflow, and patterns
- `code-standards.md` — Coding conventions and style rules
- `pr-review-process.md` — PR review workflow, checklist, and merge policy
- `module-development.md` — Building new packages/modules
- `sibling-modules.md` — Naming and conventions for driver packages
- `release-process.md` — Release workflow
- `skills/release/SKILL.md` — The `/release` skill: assess merged PRs, recommend a version, then cut the release
