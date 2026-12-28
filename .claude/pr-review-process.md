# PR Review Process

Step-by-step process for reviewing, updating, and merging external pull requests.

When reviewing a PR, walk this entire document. The first review pass should be exhaustive — items missed cost a round-trip with the contributor.

## 1. Fetch and understand the PR

```bash
# Get PR details, related issues, and diff
gh pr view <number> --json title,body,state,headRefName,baseRefName,author,commits,maintainerCanModify
gh pr diff <number>

# Check the related issue if referenced
gh issue view <issue-number> --json title,body,state
```

Read the PR description and related issue. Understand what problem is being solved and whether the issue is valid/real.

## 2. Checkout the PR locally

```bash
# Ensure develop is up to date first
git checkout develop && git pull origin develop

# Checkout the PR branch
gh pr checkout <number>
```

## 3. Rebase onto develop

External PRs are often behind `develop`. Rebase before testing:

```bash
git rebase develop
```

If there are conflicts, resolve them. If the rebase is clean, proceed.

## 4. Run the test suite and lint

```bash
composer ci                                                # everything the CI gate runs
composer test                                              # full suite (excludes integration-destructive)
./vendor/bin/pest packages/<name>/tests                    # package-specific tests
./vendor/bin/phpcs --standard=phpcs.xml packages/<name>/   # phpcs
./vendor/bin/php-cs-fixer fix packages/<name>/ --dry-run   # cs-fixer
composer phpstan                                           # static analysis
composer test:integration                                  # real Postgres/MySQL/Redis (see .claude/testing.md)
```

All tests must pass, lint must be clean, and **PHPStan must report zero errors** (it covers the `src` directory of every package). Fix ALL lint errors in touched files before merging, including pre-existing ones.

**PHPStan is not optional and is not covered by `composer test`.** It went unrun for months precisely because this checklist omitted it, and `packages/core` accumulated 12 errors through normal PR review — type-level drift that PHP tolerates at runtime, so no test could have caught it. `composer ci` runs the whole gate in one command; prefer it.

**The `CI` workflow gates every PR.** `gh pr checks <N>` reports `Tests`, `Lint`, `Static analysis` and `Integration`, all required status checks on `develop`. A red check blocks the merge — `develop` is never allowed to carry a failing test, lint error, or PHPStan error. The `integration-destructive` group is excluded from the gate (it deletes `vendor/`, runs `composer update`, and re-runs the suite in a subprocess); it runs on the `Nightly` schedule and again inside `bin/release.sh` before any tag is cut.

**The `Integration` job needs real services.** It runs the `integration-services` group (`composer test:integration`) against real Postgres, MySQL and Redis: the fixture app in `tests/Integration/App`, the `database-pgsql` and `database-mysql` driver integration tests, and the live Redis tests. `MARKO_INTEGRATION_REQUIRED=1` makes an unreachable or unconfigured service a failure, so it cannot pass by skipping.

## 5. Review the code

### General code quality

Check each changed file against project standards:

- **`declare(strict_types=1)`** in every PHP file
- **Constructor property promotion** used consistently
- **No unnecessary imports** (self-namespace, unused)
- **No hardcoded paths or environment-specific values** — use `PHP_BINARY`, env vars, etc.
- **Tests exist** for new classes, bindings, and behavior
- **No tests read documentation** — reject any test that opens a docs page, README, `CLAUDE.md` or `.claude/` file (see `.claude/testing.md`)
- **Module bindings** have corresponding tests in `ModuleBindingsTest.php`
- **No `final` classes**, including exceptions (blocks Preferences extensibility — see CLAUDE.md)
- **Type declarations** on all parameters, returns, properties
- **Compare with sibling packages** — if adding something to `database-mysql`, check how `database-pgsql` does it and ensure consistency

### Loud errors, no silent fallbacks

Marko's "loud errors" principle (CLAUDE.md) means missing config, missing files, or invalid state should throw with a helpful message — not return defaults, empty strings, HTML comments, or silently degrade. Specifically reject:

- `try { ... } catch (Throwable) { return $default; }` patterns that swallow exceptions
- Returning `<!-- comment -->` or empty strings for missing build artifacts (e.g., a Vite manifest)
- "Best-effort" fallbacks that hide configuration mistakes

Throw a `MarkoException`-derived exception with `message`, `context`, and `suggestion` fields so the `errors` package can render a useful screen.

### No defensive checks on container resolutions

The container is type-guaranteed. After `$x = $container->get(FooInterface::class);`, do not write `if (! $x instanceof FooInterface) { throw ... }`. That's validation for scenarios that can't happen. Reference `packages/admin-auth/module.php` for the canonical binding pattern.

### No pseudo-functionality

Per CLAUDE.md core principles: do not build fake features to demonstrate concepts. Examples to flag:

- An in-memory-only `flash()` that pretends to be session-backed
- Stub config that won't actually be read
- Methods that exist only to round out an interface but throw `not implemented`

