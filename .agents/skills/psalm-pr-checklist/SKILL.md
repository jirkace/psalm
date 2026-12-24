---
name: psalm-pr-checklist
description: Use when picking a vimeo/psalm issue to work on, writing its fix or tests, before every push that opens or updates a pull request, and before applying a fix suggested by a reviewer or Bugbot.
---

# Checklist for vimeo/psalm pull requests

Distilled from the reviews of the user's PRs (orklah, alies-dev, psalm-bot, Bugbot; through
2026-12-13). Run the section that matches the step; every item that applies to the diff gets a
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
  - An author who fixes their own reports may have a PR minutes after filing, before the timeline
    links it: for #16492 the script said "free", and `ship.sh` found the author's draft #16495 only
    after the fix was written. For a fresh issue, list the open PRs of its author and compare titles.
- **Check your own open PRs for the same area before starting:** #16218 was already covered by the
  open #16092 it was found in (`grep` the issue notes for the function and the symptom), so no new
  branch was needed.
- **Search the user's own PRs** by the file and method you will touch, not only by issue number:
  eight PRs were closed as duplicates of other PRs of the same author (#13187 of #12693, #13083
  and #13369 of #12619, #12973 of #13195).
- **Make sure it is a bug we should fix:** the documented syntax doesn't already work (#14597),
  maintainers don't consider it intended (#12949, #14308), and the same approach wasn't refused
  before: `gh pr list --repo vimeo/psalm --state all --search "<symbol or stub>"` (#12627
  repeated the refused #6677).
- **Prefer the smallest fix at the place that reports the issue** over changing how far the analysis goes.
  Where Psalm stops on purpose (after a missing class the types have a hole), going on produces noise: #15445
  added ~2,000 corpus issues and was reduced to "don't report unused params when the analysis stopped"
  (maintainer, 2026-12-09). Check what the analyzer already returns (`analyze() === false`) before adding paths.
- **Before making Psalm report less or infer a wider type, grep `tests/` for the construct:** a
  case may pin the opposite on purpose. "PHP really does this" is not enough. #16246 (the whole
  bound, `null` included) broke a case of #16072, and #16092 (`1 == $object` kept as `1`) broke
  `preventWeakEqualityToObject`, pinned since 2018; both were reverted after CI went red.
- **`UnionTypeComparator::isContainedBy()` is Psalm's containment, not PHP's:** by default an `int` fits a
  `float` (`$allow_float_int_equality`). For a check that mirrors what PHP accepts (signature variance), pass
  `false` and add a case PHP rejects with a fatal error (#16508, Bugbot: `gc(float)` for `gc(int)`).
- **A behaviour a comment in the source explains is a decision, not a slip** (#16262:
  `Type::combineArrayWithWrite()` lets a nested write fill the other keys). Leave it to the
  maintainers.
- **Weigh how rare the input is against what the fix adds.** On 2026-12-07 orklah closed five fix PRs
  at once with "more complexity than this case is worth" (#15304 a params provider only for code
  analysed below PHP 8, #15563 a rule for the reflection classes, #15398 ~150 lines for a conditional
  return on an exotic type, #16095 magic-call targets across all callable dispatch, #15319 an extra
  callmap plus stub parsing; #16238 fixed the same issue smaller). A new provider, rule or cache for a
  rare input is a question for the issue first; a smaller fix that loses the exotic case is accepted.
- **After Psalm has reported the user's error on an expression, its type stays `mixed`**, not PHP's
  runtime result: Psalm doesn't strive to match PHP, further issues on it are noise, and `mixed` keeps
  them at a higher error level; PHPStan does the same (orklah closing #14312, which returned `null`).
- **A PR that adds a general mechanism** (disjoint shapes, overloads) gets a pass over the open issues
  of the area: run their snippets on the branch, add the fixed ones as tests with `Fixes`, and name
  the rest as follow-ups (orklah did the list for #15156: #10002, #5247, #10596, #8248).
- **A tests-only PR** is worth opening only when the tests close an issue by themselves (#12924).

## 2. The change

**The most repeated review remark:** the fix is right for the reported case but treats something
*conditional* as unconditional, which gives a false negative.

1. **Skipped path:** the right of `&&`, `||`, `?:`, `??`; a branch that is not taken. A fix that
   removes a false positive has a true-positive twin: put the guard on the other side of `&&` and run
   it on master. #16972 fixed `isset($this->p) && $debug` and lost `UninitializedProperty` and
   `PropertyNotSetInConstructor` for it; `$debug && isset($this->p)` still reported.
2. **Early exit:** `return`, `break`, `continue`, `throw`, `exit` in a branch (assignments or
   mutations on it don't reach the code after). A `finally` is also entered from a `yield` or
   `yield from` (a suspended generator that is destroyed) and from a `goto` out of the `try`
   (#16577: found by orklah, still open six days later).
3. **Alias or other spelling:** `self`/`static`/`parent`, a named class, a redeclared property, a
   trait alias, a class-string; `Foo::$bar` next to `$a->b` in var-id code (#12702); the nullsafe
   node next to the plain one, and `''`, `'0'`, `0.0`, `[]` next to `false`/`null` as falsy operands
   (#12995); `static|A` is legal PHP (#13131).
4. **Override:** the class (or an outer trait) overrides the method or property being followed.
5. **Invalidation:** a later write, `unset()`, an impure call, a reference, the offsets of the
   same variable.
6. **Call and declaration forms:** variadic, by-reference, first-class callable, trait, nested,
   named and unpacked arguments. Find an argument by parameter name, never by `getArgs()[N]`
   alone, and treat an unpacked one conservatively (#12634, #13005, #13691, #14454, #14601).
   `getArgs()` asserts `!isPartialFunctionApplication()`: a new `->getArgs()` on a call with a
   known name crashes on `$r->m(...)` and `$r->m(?)` (#16988).
8. **Nested and desugared forms:** a `match` with three arms or more and a chained `??` are
   nested ternaries; a ternary whose branch never completes returns early in `TernaryAnalyzer`; a
   `catch` passes only the assigned ids, `finally` the possibly assigned ones too. A fix for the
   outer two-branch merge misses all of them (#17111).
9. **The trait's storage is not the class's:** `MethodComparator` and `FunctionLikeAnalyzer` get the
   trait's storage for a method the trait brings, so a check of `deprecated`, `final` or the
   suppressions of the using class reads the trait (#16548).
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
| member order: `A\|B` and `B\|A` give the same verdict | #13709 |
| template whose bound has an intersection (`T&Stringable`); `hasTemplate()` sees the top level only | #14592, #14594, #16458 |
| an assertion in the then **and** the else branch, and as a docblock `assert-if-true` | #13365 |
| variance: invariant, covariant **and** contravariant; `template_covariants[$i]` is false for a contravariant template too, use `getTemplateVariance($i)` | #17595 |
| template intersected with templates (`T&U`): one bounded, one unbounded, both unbounded; a `mixed` bound can be null or false too | #15298 |

- **Decide per item, not from a union of all items:** the key types of every item of a literal joined
  into one union made an always-invalid key "possibly invalid" as soon as another item's key was valid
  (#16979). Likewise per atomic, from what each one certainly is: `Union::hasString()` doesn't see
  `get_class($x)` (`TDependentGetClass`), so "has no string" read a class-name pair as no class (#16201).
- **A change to how a common type is represented reaches `TypeCombiner`:** making native `Stringable`
  generic (`Stringable[impure]`) stopped it from absorbing subtypes, and `UriLike|Stringable|string`
  stayed wide across the Laravel corpus (#16667). Probe `A|SubOfA` in both orders.
- **A narrowed type keeps its link to the template it stands for:** narrowing `key-of<properties-of<T>>` by
  `=== 'id'` to a bare `'id'` made passing or returning it as `key-of<properties-of<T>>` an `InvalidArgument`,
  inside the `if` and after it (#18179, orklah). Test pass and return inside the branch, pass after it, and
  both branch orders (`=== x` / `!== x … else`): the combiner keeps the last atomic of a key, so a narrowed
  one may win unless the narrowings are joined.
- **Psalm doesn't narrow `instanceof $type` with a dynamic class:** `$existing instanceof $type` left
  `$existing` as `Atomic|null` and self-analysis reported `UndefinedPropertyFetch` (#18179). Spell out the
  pairs (`($a instanceof X && $b instanceof X) || (...)`).
- **A second syntax for the same write gives the plain write's result:** assert the alternative form and
  the plain form side by side in one case. A write through a reference under a nullable item kept the
  item's keys as required where `$a['x']['y'] = 5` gives `z?:` (#17237).
- A rebuilt type carries the right flags and parts: `from_docblock` (#14321 lost it, #14431 kept
  it where a fresh type belongs), `parent_nodes`, intersection `extra_types`, type arguments
  (#14579).

**Analysis flow.**
- **Analyse an expression once.** A second pass applies `$i++` twice and repeats issues; use
  `NodeDataProvider::markEvaluated()` / `unmarkEvaluated()` or the context from before the
  condition (#12665, #12792, #13316).
- **New state on `Context` needs a rule for every construct:** copied into branches, merged back,
  invalidated — `if`, loops, `switch`, `try`/`catch`/`finally`, ternary, `match`, `&&`/`||`/`??`.
  A flag merged by only some of them cost round after round (#13693: ten rounds, one construct each).
  Write the matrix first and a test per row. The rule orklah arrived at: the state ends where the value
  may change (assignment, by-reference pass, a mutation that resets the property's type), **not** on an
  assertion; it is merged as the intersection of the branches that reach the merge (the implicit
  `else`, `break` paths and nested loops included, not a counter shared by all contexts); a `break`
  that only leaves a `switch` is no jump out of the loop; the left side of `&&`/`||` and a read made
  in every branch stay.
- **Decide once, from what the loop doesn't change.** A predicate evaluated in the loop and again after
  it drifts (#13435: the by-ref handler ran twice); record the decision (the skipped offsets).
- **Don't give an existing flag a second meaning:** `TemplateResult::$readonly` meant "never write
  bounds", and reusing it as "another object" substituted the receiver's bindings into the caller's
  templates; add a field (#13425).
- **A new check that forces a `@var` or a cast into existing `src/` code is a false positive of the
  check** (#12633: `ImagickPixelColorReturnTypeProvider`); fix the check.
- **Unpacked arguments with optional keys:** the definite count is the required keys only, and optional
  ones must not advance `next_param_offset` (Bugbot four times: #14415, #15368, #16531, #16020).
- **Recursion through bounds or graphs needs a termination argument and a test that tries to break it:**
  eager type-variable propagation ran out of memory when an upper bound held a type variable itself
  (#16656, `Box`/`Pair` snippet); add a case where two values hold each other.
- **A taint removed by the value's type applies to every sink of that taint kind.** Check that all sinks
  sharing the kind want the same direction: a cap (`min($s, 5)`) is safe for a delay but is the attack
  for a curl speed limit, which shares `sleep` (#16959). A rule that only fits some sinks belongs where the
  argument meets the sink (`ArgumentAnalyzer::getArgumentTaints()`), not in `Union::getTaintsToRemove()`.
- **A reviewer's "optional" duplication remark comes back before merge:** when a new branch repeats the policy of
  its sibling (guards, constraint, bounds), extract one helper that both call and pass only what differs (#16560).
- **Guard every index and nullable result you add.** Bugbot's High findings are mostly this:
  `getStorage()` (#15447 twice, #16451, #14399), `vars_in_scope[$id]` (#15324), `vars_at_breaks` null
  without a jump (#14541), `getParams()[0]` of a closure without parameters (#15419), a callmap `[0]`
  before `?? []` (#15323), a second parse outside the `try` (#14565). For each new `[..]` or `->` in
  the diff, ask what is there for a missing class, an undefined function, a closure with no
  parameters, a loop without a jump.
- **Mirror the sibling when a function family has one provider per member:** `intval` next to the
  `(int)` cast analyzer (#14311), `date` next to `DateTimeFormat` (#16662), `array_walk_recursive` next
  to `array_walk`, `array_fill_keys`' unpack check order (#16245). When you move code into a helper,
  diff the moved lines: `$var_id = $fetch->var` was lost that way (#16779).
- **The PrettyPrinter doesn't know Psalm's own nodes.** Printing a user expression crashes on
  `PartialApplication` (`f(?)`, `php_version` 8.6); extend the printer, never catch `Error` (#12901).
- **A change in `TypeParser`/`ParseTreeCreator`:** re-probe the syntax that was valid before: `callable()`,
  `callable(int=, ...)`, `type= &$name`, a shape ending in `...list<V>` (#15412, #16736, #14597).
- **One problem, one issue.** Count the reports for a union receiver (`A|class-string<A>`,
  `mixed|object`), a read and write of one offset (`??=`, by-reference) and re-analysis; messages
  that differ per atomic defeat the dedupe of `IssueBuffer` (#12690, #12867, #14347).

**Environment.**
- **Moving code to another PHP version changes what is reserved and what is gated:** reading stubs as the
  newest version turned `class Match` into a parse error (fall back to the analysed version), and every
  `analysis_php_version_id` gate must be checked: syntax gates follow the new version, checks of the
  analysed code stay (#16610).
- The analysed PHP version is not the running one: don't take constant values, `==` semantics or
  reflection from the host (#13200, #14359, #14369), and version-gate a stub or rule that differs
  between versions (#12632, #13131).
- Paired and generated files: the callmap is used when an extension stub isn't loaded, so fix both
  (#15010); a newly stubbed function loses its dictionary flow entries (#14521);
  `PropertyMap.php` is generated from `ManualPropertyMap.php` (#14341).
- Code that runs per changed variable per variable in scope needs a cheap early exit and no array
  copies (#13344 made a release 2.3 % slower).
- A type recorded after a write must stay true for objects that aren't new: recording `$p->a = 1`
  on a `stdClass` parameter as `object{a:1}&stdClass` made `get_object_vars($p)` exact (#18308,
  `callGivenAnObjectIsNotRemembered`). `Union::$reference_free` tells a `new` object from a
  parameter or a returned one. Grep the tests for every reader of the type you change
  (`get_object_vars`, `property_exists`, `foreach` over an object, casts), not only the issue names.
- Flags of a `Union` (`has_mutations`, `reference_free`, …) don't survive reconciliation: a
  memoized `$o->m()` narrowed by `if` has `has_mutations` back to `true`. Decide from the receiver's
  type, not from such a flag (#18311).
- `Context::forgetMethodResultsDependingOn()` runs for every assignment, a plain `$x = …` included:
  anything added there must check that the written id has `->` (#18311 first wiped memoized results
  on each local assignment and selfan lost a narrowing in `ConcatAnalyzer`).
- A project class named like a builtin one (`Normalizer` without intl) must not get call-map data:
  each `InternalCallMapHandler::inCallMap()` use for a method needs `!$class_storage->user_defined`
  (#18312).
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
- **An existing test whose expectation you must change to a wider type is a precision regression**
  (`'test'|123` became wider in `ClosureTest`, #13215: "shouldn't change"). Change the code. A new
  expectation must also be true: Bugbot caught `'b'|1` where the snippet assigns `"s"` (#14898), an
  assertion on a variable the snippet never assigns (#16147) and invalid fixtures that fail for another
  reason than the one tested (#16584).
- Never pin a wrong result: a valid case runs in PHP (#12994), and an asserted narrowing is true
  for every value of the input type (#12753, #12763).
- A test method that repeats a provider case, or an `assertCount` that depends on unrelated issues, goes
  (#13293). A case whose first issue is one master already reports pins nothing: use a snippet where
  the first issue is the new one.
- No byte offsets that move with CRLF line endings on Windows (#14569).
- `TestConfig` enables an extension whenever the code mentions one of its classes; the CLI needs it
  enabled. Cover the other path with `TestConfig::disableExtension()` (#14363, #15010).

## 4. Before pushing

- **Open a new PR only with `~/psalm-work/bin/ship.sh`** (usage at its top): it runs
  `other-pr.sh`, pushes to the fork and opens the PR ready for review (section 5). **No `gh pr create`** (nor `gh api` or
  another script opening a PR) without the user's explicit permission; this overrides AGENTS.md.
- **When the script exits non-zero, ask the user how to go on.** Show its output and what already
  happened; no retry, no manual steps instead, no edit of the script to get through.
- **After merging master, read `git diff origin/master -- src tests`:** a line both sides added is
  now there twice (#13123, #14628), a test is gone (#13005, #14453), a method is duplicated
  (#13293), a `@psalm-suppress` became unused (#14319).
  Keeping both sides of a provider conflict also duplicates an entry identical on both sides that git
  put in both halves (#18159: `negatedConditionalReturnType` twice; `php -l` passes, PHP keeps the
  last). `keepboth.py` reports `DUPLICATE`; by hand: `grep -oE "^            '[^']+' => \[" f | sort | uniq -d`.
- Title and description match the final diff; the title becomes the merge commit message. Re-check
  the Before block on fresh master (#13748, #14628).
  Master may have fixed exactly the example while the PR's test still fails there for other lines:
  #16309 fixed the `= null` callback of #15449's description, the variant without the default was
  left. Run the Before snippet itself on master after each merge of it.
- **`ComplexMethod` on a method the merge pushed over the limit:** move the whole decision into a
  helper, so the big method keeps one call. A helper for a part of the condition made the graph
  larger (#15449: 203, then 206, then under the limit).
- `Fixes #N` only when every snippet of the issue is fixed on the head; else `Refs #N` (#12628,
  #13313).

## 5. After pushing

- **Open pull requests ready for review, never as draft** (orklah's request, 2026-12-04): the perf
  report (`.github/workflows/perf.yml`) and Bugbot don't run on drafts, and a maintainer reads a
  draft as "don't review". So do the checks of section 4 before opening. A PR that is still a draft
  gets `gh pr ready <n> --repo vimeo/psalm` once it has no conflict. After opening, wait for CI,
  Bugbot and the perf report; for a change of shared analysis code compare the local corpora before
  opening (`~/psalm-work/bin/corp.sh`).
- **"Ready to merge, but it conflicts" is the first item of the day** (ten such comments in
  2026-11-14..25: #12609, #12690, #14318, #14359, #14365, #14419, #14439, #14609): orklah merges the
  moment CI is green, and the conflict is usually a provider case added at the same place. Merge
  master, keep both sides, check the key sets, push, `@orklah`.
- **A CI failure on one OS: read the failing log before changing test infrastructure.** For #15156 a
  plausible cause (`tempnam()` on Windows) led to edits in five end-to-end test files that broke three
  other classes; the log showed one class sharing a directory, and orklah asked to revert them.
- **Compare with master through a merge, not the bare head:** a head whose base is days old shows
  master's own changes as the PR's (#17237: a `MixedArgument` from master's newer `isset && is_array`
  narrowing; #17229 likewise). `bin/mergeprobe.sh <n>` gives the merged state.
- **A local corpus is a subset of the perf report's:** "Drupal unchanged" on the local corpus was wrong
  for #17237 because `views/src/Hook` isn't in it. Run the reported file with a config that has it in
  `projectFiles` and the rest as `extraFiles` before writing "unchanged", and explain every line.
- **Account for every added and removed issue of the perf report**, which must be of the current
  head (#13316, #13707, #14439). A removed issue may be a lost detection (#14377). Put it in the
  PR's behaviour-change comment, or draft it for the user where posting isn't allowed.
- **Bugbot runs on request** (upstream skill `bugbot-review`: comment `bugbot review`, wait, repeat
  on each new head). A false positive wants a short reply in its thread (#14458); draft it for the
  user.
- **A Bugbot finding handled in another issue or PR gets a reply in its thread** (user rule
  2026-12-21, #17879): as soon as the other issue/PR exists, reply with its link, why it isn't fixed
  in this PR and the evidence (e.g. master's direct calls behave the same). Don't resolve the thread.
- **orklah rebases my branches himself** (force push, #18153, #18159): before editing, fetch the fork
  branch; if it diverged from the local one, `git range-diff <old base>..HEAD <new base>..FETCH_HEAD`, and
  when every patch is `=`, `git reset --keep FETCH_HEAD`. Never push the old history over his.
- **A perf "regressed" is read per stage** (`<project>.profile.json`, `stages[]` wall and
  `php_peak_bytes`, `taint.resolver_rounds`): for #17709 the whole +7.5 % of drupal memory was the taint
  stage (130 → 146 resolver rounds). Then bisect by reverting one group of the PR's `src` files at a
  time (`git diff base HEAD -- <files> > p; git apply -R p`, run, `git apply p`) on the CI corpus
  (`corpora/drupal-ci` = the ref CI uses; `corpora/drupal` is older and showed no difference).
- **A perf report's `Taint −N` is not lost detections by itself:** compare the sink sets
  `(type, file, line)` of `<project>.issues.json` in `base/` and `head/` of the run's artifacts. On #17709
  symfony's −72 were other routes to the same 563 sinks, none lost.
- **Read my own PR comments before investigating a red check:** on #17709 I bisected the perf cost a
  second time, with the same result as my comment of two days before.
- **Every comment of orklah or Bugbot is examined, not just followed: is it the right way?** Check the
  suggestion against a probe, against master's tests and against the size of the diff it asks for, and
  look at the series of rounds as a whole. If it leads the wrong way, say so with the evidence (a run, the
  corpus count) instead of implementing it. orklah wants that: on #15445 nine rounds of his review added
  ~2,000 corpus issues; after I raised it he wrote "Thanks for the heads up, the review was leading you
  to the wrong way" and reduced the PR to one check. His own suggested rule was wrong in #15339 ("my
  mistake") and his Windows diagnosis in #15156 ("tempnam() was a wrong lead").
- **A suggested fix is a hypothesis.** Test it before applying: maintainers' suggestions have had
  gaps (#13707, #14340, #14480), and "fixing" a false Bugbot alarm added a false positive
  (#14560).

- **Helper scripts you ship** (`status.sh`, #15623, Bugbot): a failed `gh` call is not "pending"; a
  `--wait` loop needs a timeout and must leave on a failing call.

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
