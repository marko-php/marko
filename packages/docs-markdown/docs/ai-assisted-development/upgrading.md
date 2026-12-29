---
title: Upgrading with an Agent
description: Let your AI agent upgrade a Marko app — it reads the upgrade notes, checks your code, asks what it cannot decide, and makes the changes.
---

Tell your agent what you want, in your own words:

```text
Upgrade my site to the latest version of Marko
```

The `upgrade-marko` skill does the rest. You can name a version too, such as "upgrade to 0.19". In Claude Code you can also call it as `/marko-skills:upgrade-marko`.

If your app is on Marko 0.18 or older, or does not have the [AI tooling](/docs/ai-assisted-development/installation/), use [the prompt in the upgrade guide](/docs/guides/upgrading/#with-an-ai-agent) instead. It starts the same process.

## What Happens

1. **It checks your site and changes nothing in it.** The agent reads the notes of every release between your version and the new one. It runs your tests, looks for anything that blocks the upgrade, and tries the upgrade in a temporary copy. It also reads your [deprecation log](/docs/packages/errors-simple/#deprecation-log), `storage/deprecations.log`, and lists each entry in the summary with its file and line. A missing or empty log proves nothing, so it searches your code for each change in the notes all the same.
2. **It shows you a summary:** what affects your code, what it will fix, what blocks the upgrade, and what it needs to know from you.
3. **It asks its questions, all at once.** Each has a safe default, so you can answer "use the defaults". Without questions, it goes on.
4. **It upgrades** the packages and your code on a new Git branch. Without Git, it asks first, and by default copies your project.
5. **It checks the result:** the app boots, the tests give the same result as before, and a production install boots too.
6. **It reports** what changed, what you should look at yourself, and what to do when you deploy.

With Git, the changes stay uncommitted, so you can review them first. If you use the AI tooling, the agent also updates it with `marko devai:update`. In a fresh clone or Git worktree, it may ask you to run that command where the tooling was installed. Restart your agent session afterwards.

## When It Stops

A blocker always stops the upgrade, also when you accept the defaults:

| Blocker | What to do |
|---|---|
| Uncommitted changes | Commit them, so that your work and the upgrade do not mix |
| PHP is too old | Install the version that the summary names |
| A third-party module does not support the new version | Update or remove the module, or wait for its author |
| The app does not boot before the upgrade | Fix that first |
| The notes of a release cannot be read | Check your connection, and try again |

## Database Changes

| Change | What the agent does |
|---|---|
| Only adds: a new table, or a new column that is nullable or has a default | Runs `marko db:migrate` |
| Anything else, such as a dropped, renamed, or changed column, a new required column without a default, a new unique index or foreign key, or a data migration | Shows you the change, and waits for a clear yes |
| Migrations that were already waiting before the upgrade | Shows them to you, and waits for a clear yes, even if they only add |

"Use the defaults" does not count as a yes here. The agent also asks when the database is not clearly your local one.

## What It Never Does

- Deploy, push, commit, or run anything on production
- Edit `vendor/`, or install PHP
- Show secret values from your `.env`

## What to Check Yourself

Some changes give no error, such as different JSON output. The report lists them. Look at those places in your app before you deploy, because no test may cover them.

## Related

- [Upgrade notes for each version](/docs/guides/upgrading/)
- [The `upgrade_guide` tool](/docs/ai-assisted-development/mcp/#upgrade_guide)