Either integrate with a real abstraction or remove the surface.

## 5a. Package-PR-specific checks

When the PR adds or modifies a package under `packages/`, also verify:

### `module.php` is optional, and minimal when used

`ManifestParser::parseModulePhp()` returns `[]` when the file doesn't exist. **Skip `module.php` entirely** if the package doesn't need:

- Interface → implementation bindings (e.g., `CacheInterface::class => FileCacheDriver::class`)
- A backup implementation that any binding replaces (`fallbacks`)
- Shared singletons
- Custom factory closures
- A `boot` callback
- Explicit load ordering (`sequence: { after / before }`)

For packages whose only public surface is a concrete class with a typed constructor, autowiring already works without `module.php`.

When you do include it, keep it minimal. Defaults the framework already provides — do not re-state:

- `enabled: true` is the default
- `sequence: { after: [...] }` — DI resolves lazily, so module load order rarely matters; only add when a `boot` callback or eager construction depends on another module's bindings
- **Redundant `bindings` entries.** List-style singletons (`X::class` as a value, not a key) trigger autowiring directly via `BindingRegistry::registerModule()` (`if (is_int($interface)) { $this->container->singleton($implementation); continue; }`), so this is redundant:

  ```php
  // Don't write this:
  'bindings' => [X::class => X::class],
  'singletons' => [X::class],

  // List-style singleton alone is enough:
  'singletons' => [X::class],
  ```

  Only add a `bindings` closure when construction needs custom logic (factory call, conditional config, multi-step wiring). See `packages/view-latte/module.php` and `packages/authentication/module.php` for examples of when closures are warranted.
- **Backups under `fallbacks`.** A binding that is only a backup belongs under `fallbacks`, so any binding replaces it without a conflict. A package must not detect a sibling package in `module.php` to choose an implementation. A `#[Preference]` on an interface fails at boot: bind interfaces, prefer classes.

### `composer.json`

- `"type": "marko-module"` (or `library` only if genuinely a non-module library)
- **No hardcoded `"version"`** — Composer infers from the branch
- Internal Marko deps use `"marko/x": "self.version"`
- `marko/config` must be in `require` if `config/{name}.php` reads environment variables through `Marko\Config\Env`. Don't require `marko/env` for that: `.env` loading is the app's choice (the skeleton requires it), and the global `env()` helper no longer exists (removed in 0.9.0)
- `marko/testing` in `require-dev` if tests use fakes
- **4-space indent** matching every other package's composer.json
- No package-local `scripts` block, no redundant dev deps for tooling that lives at the monorepo root (pest, phpstan, php-cs-fixer)
- `extra.marko.module: true`

### File structure for a new package

Required files:

