---
name: release
description: >
  Cut a new Marko release. Reads every PR merged since the last tag, audits their
  release-notes labels, recommends the next version number with reasoning, and — only after
  you confirm or override it — runs `./bin/release.sh`.
  **Use this skill whenever the user types /release or asks to cut, ship, publish, or tag a release.**
  Takes no arguments; the version is decided in conversation, not on the command line.
---

# Cut a Marko release

`bin/release.sh` already automates everything mechanical: the full test suite, the
`develop` → `main` merge, changelog generation, the tag, the GitHub Release, and the
merge-back to `develop`. It does not decide *whether* to release or *what to call it*.
That judgment is this skill's only job.

Three things must be right before a tag is pushed, and all are listed as manual in
`.claude/release-process.md`:

1. **Every merged PR is labeled**, or its changes vanish into a generic "Other Changes"
   bucket in the release notes.
2. **The version number is correct**, because all 70 packages share it and Composer
   constraints downstream depend on it.
3. **A minor or major release has its page of upgrade notes, up to date**, because installed
   apps download that page at the tag when they upgrade. This skill writes it, in step 4.

There is exactly **one approval gate**: present the recommendation, stop, and wait. Do not
tag on your own initiative — not even for an obviously-correct patch bump.

## Arguments

None. `/release` takes no arguments; the version is settled at the approval gate in step 5.

If the user does type something after `/release` anyway, treat it as an authoritative
override and skip straight to validating it (same checks as an override at the gate).

## Step 1 — Verify preconditions

```bash
git fetch --quiet --tags origin develop main
git status --short                        # must be empty
git rev-parse --abbrev-ref HEAD           # must be develop
git rev-list --count origin/develop..develop   # must be 0 (nothing unpushed)
git rev-list --count develop..origin/develop   # must be 0 (nothing unpulled)
php -v                                    # must be on the 8.6 line (8.6.0 or later), else set PHP_BIN
command -v gh jq                          # both required by bin/release.sh
```

Also confirm there is something to release: `git log $(git tag --sort=-v:refname | head -1)..develop --oneline` must be non-empty.

If any check fails, say exactly which one and stop. Do not quietly fix it — an unpushed
commit or a dirty tree usually means work is still in flight, which is the user's call,
not yours.

If `php -v` is not on the 8.6 line, don't abandon the run — pass an explicit interpreter through to
the script instead: `PHP_BIN=/path/to/php8.6 ./bin/release.sh X.Y.Z`.

## Step 2 — Read what is shipping

```bash
LAST_TAG=$(git tag --sort=-v:refname | head -1)
git log "$LAST_TAG"..develop --pretty='%s' | grep -oE '#[0-9]+' | sort -u
```

Read every PR you found — title, body, and labels. Commit subjects alone will mislead you
about scope:

```bash
gh pr view <N> --json number,title,body,labels,url
```

**Flag any commit on `develop` with no `#NN` reference.** `bin/release.sh` builds the notes
by walking `git log` and resolving PR numbers, so an unreferenced commit is silently
omitted from both `CHANGELOG.md` and the GitHub Release. Surface these at the gate; the fix
is a follow-up commit that mentions the PR, not a hand-edited changelog.

## Step 3 — Audit the labels

`.github/release.yml` buckets PRs into release-notes sections by label. Anything unlabeled
lands in "Other Changes"; anything mislabeled lands in the wrong section.

| Label | Section |
|-------|---------|
| `breaking` | Breaking Changes |
| `enhancement` | New Features |
| `bug` | Bug Fixes |
| `documentation` | Documentation |
| `refactor` | Refactoring |
| `testing` | Testing |
| `ci` | CI |
| `maintenance` | Maintenance |

`duplicate`, `invalid`, `wontfix`, `question`, `good first issue`, and `help wanted` are
excluded from the notes entirely — a release-worthy PR carrying only one of those is a
labeling bug.

Propose label corrections at the gate rather than applying them silently. When applying
them, note that `gh pr edit` silently fails on this repo (GraphQL Projects-classic bug) —
use the REST endpoint:

```bash
gh api repos/marko-php/marko/issues/<N>/labels -f "labels[]=bug"
gh api repos/marko-php/marko/issues/<N>/labels/enhancement -X DELETE
```

