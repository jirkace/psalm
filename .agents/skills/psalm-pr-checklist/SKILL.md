---
name: psalm-pr-checklist
description: Use when picking a vimeo/psalm issue to work on, writing its fix or tests, before every push that opens or updates a pull request, and before applying a fix suggested by a reviewer or Bugbot.
---

# Checklist for vimeo/psalm pull requests

Distilled from the reviews of the user's PRs (orklah, alies-dev, psalm-bot, Bugbot; through
2026-11-28). Run the section that matches the step; every item that applies to the diff gets a
test or a probe. Longer case notes: skill `routine-pr-comments`, section 5.

## 1. Before writing code

- **Never compete with another contributor's PR.** A maintainer closed such PRs and asked that
  contributors not be left thinking they worked for nothing (#15322, #15323, #15328). For every
  issue the PR will close or reference, run
  `bash .agents/skills/psalm-pr-checklist/other-pr.sh <issue>...` (path in the worktree of
  `routine-pr-skills`) **twice**: before the worktree and right before opening the PR
  (`ship.sh`, section 4, runs it).
  - Exit `1`: drop the issue and report it. A better fix, a draft or an old PR changes nothing;
    only a maintainer hands an issue over. Offer the user review notes for the other PR.
  - Exit `2`: not checked, so don't open the PR.
  - A candidate list, a report's `prs` field and a context summary are snapshots, never the check:
    #15240 showed up in a listing three hours before #15323 was opened.
  - Read the issue comments for a claim ("I'll take this"): the script doesn't see those, nor a
    PR that never names the issue.
- **Search the user's own PRs** by the file and method you will touch, not only by issue number:
  eight PRs were closed as duplicates of other PRs of the same author (#13187 of #12693, #13083
  and #13369 of #12619, #12973 of #13195).
- **Make sure it is a bug we should fix:** the documented syntax doesn't already work (#14597),
  maintainers don't consider it intended (#12949, #14308), and the same approach wasn't refused
  before: `gh pr list --repo vimeo/psalm --state all --search "<symbol or stub>"` (#12627
  repeated the refused #6677).
- **A tests-only PR** is worth opening only when the tests close an issue by themselves (#12924).

## 2. The change

**The most repeated review remark:** the fix is right for the reported case but treats something
*conditional* as unconditional, which gives a false negative.

1. **Skipped path:** the right of `&&`, `||`, `?:`, `??`; a branch that is not taken.
2. **Early exit:** `return`, `break`, `continue`, `throw`, `exit` in a branch (assignments or
   mutations on it don't reach the code after).
3. **Alias or other spelling:** `self`/`static`/`parent`, a named class, a redeclared property, a
   trait alias, a class-string.
4. **Override:** the class (or an outer trait) overrides the method or property being followed.
5. **Invalidation:** a later write, `unset()`, an impure call, a reference, the offsets of the
   same variable.
6. **Call and declaration forms:** variadic, by-reference, first-class callable, trait, nested,
   named and unpacked arguments. Find an argument by parameter name, never by `getArgs()[N]`
   alone, and treat an unpacked one conservatively (#12634, #13005, #13691, #14454, #14601).
7. **The perf corpora:** the second most common remark is a new diagnostic in Symfony, Laravel or
   Drupal (a lost type that became `mixed`); reproduce with a class that *uses* the trait or
   extends the base, not only with the file alone.

**Types.** For a changed check, reconciler or comparator, probe each shape against master:

| Probe | Seen in |
|---|---|
| `mixed`, and a union containing `mixed` | #13690 |
| template: unbounded, bounded, bounded by another template | #14347 |
| union of literals, not only one literal | #14451 |
| sealed shape, unsealed shape, optional keys | #14319, #14613 |
| every member removed (must be `never`) | #12718 |

- A rebuilt type carries the right flags and parts: `from_docblock` (#14321 lost it, #14431 kept
  it where a fresh type belongs), `parent_nodes`, intersection `extra_types`, type arguments
  (#14579).

**Analysis flow.**
- **Analyse an expression once.** A second pass applies `$i++` twice and repeats issues; use
  `NodeDataProvider::markEvaluated()` / `unmarkEvaluated()` or the context from before the
  condition (#12665, #12792, #13316).
- **New state on `Context` needs a rule for every construct:** copied into branches, merged back,
  invalidated — `if`, loops, `switch`, `try`/`catch`/`finally`, ternary, `match`, `&&`/`||`/`??`.
  A flag merged by only some of them cost round after round (#13693).
- **One problem, one issue.** Count the reports for a union receiver (`A|class-string<A>`,
  `mixed|object`), a read and write of one offset (`??=`, by-reference) and re-analysis; messages
  that differ per atomic defeat the dedupe of `IssueBuffer` (#12690, #12867, #14347).

**Environment.**
- The analysed PHP version is not the running one: don't take constant values, `==` semantics or
  reflection from the host (#13200, #14359, #14369), and version-gate a stub or rule that differs
  between versions (#12632, #13131).
- Paired and generated files: the callmap is used when an extension stub isn't loaded, so fix both
  (#15010); a newly stubbed function loses its dictionary flow entries (#14521);
  `PropertyMap.php` is generated from `ManualPropertyMap.php` (#14341).
- Code that runs per changed variable per variable in scope needs a cheap early exit and no array
  copies (#13344 made a release 2.3 % slower).
- The diff holds only the fix: no leftover hunks of abandoned attempts (#13745), unrelated
  refactors (#13005, #13355) or tests of other bugs (#13362). A new public method outside
  `Internal` becomes plugin API: mark it `@internal` or move it (#13344, #14352).

## 3. Tests

- **Put a new provider case next to its sibling cases, never at the top of the provider.**
  Parallel PRs adding there conflict with each other: 34 review comments on 30 PRs name that spot
  as the conflict (#14532, #14609, #14628).
- Every new case fails on master and pins the exact type, or the message / position.
- **Revert each `src` hunk alone: some test must go red** (#13713, #14330, #14563). Each changed
  arm gets its own assertion, positive and negated (#14431).
- The fixture tells the right answer from the likely wrong one: if resolving `parent` to the using
  class gives the same result, redeclare the member there (#15015).
- Never pin a wrong result: a valid case runs in PHP (#12994), and an asserted narrowing is true
  for every value of the input type (#12753, #12763).
- No byte offsets that move with CRLF line endings on Windows (#14569).
- `TestConfig` enables an extension whenever the code mentions one of its classes; the CLI needs it
  enabled. Cover the other path with `TestConfig::disableExtension()` (#14363, #15010).

## 4. Before pushing

- **Open a new PR only with `~/psalm-work/bin/ship.sh`** (usage at its top): it runs
  `other-pr.sh`, pushes to the fork and creates the PR as a draft (section 5). **No `gh pr create`** (nor `gh api` or
  another script opening a PR) without the user's explicit permission; this overrides AGENTS.md.
- **When the script exits non-zero, ask the user how to go on.** Show its output and what already
  happened; no retry, no manual steps instead, no edit of the script to get through.
- **After merging master, read `git diff origin/master -- src tests`:** a line both sides added is
  now there twice (#13123, #14628), a test is gone (#13005, #14453), a method is duplicated
  (#13293), a `@psalm-suppress` became unused (#14319).
- Title and description match the final diff; the title becomes the merge commit message. Re-check
  the Before block on fresh master (#13748, #14628).
- `Fixes #N` only when every snippet of the issue is fixed on the head; else `Refs #N` (#12628,
  #13313).

## 5. After pushing

- **A pull request is a draft until you judge it ready to merge** (user instruction, 2026-12-01).
  `ship.sh` opens it as a draft; when you push to a PR that is already ready, switch it back
  (`gh pr ready <n> --repo vimeo/psalm --undo`). Mark it ready (`gh pr ready <n> --repo vimeo/psalm`)
  only when all of these hold for the **current head**:
  1. CI is green except `label` (a failure that comes from a red master still blocks: wait for the
     fix, then re-run). A flaky test counts as green only when the same job passed on a head with the
     same code; say so in a PR comment;
  2. Bugbot found nothing new, or every finding is fixed or answered;
  3. no conflicts, the title and description match the diff, and every review point is handled.

  The perf workflow **skips drafts** (`.github/workflows/perf.yml`) and starts on
  `ready_for_review`: after marking ready, wait for the report and account for it (next item). An
  unwanted change in it sends the PR back to draft. For a change of shared analysis code, compare the
  local corpora first (`~/psalm-work/bin/corp.sh`).

  Report which PRs are still drafts and what each one waits for.
- **Account for every added and removed issue of the perf report**, which must be of the current
  head (#13316, #13707, #14439). A removed issue may be a lost detection (#14377). Put it in the
  PR's behaviour-change comment, or draft it for the user where posting isn't allowed.
- **Bugbot runs on request** (upstream skill `bugbot-review`: comment `bugbot review`, wait, repeat
  on each new head). A false positive wants a short reply in its thread (#14458); draft it for the
  user.
- **A suggested fix is a hypothesis.** Test it before applying: maintainers' suggestions have had
  gaps (#13707, #14340, #14480), and "fixing" a false Bugbot alarm added a false positive
  (#14560).

## 6. Comments on issues and pull requests

- **Every sentence is proven by a run before it is posted.** A cause, a "works with X" or an
  "is accepted" needs its own probe on the commit named in the comment: the output of the snippet
  alone proves only the status. Reading a cause off the output is a guess; either run the probe
  that shows it (a variant that removes the report, a trace, a debug print in the code path) or
  leave the sentence out (2026-11-29: a comment on #6754 said a return type was fine, the probe
  showed `InvalidArgument`; 30 status comments carried causes inferred from output only).
- Write the comment after the probes, from their output, never before. If a claim cannot be
  proven in the time there is, post the status alone and say what was not checked.

## 7. A reproducing issue is not finished with a status comment

- **When an issue still reproduces, find the cause before reporting.** Shrink the snippet, vary
  one thing at a time, put a debug print in the code path and name the function that decides. A
  table of variants is not a cause. Then fix it (PR) or say exactly where the fix would go and
  what stops it (a pinned test, a maintainer decision).
- **Never write "I did not look for the cause" in a report or a comment.** Looking is the job.
  If time really runs out, say what was already ruled out and what the next probe is, not that
  nothing was tried (2026-11-29: #11186 and #3629 were commented as "still reproduces" without
  a cause, and the user rejected that).
