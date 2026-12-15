---
name: routine-pr-ci
description: Use when running the recurring routine that checks whether CI is failing on the user's own open vimeo/psalm pull requests and fixes it, or when asked to "check CI on my PRs", "fix failing checks", "zkontroluj CI v mých PR".
---

# Routine: failing CI in my open PRs

Goal: every open PR of the user (author `jirkace`) has green required checks.
Work in the main session, no subagents. Never run the PHPUnit suite locally: CI is the
validator; reproduce only single test cases (AGENTS.md "Validating changes").

## 1. Find failing PRs

```bash
gh pr list --repo vimeo/psalm --author @me --state open --limit 500 --json number,headRefOid,isDraft
gh pr checks <n> --repo vimeo/psalm
```

**List limit:** the user has 300+ open PRs and `gh pr list` silently stops at `--limit`
(a run with `--limit 200` handled 200 of 323). Use `--limit 500` and compare the number of rows
with `gh api 'search/issues?q=repo:vimeo/psalm+is:pr+is:open+author:jirkace&per_page=1' --jq .total_count`;
if they differ, raise the limit before acting. Say the total in the report.


Failing = any check with `fail`, **except the `label` check**. `label` fails on almost every PR
until a maintainer adds a `release:*` label; the user cannot add labels, so it is never a
failure to fix, never a reason to open a PR for CI work, and not worth listing per PR. In the
report mention it once at most ("`label` pending maintainers on N PRs"). A PR whose only red
check is `label` counts as green. `pending` is not a failure; leave it for the next run.
For run lookups use `gh run list --repo vimeo/psalm --commit <sha>` (`--branch` can be
stale). Make sure the run belongs to the PR's current head sha.

## 1b. Sweeping all PRs without a 504

`gh pr list --json ...,statusCheckRollup` over 100+ PRs makes GitHub answer `HTTP 504 Gateway Timeout`
(GraphQL query too heavy: ~65 check contexts per PR). Rate limit is NOT the cause (4999/5000 left
when it failed); retrying the same heavy query fails the same way. Do this instead:

- **List with light fields only** (`number,headRefOid,mergeable,title`, `--limit 300`); never put
  `statusCheckRollup`, `commits`, `comments` or `reviews` into a list query.
- **Read check state per PR over REST**: `gh api "repos/vimeo/psalm/commits/<sha>/check-runs?per_page=100"`
  (count `conclusion=="failure"` except `label`, and `status!="completed"`).
- **At most 3 PRs in flight** (`xargs -P 3`), `sleep 0.3` between calls, every call through
  `scripts/ghretry.sh` (retries 5xx/429/secondary limit with exponential backoff + jitter, prints
  output only on success).
- **Ask only for what is new**: comments `?since=<head commit date>` and then filter
  `created_at > head commit date and user != jirkace` (reviews have no `since`; filter by `submitted_at`).
  Unresolved bot threads need GraphQL `reviewThreads(first:100)` per PR: small, so one PR per call.
- `scripts/prsweep.sh` does all of this for the 114 PRs in ~3 minutes and ~230 REST calls
  (columns: pr, mergeable, behind, red-non-label, pending, new human/bot comments since the head
  commit, unresolved non-outdated bot threads, title). Never pipe the output of `xargs` through
  `head`: it kills the pipeline.
- `mergeable` is `UNKNOWN` for a while after master moved; re-query later instead of acting on it.
- A PR whose only red checks are one shard + `Unit Tests - 9` and whose run is older than a master
  fix is **stale red**, not a failure to fix; psalm-bot may still call it "Blocking": confirm with the
  failing test name from `gh run view --job <id> --log` and check that master fixed that case.

## 2. Diagnose each failure from the log

```bash
gh run view <run-id> --repo vimeo/psalm --log-failed | head -200
```

Classify before touching code:

| Symptom | Action |
|---|---|
| Merge conflict / PR not mergeable | skill `routine-pr-conflicts` first |
| Test failure caused by the PR | reproduce that single case locally on branch, fix the root cause, add tests for edge cases (AGENTS.md "Fixing bugs") |
| Test failure also on `master` (flaky or broken base) | confirm with the same case on master; report, do not "fix" in the PR |
| `label` check | ignore (see above); do not try to add labels |
| "Check backward compatibility" | skill `plugin-api-bc` |
| Self-analysis / Psalm issues | one full `flock /tmp/psalm-self-analysis.lock timeout 300 ./psalm --no-cache --output-format=compact`, diff against master; no suppressions/baseline edits |
| phpcs / code style | fix per `phpcs` on the changed files, check exit code |
| Windows-only failure | tests must not hardcode `/` in paths; use `DIRECTORY_SEPARATOR` |
| Infra error (network, runner shutdown, rate limit) | `gh run rerun <run-id> --failed` once; if it repeats, report |

## 3. Fix, push, re-check

1. Work in a scratch worktree `~/psalm-work/pr-<n>` on the PR branch (own `vendor/` copy).
2. Fix the root cause. No workarounds from AGENTS.md "No workarounds" (no suppress, no
   baseline, no fixture changes to dodge behaviour). If only a workaround is possible,
   stop and report.
3. Prove with single test cases (fails before, passes after if it is the PR's own test).
4. Commit, plain `git push` to the fork remote (`git_origin_jirkace`); never `origin`,
   never `--force` (a maintainer-requested rebase is handled by `routine-pr-conflicts`). No `Claude-Session:` trailer in commits.
5. Poll `gh pr checks <n>` until the new run finishes, or report it as pending.

## 4. Report

Per PR: green / pending / fixed (cause, commit) / failing on master too / needs the user.