### Draft security advisories

Security bugs are tracked as private draft advisories, not public issues, until the release
that fixes them is out. List the open ones:

```bash
gh api "repos/marko-php/marko/security-advisories?state=draft&per_page=100" \
    --jq '.[] | "\(.ghsa_id) \(.severity) \(.summary)"'
```

For each, read the description and find its `Fixed by: #NN` line:

- **The PR is in this release:** publish it in step 7.
- **No `Fixed by` line, or the PR is not merged:** not fixed. It stays a draft, and the gate
  must say so, because shipping without it is the user's call.

Check the code too: confirm the tests the advisory asks for exist on `develop`. A merged PR
is not proof that the hole is closed.

This repo is public. Never copy advisory details into a PR, an issue, a commit message or
the release notes before the advisory is published.

## Step 4 — Decide the version

Marko is in `0.x`: all 70 packages share one version, and `1.0.0` is the first release with
semver guarantees. Compute from the latest tag.

- **Patch** (`0.8.4` → `0.8.5`) — bug fixes, documentation, CI, refactors, tests, and
  additive changes that add no public API surface.
- **Minor** (`0.8.4` → `0.9.0`) — a new package, new public API, or any breaking change.
  While in `0.x` there is no separate major channel, so breaking changes ride the minor.
- **Major** (`1.0.0`) — never infer this. Only when the user says the API is stable.

### Labels do not decide the version

Labels route a PR into a release-notes section. They say nothing about the bump. The
`enhancement` label feeds a section titled "New Features" — that is a heading, not a minor
version. **Judge every `enhancement` on its own merits; do not let one in the batch
mechanically escalate a patch to a minor.**

Classify each PR by what a consumer can observe after `composer update`:

1. **Never leaves the monorepo** — `.claude/`, `bin/`, `.github/`, root `tests/`, repo docs.
   Only `packages/*` is copied into split repos, so nothing here can reach anyone's
   `vendor/`. **Irrelevant to the version, whatever its label.** Confirm mechanically:

   ```bash
   gh pr view <N> --json files -q '[.files[].path] | map(select(startswith("packages/"))) | length'
   ```

   A `0` means repo-internal tooling. This is the common case for maintainer-facing
   `enhancement` PRs — a new skill, a CI tweak, a release script improvement.

2. **Ships in a package but adds no callable surface** — CLI output or prompt wording, a
   docs page, an internal refactor, a new fake in `marko/testing` used only by our own
   suite. Nothing new for an app developer to call, extend, configure, or depend on.
   **Patch.** This includes internals added in service of a fix — a new exception factory,
   for instance, is *thrown* at consumers rather than built against, so it does not make a
   bug fix into a feature.

3. **Adds or changes surface a consumer builds against** — a new interface, method,
   attribute, config key, container binding, event, console command, or an entire package.
   Also anything that changes existing behavior an app could already be relying on.
   **Minor.**

Only tier 3 forces the minor. A batch of tier-1 and tier-2 work plus a bug fix is a patch,
even when several PRs carry `enhancement`.

Calibration example — the batch that shipped as `0.8.5`, which carried two `enhancement`
labels and was still correctly a patch:

| PR | Label | Tier | Why |
|----|-------|------|-----|
| #142, #144 | documentation | 1 | repo docs and skills, nothing under `packages/` |
| #143 | enhancement | 2 | a `devai:install` prompt tip — no new callable surface |
| #146 | enhancement | 1 | maintainer-only `/release` skill under `.claude/` |
| #145 | bug | 2 | unblocked `db:migrate`; its new exception factory is thrown, not built against |

**The tiebreaker for a genuinely mixed batch is Composer reachability.** In `0.x`, Composer
treats the *minor* as the breaking position: `^0.8.4` accepts `0.8.5` but refuses `0.9.0`. A
patch reaches every downstream project on a plain `composer update`; a minor sits unnoticed
until someone edits their constraint. So when the release exists to get a fix into users'
hands, and the rest of the batch is tier 1 or 2, prefer the patch. Do not use this as cover
for hiding tier-3 work in a patch — that earns the minor even if it means a slower rollout.

State the decision in one or two lines and cite the PRs driving it. Also check whether the
bug being fixed makes a released version unusable — that is the difference between "worth
releasing now" and "wait for more to accumulate", and the user should hear which one this
is.

