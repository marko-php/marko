---
name: upgrade-marko
description: >
  Upgrade a Marko application to a newer Marko version: read the official notes,
  check the site, show a summary, then update the packages and the custom code.
  Use this skill when the user says "upgrade my site", "update Marko", "upgrade
  to the latest version", or "move to 0.19". Do not use it to update a single
  third-party package.
---

# Upgrade Marko

Follow the steps in this order. In `0.x`, a new minor version can break the site.

## Rules

- Change nothing in the project before the user has seen the summary (step 3) and answered its questions.
- Use `vendor/bin/marko`, and run it from the project's root: it boots the project of the current directory. A global `marko` can be missing or refuse the project.
- Never edit `vendor/`. Do not commit, push, deploy, or run commands on production.
- Never print secret values from `.env`. Name the key and the problem.
- The project's own instructions, such as `CLAUDE.md` or `AGENTS.md`, decide how code is changed: the workflow, branch names, and commands for tests. This skill decides what is checked and asked, and in which order.
- Ask, do not guess. This also goes for a question that comes up later.

## 1. Check, without changing anything in the project

**Read the notes.** Read ALL of them before Composer runs, because some steps must be done first.

- Call the `app_info` tool for the installed versions.
- Call the `upgrade_guide` tool without arguments for the overview (pass `to` if the user named a version).
- Then read every page of every release, with the arguments the overview lists (`release`, `from`, `to`, `page`).

If the tool is missing or returns an error, read the notes at their addresses instead:

- Installed version: `composer show marko/core`.
- Latest version: the highest stable one in `https://repo.packagist.org/p2/marko/core.json`.
- Releases to read: every minor version on Packagist that is newer than the installed one and not newer than the target. Each has its own page.
- Notes of one release: `https://raw.githubusercontent.com/marko-php/marko/{version}/packages/docs-markdown/docs/guides/upgrading/{release}.md`, where `{version}` is the target with three numbers and no `v`, and `{release}` is the release with a hyphen, such as `0-18`.
- If that address gives a 404, read `https://marko.build/docs/guides/upgrading/{release}/`, such as `https://marko.build/docs/guides/upgrading/0-18/`. The index of all releases is `https://marko.build/docs/guides/upgrading/`.

Download each page to a folder outside the project and read it whole, oldest release first. Do not use a docs search, which returns excerpts. Do not use the copy in `vendor/`, which is the old version. A release whose notes you cannot read is a blocker: never skip it.

**Check the site.**

1. **It boots:** `vendor/bin/marko list`. If not, that is a blocker: fix it on the old version first.
2. **Git:** uncommitted changes are a blocker. No git is a question. The default is to copy the project without `vendor/` to a folder next to it first. Also look for a branch where somebody already started this upgrade, and ask about it.
3. **PHP:** compare PHP on the command line, and `config.platform.php` in `composer.json`, with the notes. Too old is a blocker. Do not install PHP.
4. **Baseline:** run the tests and static analysis, if the project has them. Write down every failure by name, so that it is not blamed on the upgrade. If the test run cannot start, or most tests need something that is missing here, run the parts that work and say what did not run. Without tests, say so, and use booting and `vendor/bin/marko route:list` as the check.
5. **Database:** if the site has one, run `vendor/bin/marko db:diff` and `vendor/bin/marko db:status` now. They only read. Changes that are already waiting are not the upgrade's. If the `.env` is missing or the database cannot be reached, ask: the default is to wait until it can, because the upgrade could not be checked.
6. **Security:** run `composer audit`, so that an old advisory is not blamed on the upgrade.
7. **Deprecations:** read `storage/deprecations.log` in the project itself, not in the copy. Marko writes each deprecation the site triggered there once, with the file and line that PHP reported for it. Every entry is code that a breaking release can stop from working: list each one in the summary with its file and line, and match it to the notes. A missing or empty file proves nothing: the log starts with the first release that has it, only records code that ran, and records nothing during a test run. Search the custom code for each change in the notes all the same.

**Try it out in a copy.** This finds what blocks Composer and what stops the boot, so the summary is right.

1. Copy the project without `vendor/`, `.git`, `storage/`, and `.env` to a temporary directory. Never copy `.env`. Use `.env.example` as the copy's `.env`, but it can hold real addresses: in the copy, point every host and port of a database, Redis, mail server, or other service at a closed port, such as `127.0.0.1:9`. With SQLite, use a copy of the database file.
2. In the copy, change the `marko/*` constraints as in section 5, step 3. If a path repository is outside the project, copy it too and point the repository at the copy. Run `composer update "marko/*" --with-all-dependencies`. What Composer names as a conflict is a blocker: a third-party module, or a Marko package that no longer exists.
3. Run `vendor/bin/marko list`. Boot errors come one at a time. Fix each in the copy and go on.
4. The app can boot while pages are broken. So also compare `vendor/bin/marko route:list` with the project, run `vendor/bin/marko view:cache` if the app has templates, and run the tests and static analysis. Fix what the upgrade broke. Tests that need Git, a database, or a service fail here for that reason alone.
5. Then run `composer install --no-dev`, and `APP_ENV=production vendor/bin/marko discovery:cache`. This finds classes from a `require-dev` package, which boot here and stop production.
6. Save the changed files of the copy outside the project, for section 5. Delete the copy.

Say in the summary what could not be tried: tests that need a database, and the values in the real `.env`, which only boot after the upgrade.

## 2. Search the custom code