- `packages/{name}/composer.json`
- `packages/{name}/module.php` (only if needed — see above)
- `packages/{name}/LICENSE` (MIT, copyright Devtomic LLC)
- `packages/{name}/.gitattributes` (export-ignore tests/, .github/, etc. — copy from a sibling package and verify column alignment)
- `packages/{name}/README.md` — slim-pointer format per `docs/DOCS-STANDARDS.md`: title + one-liner, Installation, Quick Example, Documentation link
- `packages/{name}/src/...` (PSR-4 namespace `Marko\Name\`)
- `packages/{name}/tests/...`
- `packages/{name}/config/{name}.php` if configurable

Cross-cutting updates a new package PR must include:

- Root `composer.json`: add to `repositories` (path), `replace`, `autoload-dev` for `Marko\Name\Tests\`. **Keep `repositories`, `replace`, and `autoload-dev.psr-4` alphabetically sorted** (Composer auto-sorts `require`/`require-dev`, but not these). For nested namespaces (`Marko\Cache\File\Tests\`), place the parent's own `Tests\` entry first, then siblings alphabetically.
- `.github/ISSUE_TEMPLATE/bug_report.yml` — add `{name}` to the package dropdown
- `.github/ISSUE_TEMPLATE/feature_request.yml` — add `{name}` to the package dropdown
- `tests/IntegrationVerificationTest.php` and `tests/PackagingTest.php` — bump `toHaveCount(N)` and the test descriptions
- **`docs/src/content/docs/packages/{name}.md`** — REQUIRED per `docs/DOCS-STANDARDS.md`. Every package needs a corresponding docs page (frontmatter title/description, intro, Installation, Configuration, Usage, Errors, API Reference, Related Packages). The `doc-updater` agent normally handles this in the post-implementation pipeline (`.claude/pipeline.md`), but for a contributor PR review, verify the page is present — do not assume it will be added later.

## 6. Make fixes directly on the PR

If the contributor enabled "Allow edits from maintainers" (`maintainerCanModify: true`), push fixes directly to their branch:

```bash
# Check if we can push
gh pr view <number> --json maintainerCanModify,headRepositoryOwner

# Add their fork as a remote (one-time)
git remote add <username> git@github.com:<username>/marko.git

# After making changes and committing (use Co-Authored-By trailers for the contributor)
git push <username> <branch-name>

# If rebased (history changed), force push is needed
git push <username> <branch-name> --force-with-lease=<branch>:<original-commit-sha>
```

If `maintainerCanModify` is `false`, comment on the PR requesting changes instead.

Common fixes to make:

- Rebase onto current `develop`
- Add missing tests
- Fix lint/style issues
- Remove hardcoded paths or environment-specific values
- Remove unnecessary imports
- Add the docs page if it was missed

When committing maintainer follow-ups, include the contributor's `Co-Authored-By:` so the credit is captured on the commit.

## 7. Comment on the PR

When posting a review comment on the PR (thank-you, summary of fixes, next-steps pointer):

- **Always show the draft to the user for approval first.** Do not call `gh pr comment` without surfacing the full body in chat and waiting for confirmation. Public, persistent communication tagged to a contributor needs final review.
- Summarize what was changed and why (loud errors, conventions, docs page, etc.)
- Point to the next package or follow-up issue if applicable
- Do not promise a CI gate that doesn't exist

If the PR description needs maintainer-side updates after pushing fixes:

```bash
gh api repos/marko-php/marko/pulls/<number> -X PATCH -f body="$(cat <<'EOF'
<updated body with new section for maintainer changes>
EOF
)"
```

Add a section like:

```markdown
### Additional changes (maintainer)
- Rebased onto current `develop`
- Added missing tests for ...
- Fixed lint issues in ...
- Added docs/src/content/docs/packages/{name}.md
```

## 8. Merge

**Use the merge commit strategy** (not squash) to preserve the contributor's commit history in the graph. Squash collapses the contributor's authorship into a single maintainer-authored commit with a `Co-Authored-By:` trailer — the `git log --graph` view loses their work.

```bash
gh pr merge <number> --merge --subject "Merge pull request #<N> from <user>/<branch>" --body "<short description>"
```

`Co-Authored-By:` trailers belong on maintainer fix commits (step 6), not the merge commit itself — the merge preserves contributor authorship through the graph topology.

After merging:

```bash
git checkout develop && git pull origin develop
git branch -D feature/<name>          # clean up local branch (squash/merge usually shows as not-fully-merged)
git remote remove <contributor-fork>  # optional: clean up the contributor remote
```

## Checklist

Before merging any package PR:

- [ ] Issue is valid and the fix is correct
- [ ] Branch is rebased onto current `develop`
- [ ] `composer test` passes
- [ ] `./vendor/bin/phpcs` clean on touched files
- [ ] `./vendor/bin/php-cs-fixer fix --dry-run` clean on touched files
- [ ] `composer phpstan` reports zero errors
- [ ] `gh pr checks <N>` green — `Tests`, `Lint`, `Static analysis` and `Integration` all passing
- [ ] New code has corresponding tests
- [ ] No test reads documentation (docs pages, READMEs, `CLAUDE.md`, `.claude/`)
- [ ] No hardcoded paths or environment-specific values
- [ ] No `final` classes (including exceptions)
- [ ] No defensive `instanceof` checks on container resolutions
- [ ] No silent fallbacks (HTML comments, swallowed exceptions, default returns on missing config)
- [ ] New or changed drivers follow the four driver-capability rules (code-standards "Driver Capability"): unsupported features throw an `UnsupportedFeatureExceptionInterface` type, no-ops keep the method's promise and are documented; `tests/UnsupportedFeatureStandardTest.php` must pass
- [ ] The `API compatibility` check passes, or the PR is marked as breaking and its "Breaking changes" section covers every line the check lists; also look for breaks the check cannot see (behaviour, config keys, CLI options, events, stored data)
- [ ] No second way to do something that already has one (a second syntax, return shape or option); see "One Way to Do Something" in `.claude/architecture.md`
- [ ] No pseudo-functionality (in-memory-only stubs pretending to be backed)
- [ ] Strict types, type declarations everywhere
- [ ] `module.php` is omitted entirely or kept minimal (no redundant `enabled`, `sequence`, or list-style binding entries)
- [ ] `composer.json`: `type: marko-module`, no `version`, `self.version` for internal deps, 4-space indent
- [ ] LICENSE, .gitattributes (aligned), slim README per DOCS-STANDARDS
- [ ] Issue template dropdowns updated (bug + feature)
- [ ] `IntegrationVerificationTest` and `PackagingTest` counts bumped
- [ ] `docs/src/content/docs/packages/{name}.md` exists and follows the package-page structure
- [ ] PR description accurately reflects all changes
- [ ] PR comment drafted, reviewed, then posted
- [ ] Merge via `--merge` (preserves contributor commits), not `--squash`
- [ ] Clean up any accidental branches pushed to origin