### Write or refresh the upgrade page

Do this for every minor or major release, as part of this run, before the gate in step 5. Skip it for a
patch. The page is `packages/docs-markdown/docs/guides/upgrading/X-Y.md` (for `0.19.0`: `0-19.md`).
Installed apps download it at the tag when they upgrade, and fail without it, so `bin/release.sh` refuses
an `X.Y.0` release when the page is missing or not listed in `guides/upgrading.md`.

**The page is written here, during the release, and nowhere else.** Never open an upgrade-page PR ahead
of a release, and never leave one open as a draft "until the release". A page that already exists on
`develop` is not proof it is complete: always bring it up to date.

1. **Collect the changes** from every PR since the last tag (the list from step 2). Read the bodies,
   not only the `breaking` label: a PR with no label can still change what an app sees. Take each PR's
   "Breaking changes" section as the starting text.
2. **Cross-check the API.** Run `composer api:check -- <last tag>`. Every class it reports must be named
   on the page, in a section of its own or in the table of changed classes.
3. **Write the page**, or add what is missing to the existing one. Keep its form (see "The upgrade pages
   are read by programs" in `.claude/release-process.md`). When nothing breaks, write a short page that
   says so. Include what is new only where it helps someone who upgrades.
4. **List it** in the table in `packages/docs-markdown/docs/guides/upgrading.md`, newest first.
5. **Check it:** `composer docs:lint`.
6. **Land it now.** In a worktree, on a `feature/upgrade-X-Y` branch, commit, push, open a
   `documentation` PR, and merge it at once with `gh pr merge <N> --merge --admin --delete-branch` (a
   docs-only PR does not wait for CI). Then `git pull` on `develop` in the main checkout, so step 1's
   preconditions hold again. If nothing on the page changed, there is no PR.

Report at the gate what the page covers and which PR landed it.

## Step 5 — Present the recommendation, then stop

Show, concisely:

1. **What is shipping** — a table of PRs since the last tag, with labels **and the tier you
   assigned each one**. Showing the tiers is what makes the version recommendation
   auditable: the user can disagree with one classification rather than the whole call.
2. **Label fixes needed** — or explicitly "labels are clean".
3. **Recommended version + rationale** — including whether this is urgent enough to ship
   now. If any `enhancement` in the batch did *not* escalate the bump, say so explicitly and
   why, rather than leaving the user to wonder whether it was overlooked.
4. **The upgrade page** (minor or major only) — what it covers, the PR that landed it in this
   run, or "already complete, nothing to add".
5. **What will happen on approval** — check the upgrade page is present and listed, merge `develop` into `main`, run the full suite
   *including* the `integration-destructive` group, generate `CHANGELOG.md`, commit, tag,
   push, create the GitHub Release, merge back to `develop`.
6. **Security advisories** — which drafts will be published after the release, and which
   stay open because they are not fixed. Say "none" when there are none. Approving the
   release approves publishing the listed ones; there is no second question.

**Be precise about the failure state — do not promise a clean abort.** `bin/release.sh`
checks out `main` and merges `develop` *before* it runs the tests. A test failure therefore
leaves the local repo checked out on `main` with the merge already made. Nothing is pushed,
no tag exists, and `CHANGELOG.md` is untouched — but it is not a no-op. Recovery is
`git checkout develop`, fix the failure, and re-run; the merge is idempotent. Mention this
when describing what will happen, and note that re-running while still on `main` trips the
Step 1 branch precondition.

Then wait. If the user overrides the version, validate it before running: `X.Y.Z` with no
`v` prefix and no pre-release suffix, strictly greater than the latest tag, and not an
existing tag. If it looks wrong, say so once — then defer if they confirm.

## Step 6 — Execute

From `develop`, with a clean tree:

```bash
./bin/release.sh <version>
```

Expect this to run for several minutes — the destructive integration group builds real
installs. Let it finish; do not run it in the background and do not re-run it after a
partial failure without reading the error first. If it failed in the test phase you are now
on `main` — `git checkout develop` before retrying.

## Step 7 — Report

Give the user the version shipped and the GitHub Release URL, then point at the two
asynchronous things that finish after the tag:

- Split workflow: <https://github.com/marko-php/marko/actions>
- Packagist: <https://packagist.org/packages/marko/>

If the script aborted, relay its error verbatim and stop.

### Update the website

The website is its own repository, `markshust/marko-website`, checked out beside this one. The
release's changelog commit on `develop` makes the Deploy Website workflow redeploy it, and the
roadmap and about pages take the version and date from that changelog.

1. When the workflow has run, read <https://marko.build/roadmap> and check that it shows the new
   version and date. The workflow is green even when the deploy itself fails, because it only
   starts it. If the page is still old, say so and point to the site's deployments in Laravel Forge.
2. The packages page says which version its list matches, and a person has to check that. In the
   website checkout run `python3 tools/facts.py ../marko`, with this repository on the new tag's
   code. It fails when a package is missing from the site or a claim no longer holds.
3. Fix what it reports, change the version in
   `app/packages/resources/views/page/index.latte`, and show the user the changes. A push to that
   repository's `main` goes live, so push only after the user approves.

### Publish the fixed advisories

Skip this when the gate listed none. Otherwise wait until the split workflow for the tag has
succeeded and Packagist lists the new version of each affected package. Publishing earlier
tells people about a hole before they can install the fix.

Then, for each advisory the gate listed as fixed:

1. Write a JSON file in the scratchpad with `"state": "published"` and the advisory's full
   `vulnerabilities` array, with `patched_versions` set to the new version on every entry.
   Read the current array first: the request replaces it.
2. Send it, then confirm the state:

   ```bash
   gh api -X PATCH repos/marko-php/marko/security-advisories/<GHSA-ID> --input <file> --jq .state
   ```

Report each published advisory with its URL. If one fails, say which and leave it a draft.

### Reply in the announcement threads

Skip this when no advisory was published. The Release Announce workflow posts the release to
#releases and #general and never mentions security fixes, because it can run before the
advisories are public. Once they are published, reply **in the thread** of that announcement
in both channels. The reply names the affected packages, says to upgrade to the new version,
and links <https://github.com/marko-php/marko/security/advisories>. Use no `@channel`, and
give no details beyond what the advisories say.

Post it with the Release Announce workflow, which holds the bot token, so nobody exports it
locally. Preview first, check the output, then post with `preview=false`:

```bash
gh workflow run release-announce.yml --ref develop -f version=<version> -f target=both \
  -f action=reply -f preview=true -f reply_text='<reply text>'
gh workflow run release-announce.yml --ref develop -f version=<version> -f target=both \
  -f action=reply -f preview=false -f reply_text='<reply text>'
```

The reply goes in the thread of the announcement as Sir Marko. The workflow refuses
Slack mentions in the text. It fails, posting nothing, when a channel has no announcement or
more than one, or when a thread already has the same reply, so a re-run never posts twice.
Afterwards it reads each thread back and fails unless the reply is there exactly once. If the announcement is missing, say so instead of starting a new message.

### Repair an announcement

When a posted announcement is wrong, run the same workflow with `-f action=repair`, previewing
first with `-f preview=true`. It replaces the bot's existing post in place instead of posting
again, and fails, changing nothing, when a channel has no earlier post. It calls Claude again,
so the posted summary can differ from an earlier preview.

## Guardrails

- **Never publish an advisory before its fix can be installed**, and never publish one the
  gate did not list.

- **Never tag without explicit approval of a specific version number.**
- **Never tag a minor or major release before its upgrade page is refreshed and merged in this
  run**, and never work around the script's upgrade page check. Never open that page's PR ahead
  of a release.
- **Never hand-edit `CHANGELOG.md`.** `bin/release.sh` generates and commits it; a manual
  edit produces a duplicate section and a redundant commit.
- **Never run the script from a branch other than `develop`**, and never commit directly to
  `main` — the script owns that merge.
- **Never narrow the test suite to get past a failure.** No `--exclude-group`, no skipping.
  A failing destructive-integration test means the release would ship a broken install.
- Never invent a release-notes entry for something you did not find in a merged PR.
- Never round the version up to make a release look bigger. Never bump the minor merely
  because several PRs landed, or because one of them is labeled `enhancement` — only tier-3
  surface changes force it.
- If nothing user-facing merged since the last tag, say so and ask whether to proceed
  instead of manufacturing a reason to tag.