Search `app/`, `modules/`, `config/`, templates, `.env` keys, and tests for each change in the notes. Decide for every change whether it affects the site.

- When data becomes visible that was not before, check who can reach the route. A route without a login is the most urgent.
- Search for `ReflectionProperty`, `ReflectionMethod`, and `Closure::bind` on Marko classes too. The notes do not list private members.

`modules/` can hold the company's own code or downloaded modules, and the folder does not tell which. When a module there needs a change and its owner is not clear, ask. The default is to report it and not change it.

## 3. Show the summary

Versions, the changes that affect this site and what happens to each, the ones that do not in a few grouped lines, blockers, the test result, and questions with a default each. The default is the safe choice. For example:

```text
Upgrade from Marko 0.17.0 to 0.18.0

Changes that affect this site
- Config getters are now properties: 3 places in app/. I'll fix this.
- /api/users has no login, and starts to send passwordHash and email. Needs your answer (question 1).

Does not affect this site
- No plugins, custom session handlers, or S3 disks.

Blockers
- None.

Before the upgrade
- Tests: 84 passed, 1 failed already (InvoiceTest: rounds the total).
- Not tried: tests that need the database.

Questions
1. Which fields should /api/users send? Default: none, as today, until you decide.
```

## 4. Questions

Ask all of them at once, and wait. With no questions, go on. "Use the defaults" answers them. A blocker always stops, also with the defaults.

## 5. Upgrade

With git, work on a new branch and leave everything uncommitted.

1. Do the steps the notes put before the update, such as saving the present JSON of the main endpoints outside the project. Save the raw text, with at least one row in each table: an empty table hides a change. Use a copy of the database if you have to add rows.
2. Remember whether `storage/cache/discovery.php` exists. Then run `vendor/bin/marko discovery:clear` now, because it needs an app that still boots.
3. Change the constraints in the root `composer.json` and in the `composer.json` of every own module (`app/*`, own code in `modules/*`), in `require` and `require-dev`. `^0.17` does not allow 0.18: change it to `^0.18` for all `marko/*` packages together. `*` stays.
4. Run `composer update "marko/*" --with-all-dependencies`. Then run `composer show marko/core` and check that it really is at the target, because Composer can succeed without moving it.
5. From here on use the shell, not the MCP server: it still runs the old code. The notes are also in `vendor/marko/docs-markdown/docs/guides/upgrading/`, one page per release such as `0-18.md`, when that package is installed.
6. Change the code. Start from the files you saved from the copy. Go one change at a time, oldest release first. Where two releases change the same thing, go straight to the newest form. The app may not boot until all changes are in, so check single files with `php -l` in between.

- When an answer needs a new value in `.env`, add it there and in `.env.example`. Git does not show a change in `.env`, so name it in the report, with how to undo it.
- When a default keeps the old behavior for now, such as an endpoint that stays empty, list it in the report as an open decision, not as a fix.

## 6. Check

- Boot, run the tests and static analysis, and compare with the baseline. Compare `route:list` too.
- Compare the JSON you saved with what the app sends now.
- Production check, because a class from a `require-dev` package boots here and stops production. In a throwaway copy without `.env`, with the values of `.env.example`, run `composer install --no-dev`, then `APP_ENV=production vendor/bin/marko discovery:cache`, and `vendor/bin/marko view:cache` if the app has templates.
- Run `composer audit`.
- Search the project, without `vendor/` and `composer.lock`, for places that still name the old version: tests that pin it, docs, and `.claude/settings.json`.
- With a database, follow "Database changes".

## 7. Finish

- If `.marko/devai.json` exists, run `vendor/bin/marko devai:update --skip-lsp-deps`. It also compiles the discovery cache. Without the option it can wait for an answer about a global npm package. Never pass `--yes`, which installs that package.
- If it does not exist, run `vendor/bin/marko discovery:cache`, but only if there was a cache before.
- `.marko/devai.json` is not in git, so a fresh clone or a git worktree does not have it. If it is missing and `.claude/settings.json` pins the `marko` marketplace to a release tag, set that `ref` to the new version. Tell the user to run `vendor/bin/marko devai:update` in the checkout where the AI tooling was installed.
- Tell the user to restart the agent session.
- Report what changed, what gives no error and needs a human look, and the deploy steps from the notes.

## Database changes

Run `vendor/bin/marko db:diff` and `vendor/bin/marko db:status`, and look at the pending migration files too: `vendor/bin/marko db:migrate` runs both.

- **Run `db:migrate` without asking when everything it would do only adds:** new tables, and new columns that are nullable or have a default.
- **Ask first, and show the changes, for anything else:** a dropped, renamed, or changed column, index, or key; a new required column without a default; a new unique index or foreign key, which existing rows can break; every data migration; and migrations that were already waiting before the upgrade. "Use the defaults" does not answer this. Without a clear yes, do not run it, and list it in the report.
- Only on the developer's own database. When `APP_ENV` is not a development environment, or the database host is not clearly local, ask, also when it only adds.
- In development `db:migrate` itself asks before it drops something. That question goes to the user. When nobody can answer its prompt, as in the shell of most agents, it refuses and names `--force`.
- Pass `--force` only after the user said a clear yes to exactly the changes you listed, and only for that run.

## If it cannot be finished

For example, a third-party module stops the boot. Stop, say what blocks it, and leave the work as it is. Give the way back: restore `composer.json`, `composer.lock`, and the code from git or the copy, take back what you added to `.env`, then run `composer install`.
