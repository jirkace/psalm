---
name: routine-pr-comments
description: Use when running the recurring routine that checks the user's own open vimeo/psalm pull requests for new comments or review threads from Bugbot or from maintainers, or when asked to "check PR comments", "check bugbot", "zkontroluj komentáře v mých PR".
---

# Routine: Bugbot and maintainer comments in my open PRs

Goal: no unresolved bot finding and no unanswered maintainer comment on the user's open
PRs (author `jirkace`). Work in the main session, no subagents.

## 1. Collect unresolved feedback

**List limit:** the user has 300+ open PRs and `gh pr list` silently stops at `--limit`
(a run with `--limit 200` handled 200 of 323). Use `--limit 500` and compare the number of rows
with `gh api 'search/issues?q=repo:vimeo/psalm+is:pr+is:open+author:jirkace&per_page=1' --jq .total_count`;
if they differ, raise the limit before acting. Say the total in the report.

```bash
gh pr list --repo vimeo/psalm --author @me --state open --limit 500 --json number,title,headRefOid
```

For each PR, review threads (resolved state is only available via GraphQL):

```bash
gh api graphql -f query='
query($n:Int!){repository(owner:"vimeo",name:"psalm"){pullRequest(number:$n){
  reviewThreads(first:100){nodes{id isResolved isOutdated path line
    comments(first:20){nodes{author{login} body createdAt url}}}}
  reviews(first:50){nodes{author{login} state body submittedAt}}
  comments(first:100){nodes{author{login} body createdAt url}}}}}' -F n=<n>
```

Relevant items:
- unresolved threads (`isResolved == false`), including outdated ones;
- bot findings: authors like `cursor` / `cursor[bot]` (Bugbot), `coderabbitai`, other `[bot]`;
- maintainer comments or `CHANGES_REQUESTED` reviews: any human author other than
  `jirkace`, and issue-level comments newer than the user's last reply/commit;
- `psalm-bot` posts automated maintainer reviews as an ordinary user: its **Blocking** and
  **Should fix** findings are change requests, also in an `APPROVED` or `COMMENTED` review;
- ignore the user's own comments and pure CI/status bots (codecov, labeler).

Dedupe against the PR head: a finding on an outdated line may already be fixed.

**A review older than the last push is not handled until each of its points is checked on the head.**
Split a `CHANGES_REQUESTED` review into its points (numbered items, "smaller points", "while there"),
run every snippet on the current head and find the test that pins it. A push that only merged master
covers no code point. #16577 lost orklah's `yield`/`goto` point and #17237 his "smaller point" for days
because the review was older than the last push (audit of 38 PRs, 2026-12-19).

## 2. Handle Bugbot / bot findings (auto-fix)

1. Read the finding and the code at the PR head; verify it is real (reproduce with a
   single test case when it is behavioural, and check what PHP itself does: "fixing" a false
   alarm added a false positive, #14560).
2. Fix the root cause in a scratch worktree `~/psalm-work/pr-<n>`, mirroring sibling guards
   and other call sites of the same mistake; add a test case for the finding that fails
   before and passes after.
3. Single test cases only, never suites. Commit, plain `git push` to the fork remote
   (`git_origin_jirkace`), never `origin`, never `--force` (only the rebase procedure may force, with a lease). No `Claude-Session:` trailer.
4. If the finding is wrong, do not change code; say why in the report.
5. After the push, resolve the bot thread (GraphQL `resolveReviewThread`) only when it
   is fixed or clearly a false positive; for a false positive also put a short reply in the
   report, maintainers expect one (#14458).
6. Request the next Bugbot round on the new head (upstream skill `bugbot-review`).

## 3. Handle maintainer comments (conservative)

- A request to rebase: do it with the rebase procedure of skill `routine-pr-conflicts`
  (section 2b, includes `--force-with-lease`), even when the PR has no conflict.
- A concrete, unambiguous change request (rename, add a test, fix a typo): first examine it as
  in `psalm-pr-checklist` section 5 (probe, master's tests, size of the diff it asks for). If it
  holds, implement it, push as above, and put a proposed one-line reply in the report. If it
  leads the wrong way, do not implement it: put the evidence and a proposed reply in the report.
- Questions, design disagreements, or anything needing a decision: do not act and do not
  reply. Quote the comment with its URL in the report for the user.
- Never post replies, resolve human threads, or request re-review without the user's
  go-ahead; those are outward-facing.

## 4. Report

Per PR: nothing new / bot findings fixed (commit, thread) / bot finding rejected (why) /
maintainer comment: done or needs the user (quote + URL). After pushes, CI restarts:
`routine-pr-ci` covers what follows.

## 5. Learn from the comments (standing instruction of the user)

Every maintainer or reviewer comment on any of the user's PRs, handled or not, is feedback on
how the PRs are written. After handling a batch, add each lesson that applies beyond the one
PR to the list below (one line, the rule first, the case in brackets), and drop or merge
entries that turn out wrong or duplicate. A lesson that applies to most PRs, or that comes up
again, belongs in skill `psalm-pr-checklist` instead (the one loaded before a push): move it
there. Do this without being asked again, also when the user only pastes comment links. Also
check the descriptions of the PRs you touched: no AI attribution line (`🤖 Generated with ...`,
session link), title and text match the final behaviour.

Case lessons so far (maintainers `orklah`, `alies-dev`; Nov 2026):

- **The perf report is the reviewers' test suite.** They read its issue diff by (type, file,
  message) for symfony, laravel and doctrine. Before pushing, ask which real code shape a
  change turns into a new diagnostic. A new message on an old issue is also "new" there, so
  compare with master before calling something a regression or not (#12675 `LokaliseProvider`).
- **When a reconciler or check turns something into "impossible", be conservative.** Only
  code Psalm analyses proves a fact: stubs, reflected builtin classes and
  `MethodExistenceProvider` can be wrong at runtime (`method_exists($memcached,
  'setSaslAuthData')`, #12730).
- **Read the whole issue thread for a maintainer's design verdict before designing**, and
  re-read it when a reviewer says the fix contradicts it (weirdan in #9536: `@psalm-type`
  must not capture class templates, so report `InvalidDocblock` with and without a
  namespace, #12734). A fix that makes the error vanish may be the wrong fix.
- **A new atomic type in a union has to be handled where unions are consumed:** an extra
  member kept in a union (the class itself next to its `@psalm-inheritors`) skips branches
  that assumed it was absent (direct hit hides subtype elimination, #12713); an emptied
  union must become `never` explicitly or be pinned by a test (#12718).
- **Compare types by `getId()`, not by location or object identity**, when deciding that two
  checks are redundant (docblock vs native type, #12703).
- **Per-node state in the AST survives re-analysis** (traits are analysed once per using
  class, loops and templates re-run nodes): reset attributes you set at the start of the
  analyzer that owns the node (#12753).
- **Never overwrite a type that two consumers need.** If template inference needs the
  callable form and the containment check needs the original, keep the original (node
  attribute) and fall back to it in the check (#12755). Params, templates and the return type
  of a closure must come from the same method (#13108).
- **A stricter check goes behind a flag and its own issue type, not `return false`.**
  When it flags a common working pattern, use a flag on
  `TypeComparisonResult` and its own issue type, so it does not change overload resolution or
  conditional return types (#13290, orklah and alies-dev).
- **Fix the sibling sites in the same PR when it is cheap** (dynamic-name first-class
  callables had the same bug as the plain ones, #13108); otherwise name the follow-up.
- **Tests:** pin the exact result (`'$a===' => 'list<int>'`, `'$f===' => 'Closure(...)'`,
  `error_message` with `file:line:col`); a case that passes on the base is a guard and the
  comment says so; put it where its siblings live (`ClosureTest` for first-class
  callables); leave out `php_version`/`strict_types` that are not needed; touch no unrelated
  whitespace; test the shapes a reviewer lists (both orders, two classes using one trait,
  `array-key`/`scalar` members, not only the reported one).
- **Say what you could not reproduce.** If a requested edge case shows no observable
  difference (#12753), add the fix and a guard test and write plainly that it is a guard.
- **Compare against the PR's own base.** For a perf-report regression run the pinned project
  on the merge-base commit (or the parent the last merge brought in), never on the main
  checkout, which may be behind master (a dozen unrelated lines drifted in once). Run the
  whole corpus: a file-subset run misses classes that other files declare, and traits are
  analysed through their users. Lines that differ between two runs of the same code (trait
  re-analysis order, the vendor tree) are noise; say so instead of chasing them.
- **A combine or merge of types has to ignore `mixed`.** Joining a new part with an existing
  `mixed` makes everything mixed and cascades into new diagnostics (enum `->value` next to a
  mixed receiver part, #12744); the part that is mixed already has its own diagnostic.
- **Synthetic nodes need a marker.** When the analyzer builds a fake call (the constructor
  call of the property initialization check), a new rule for real calls must be told it
  isn't one, or it silently stops the analysis (`PropertyNotSetInConstructor`, #12767).
- **A template belongs to the type that declares it.** The template of a `class-string-map`
  is the map's, not the call's: don't bind it with the call's (#12818); a method's closure
  takes params, templates and return type from one method (#13108).
- **Narrowing to a generic class keeps its type arguments.** `iterable<K, V> instanceof
  Generator` is `Generator<K, V, ...>`, not an intersection whose unparameterised part
  yields `mixed` in a foreach (#12773); enums are never `Traversable`.
- **Evaluate the iterated expression of a `foreach` once**, before anything is assigned; a
  second assignment must not analyse it again (#12792).
- **Check what you push.** Chain `phpunit && phpcs && self-analysis && git commit && git push`
  with `&&` or inspect each result first: a guard test with a truncated expected message was
  pushed once because the push ran after a failing test. Read the exact emitted message
  (`Failed asserting ... was emitted` prints it) before pinning it.
- **Label what you did not verify.** A reason you inferred (why a line is new, why a dedupe
  happens) goes into the comment as "my reading, not verified", or you verify it first;
  patch comments that stated a guess as a fact (`gh api -X PATCH .../issues/comments/<id>`).
  Never leave a placeholder in a posted comment.
- **A PR that master already contains is superseded.** After merging master, if
  `git diff origin/master -- src` is empty, say so and leave the close/merge decision to the
  maintainers (#12836).
- **Resolve conflicts in big provider files by taking master's file and re-inserting your
  entries** programmatically (extract by entry name, insert next to the sibling cases, not at
  the start of the provider), then check that the diff to master only adds lines (#12767).
- **A new diagnostic can be the twin of one the base already has.** Before changing code for a
  "new false positive", look for the sibling construct in the base output (the getter next
  to the one the PR touched, #12818): if the base reports the same issue there, the PR only
  made the types precise enough to report both, and the answer is the comparison, not a
  workaround.
- **An intentional uninitialised state shows in the code.** A typed property the class checks
  with `isset($this->p)` is allowed to stay unset on an early constructor `return`
  (#13085); a `finally` runs on every return through it, so its `$this->` assignments belong
  to the exit states. A token check in a docblock type has to know the grammar around the
  token: `array{T: int}` has a key `T`, not a template reference (#12734).
- **Trait before parent.** Populating a class imports traits before the parent, so anything
  that stands in for a missing member (the empty constructor) hides the trait's member and
  must be removed before the trait import (#13084).
- **Before "can't reproduce", vary the edit, not only the snippet.** A reply that said the
  language server shows no stale diagnostics was wrong because the test replaced a line
  instead of deleting it (#10689); the reporter, a maintainer and a reviewer had it right.
  Use the recipe in skill `psalm-repro` (section on the language server). A comment that
  only repeats a generic request ("share your version") is noise; and a comment written
  by the assistant must say what it ran and what it did not cover.
- **A check on a type has to look through template params.** `Atomic::isIterable()` (and
  similar `is*()` helpers) is false for a `TTemplateParam` whatever its bound: replace it by
  the atomics of its bound, recursively, and let an unbounded template (`as mixed`) pass
  like `mixed` does (#13127).
- **Control flow that leaves more than one level is recorded on the innermost scope only.**
  `break 2`/`continue 2` in a nested loop or switch is on the nested loop scope, so a guard
  that reads `loop_scope->final_actions` misses it; scan the AST with a depth counter
  (closures and classes excluded) (#13205).
- **A heuristic exemption has to be narrow enough to name its evidence.** "The class calls
  `isset($this->p)` somewhere" hid genuine uninitialised properties; "every read outside
  the constructor is under an `isset` of it, and the property is private" is checkable and
  was accepted in spirit (#13085). Say what the exemption does not cover (traits).
- **Do not add a negation on top of one that already exists.** The polarity flag passed down
  a reconciliation and an explicit `getNegation()` of the assertions did the same job; doing
  both gave `$a: true` where the condition is false (#13124). When you introduce an explicit
  negation, find the flag or the second pass that used to stand in for it.
- **"Narrower on master" can be unsound.** Before restoring a type that was narrower on the
  base, run the reduced shape on the base: master's `bool|resource` came from applying an
  assertion with the wrong polarity (`$x: null` in the else of `null === $x`), losing the
  other members. Show it in the reply instead of reintroducing the mistake.
- **A union with `mixed` is `mixed`.** A new message for the same location (`mixed|array`
  instead of `mixed`) is a new issue in the perf diff; collapse it (#13177).
- **A finding that is real in the real project needs its baseline.** A true positive in the
  `test-with-real-projects` project (PHPUnit) turns that CI check red until the baseline in
  `psalm/endtoend-test-phpunit` is updated; say so in the PR and offer the baseline PR
  (#13085, as for #13229).
- **Find members by the effective method, not by name.** Code that scans class and trait
  statements for a method name must analyze only what PHP calls: resolve the *called* name (it
  may be an alias) with `getDeclaringMethodId()` for the analysed class, skip a trait method the
  class or an outer trait overrides, and read maps such as `trait_visibility_map` from the class
  the alias appears in. (#12673 nested traits, #13319 aliases: both false negatives of one loop)
- **A variadic parameter stands for every parameter it covers.** Compare each covered parameter
  with it (type, by-reference), never skip it; its name is exempt. (#13095)
- **Don't widen an invalid input to hide it.** Mapping what PHP rejects (an object or array as
  an `array_column` index) to `array-key` silences a real `TypeError`: report it and leave the
  invalid part out of the type. (#13313)
- **Compare type arguments with the comparator, not containment.** `GenericTypeComparator`
  respects the declared variance; `isContainedBy` per argument treats every template as
  covariant. (#12955)
- **Separating two expressions needs alias-aware invalidation.** If `static::$x` and `self::$x`
  stop sharing an id, a write through one must invalidate what is known of the other. (#13364)
- **A fix that drops an assignment's type must keep it where the condition is true**, also in
  nested `&&`/`||`; add a regression test with the nesting. (#13361)
- **`self` in a closure is its scope, not the caller's class.** Test it across classes (a
  closure from a trait used by A, called from B). (#13301)
- **`Fixes #N` only when the diff fixes that issue's symptom**; read the issue again before
  keeping the keyword. (#13313)
- **Negative tests assert the message**, not just the issue name (`expects Walker`). (#13301)
- **Run the sibling cases of the area, one by one, before pushing an analyzer change.** Two of
  my own pushes were red in CI only because an existing case of the same test file broke
  (`assignmentInBranchOfOr`, a `strtolower(null)` in a plugin analysed with the project). Script
  it: take the case names with the shared prefix from the provider, run each with `--filter
  '@name'`, and print only the failures; also run self-analysis for `examples/` code.
- **Narrow, never widen, what an earlier pass already set.** When a second pass overrides the
  type of a variable in a context (the body of an `if`), apply it only if it is contained by
  the current type, or it erases the narrowing the first pass made (`instanceof` on an assigned
  variable). Keep one state per assignment node, not per variable. (#13361)
- **A fallback must be conservative.** Code that models some expression kinds and falls back
  for the rest (a visitor that collects assignments, a state walker) must treat what it cannot
  model as "may not run", not "runs". Wrap the PR's own regression case in `== true`, a cast,
  `match`, `??`, `?->` and run it. (#13361)
- **Collect a fact where the path is known, not where the fact is created.** Gathering
  assignments at the assignment also gathered those of branches that later `return` (#13122);
  collecting them at the `throw`, from the context of that path, is exact. Likewise a context
  entry (`$foo->bar`) exists after a plain read or after an `if`, so it is no proof that a
  condition held: store the narrowing together with what it narrowed from (#13409).
- **Invalidation events to test for every stored narrowing:** `unset`, assignment of the
  member, reassignment of the parent, end of the branch, early return, a call that forgets
  properties (`rememberPropertyAssignmentsAfterCall="false"`; by default Psalm remembers).
- **Before pushing, diff the test file against master and read every removed or moved line.**
  Five reviews of one batch complained about the same churn (`nonFinalClassCanBeIdenticalToIterable`
  and other neighbours moved or re-added): my conflict-resolution and "keep both" scripts reorder
  provider entries. `git diff origin/master -- tests | grep '^-'` must show only what the PR
  meant to change.
- **Every new case must fail on master, and a valid case needs real assertions.** Reviewers ran
  each case on master: cases that pass there "pin nothing" (`'assertions' => []`, a case on a
  shape another PR already fixed, an `is empty` case after the semantics changed). Run each new case
  against master's `src` and drop or rewrite those that pass; keep a passing one only as a named guard.
- **Fix the other entry points of the same root cause, then list the limits.** A review lists
  siblings that still fail: `elseif` next to `if` and ternary, the string form next to the array
  form, `canBeIdentical` next to `canExpressionTypesBeIdentical`, `switch`/`foreach` next to the
  ternary, `&&` next to `||`, `callable(int &...$i)` next to `callable(int &$i)`. Grep for every
  caller of the changed helper and every analyzer that builds the same context; what stays
  unfixed goes into a test that pins the limit.
- **A cleared or dropped clause is sound only for a single clause.** Dropping whole clauses of
  the left of `||` is wrong when the left is a conjunction; collecting assigned variables must
  skip closure and arrow-function bodies. Test the CNF with `(A && B) || C` shapes.
- **A flag set for one operand must not be stored in the scope.** Making a type possibly
  undefined for an `isset()` operand leaked into `vars_in_scope` and changed later reads (#13286);
  a rebuilt body type changed the type after a plain `if ($x = f())` (#13361). Probe: use the
  variable after the construct, with no `&&`/`||`.
- **Descriptions go stale and `Fixes #N` must be true.** Re-read the description against the
  final behaviour (`never` vs `empty`), add `Fixes` for every issue the rule really fixes, and use
  `Related to` when only part of an old issue is fixed. Close a PR when master fixed it, with the
  three cases run against master as evidence (#13204).
- **Hot analyzers:** no allocation per iteration (`Type::getNonFalsyString()` in a loop, a
  `PrettyPrinter` per assignment, `clone $context` when nothing was assigned); hoist or guard.
  A message that embeds printed code must be one line.
- **A reused worktree is stale until reset.** `git worktree add` fails when `psalm-work/c<n>`
  exists, and the old checkout can be behind the fork branch (orklah merges master into PR
  branches; my push of #13433 was rejected). Always `git fetch git_origin_jirkace <branch>`, then
  `git checkout -B <branch> git_origin_jirkace/<branch>` (not `FETCH_HEAD`, which is per
  worktree) and check `git log HEAD..git_origin_jirkace/<branch>` before editing. If a push is
  rejected after the comment was posted, merge the maintainer's commit, push, and correct the
  comment.
- **Verify a claim in a posted comment before posting it.** A guessed issue name in a comment
  (`Risky...` instead of `PossiblyUndefinedMethod`) had to be patched; run the snippet first.
- **Dropping part of a formula is unsound for its negation.** Removing some clauses of the left of
  `||` made the else branch stronger than the truth; drop all or none. Test `(A && B) || C` shapes.
- **Do not alias an expression onto another's variable id.** Giving `$a?->b` the id of `$a->b`
  made every assertion on it (`=== null`, `!isset`) narrow `$a->b->value` while `$a->b` stayed
  nullable. Add the property assertion only in the polarity where its receivers are known too.
  A check that re-validates the receiver on every known property also re-reports repeated plain
  fetches (Psalm's own `DiagnosticTest`), so run the single self-analysis before choosing.
- **A branch context starts as a copy of the outer one.** `assigned_var_ids` in it contains what the
  outer scope assigned earlier (a test with `$a = 1;` on top): compare with the outer value before
  concluding "assigned in this branch".
- **Probe in the test harness shape, not only on a function parameter.** A global-scope test
  (`$a = 1;` then the construct) took a different path from a parameter in the CLI probe; and
  `check-type-exact` compares loosely, so pin a type change with an `assertions` id (global scope)
  or a side-effect issue.
- **`git cherry-pick --abort` also undoes the picks that already succeeded in the sequence.** Resolve
  and `--continue` one pick at a time, and apply the rest as patches (`git diff A B -- files | git apply -3`).
- **When a comment's fix would need a direction the maintainers have not settled, post one
  question comment naming the options** (split / new issue name and level / scope), and wait.
- **Audit of my stale PRs (what maintainers would flag), in this order:**
  1. *Static checks from the diff and commits* (`gh api pulls/N`, `.../commits`, the `.diff` media
     type): `@psalm-suppress` added in `src/`, baseline entries added, `issueHandlers`/`ignoreFiles`,
     `/` in test paths, several tags on one docblock line, moved or duplicated provider keys,
     `phpcs` and `php -l` on the changed files (check the head out in one scratch worktree). Moved
     lines show up as added: compare with the removed ones before calling it a violation.
     `###` headings in a description are allowed for several bugs, and a docs-only PR needs no
     PHP example.
  2. *Does each new case pin the change?* Put the PR's test files into a worktree at `origin/master`
     (`git show <head>:<test file>`, `mkdir -p` for new folders) and run every added provider key
     with `--filter '@<key>'` and every added test method with `--filter '<method>$'`, one at a
     time. Cases that pass there are guards; a PR whose cases all pass is a candidate for closing.
  3. *No-op or tests-only PR:* `git merge-tree --write-tree origin/master <head>`; an empty diff of
     that tree against `origin/master` means the PR changes nothing (close it with that as the
     evidence), a diff of test files only means the code is already in master and only the tests
     would be added (do not close: ask).
  4. *Closing as superseded needs the cases that passed on the current master by name*, plus what
     was not checked (which commit fixed it, whether the PR's code is better). Rerun on a freshly
     fetched master right before closing.
  5. *Then look at the linked issues* (`Fixes`/`Refs`, `gh api issues/N`): for an open one run its
     original snippets on master with the strict config of `psalm-contribute` section 7d and post
     the "no longer reproduces" comment with commit, PHP version, config and real output; never
     close the issue, and never write a reason that was not seen in the output.
- **A flag on a shared storage cannot hold per-class state.** A trait method's `MethodStorage`
  is one object for every class using the trait, so "this method inherits the parent's docblock"
  (or anything else that depends on the using class) belongs on the *class* storage
  (`documenting_method_ids`), filled in the `Populator` for the methods the class takes from the
  trait, and read through the called class. A comparator guard that special-cases `is_trait` is
  the symptom-level version of this and hides real errors (a `: int` implementation, two
  interfaces documenting one method).
- **Ground truth for a behaviour is the same code written in the class.** For each case a
  reviewer lists, write the in-class equivalent in the probe project and run it on master; the
  fix is right when the new variant matches it, including where it reports nothing. Do not assume
  the old (shared) variant's issue was correct.
- **A review's "third copy" is part of the fix:** when the extracted helper has a sibling copy
  elsewhere (`CallAnalyzer` next to `AssertionFinder`), make the helper public and delete the
  copy, then fix a bug the dedupe exposes (`str_replace` of the index replacing every copy of
  it) in the one place, with a case for each entry point. Change the helper's parameters so every
  caller fits (`$args` instead of `$expr->getArgs()`), and let it explode the id itself rather
  than take four values derived from one string.
- **Probe docblocks one tag per line**, as in tests: `/** @param T $s @return T */` silently
  drops the second tag and makes the probe pass on master for the wrong reason. Put the
  scratch classes of unrelated cases in separate files or projects (`DuplicateClass`).
- **Look for an existing flag before adding a state to the scope.** A property marked
  `possibly_undefined` leaked into every consumer of `vars_in_scope` (array append, `.=`);
  `Union::ignore_isset` already meant "isset on this is a real question" and is only read by the
  isset reconcilers. A marker that has to be cleared by each reader is the wrong marker.
- **A fix that drops information must be checked against the idioms the dropped part serves.**
  `A || ($v = f())`: the positive clause is sound as it is (where `A` is the true disjunct the right
  side never ran); only the negation mixes a claim about the old value with one about the new one,
  and the else/ternary context starts from the union of both. Before filtering clauses, probe the
  common idioms (`$s === null || ($s = trim($s)) === ''` in `if`/`else`, in a ternary, `&&` chains)
  and the precision of the true branch, in a probe project against master.
- **When no local fix keeps both, say so and ask for the direction** (narrow the PR, or fix where
  the contexts are built) instead of pushing a version that regresses the idiom.
- **Repro snippets with a reviewer's exact shapes:** a `final` class or `#[Override]` the snippet
  lacks changes the issues (`ClassMustBeFinal`, `MissingOverrideAttribute`); filter them out of the
  probe output rather than editing the snippet.
- **A merge that is textually clean is not a merge that works.** Merging master into 180 PRs
  with `merge-tree` + `commit-tree` produced a dropped `use` (master removed an unused import, the
  PR used it), duplicate issue shortcodes (two PRs and master all took 374), a stale expectation
  (master changed how a type prints) and cases of master that the PR's change breaks. CI of the
  merged heads is the check: sweep it with `gh pr checks <n> --json name,bucket` over all PRs in
  parallel, group the failures by check name, and fix each in the PR's own worktree, resetting it
  to the fork head first (`git fetch`; another session may have pushed the same fix: compare
  `git log -3 <fork branch>` before editing, and merge the remote before pushing). Never work in
  the main checkout either: another session switched it to master under this one.
- **Gate every push on self-analysis with `&&`**, not `;`: `... | grep "No errors found" && git
  push`. A `;` pushed a `MissingPureAnnotation` once, and the comment said "clean".
- **`ComplexMethod` after a merge:** read the size before and after: temporarily set
  `max_graph_size = 100` in `Config.php` of a scratch worktree and run `./psalm <file>`; the
  message prints the size (master 198 vs PR 201). Fewer local variables and one-expression checks
  cut it; an extracted helper that returns a value or takes three arguments can add to it.
- **When master's own cases fail on the PR, the PR changed what they pin:** run the failing case on
  master, then find which part of the PR it needs (a fresh `TemplateResult` that lost
  `static_class_type`, a closure parameter expanded with `static` as well as `self`, a check the
  case's `@psalm-suppress` relied on). Do not edit the master case unless the change is an
  improvement (a suppression that became unused).
- **Rebase a maintainer asked for:** the conflicts are in the provider arrays; when two commits of
  the PR touch the same entry take the later commit's version of it, then check that every case
  name of the old head still exists (one was lost) and push with
  `--force-with-lease=<branch>:<old sha>`.
- **A new issue type touches seven places:** the class (`SHORTCODE` unique against master and the
  other open PRs), `config.xsd`, `docs/running_psalm/issues.md`, `error_levels.md`, its docs page,
  `PreloaderList.php`, and the tests; `DocumentationTest` runs the docs page.
- **Watching CI:** a background script that polls `gh pr checks` for the open PRs and exits
  when nothing is pending (notified on exit) saves foreground waiting.
- **A perf-report regression is reproduced from the project's own code, then reduced:** the sources of
  Symfony, Drupal and PHPUnit are under `~/psalm-work/*-src` or `vendor/`; cut the quoted lines down
  to a scratch file and run it on master and on the branch. Trace the types (`@psalm-trace`) at each
  step: the cause was twice a *new key* (`static::NAME`, an assertion on a `??=` variable) that the
  reconciler could not resolve and turned into `mixed`, or an assertion applied to the type from
  before an assignment.
- **A flag set on a whole union needs a test with a second alternative in it** (`A<T>|B`): `had_template`
  on the union skipped the invariance check for `B` as well. Likewise a narrowing copied into a
  closure (`$obj->prop`) must be limited to what cannot change (a readonly property, one level deep):
  test a nested path and a mutable property.
- **Look at the sibling places of an index mistake:** an offset counted in argument expressions instead
  of consumed parameters also gave the wrong argument number in the message, and a loop over the
  parameters skipped every argument past a variadic one (iterate over the arguments, not the
  parameters). A helper that lists mixins "for last-match-wins" needs reversing for a first-match loop.
- **Before calling something a regression or a guard, run the case on master:** the matching-union
  argument was rejected by master as well, so it was neither; say so in the comment instead of adding
  a case that only pins the limitation.
- **A "known limit" case of master turns invalid when the PR fixes the limit:** move it to the valid
  provider (renamed without `KnownLimit`) in the same PR; CI fails on it otherwise.
- **The fix may already be on the branch:** a parallel session pushed it after the comment (compare the
  commit time with the comment time, `git log -3 <fork branch>`); verify its cases and the merge with
  master, then comment instead of redoing it.
- **Resolving provider conflicts:** `hunkres.py`-style "keep both" lost an entry's header when git
  factored out shared lines. Reliable: take master's file (`git checkout --ours` during a rebase,
  `--theirs` during a merge of master into the branch) and re-insert the PR's added entries or methods
  from `git show <commit>`, then compare the key sets of both parents with the result. A method
  inserted between a docblock and its `#[Override]` takes over the docblock (`@psalm-pure`).
- **Never `git commit --amend` or chain commands after a heredoc on a new line:** the first is refused by
  the classifier and breaks the standing rule; the second ran `git push` and a comment after a failed
  gate. One `&&` chain from the gate to the comment.
- **Run every case the PR added, valid and invalid, before pushing a source change** (loop over the new keys
  of the provider diff with both `testValidCode@` and `testInvalidCode@`; a missing kind prints "No tests"):
  a fix for one comment turned an invalid case of the same PR into a pass, and only CI said so. If the
  case encoded what the maintainer now objects to, move it to the other provider and say so in the comment.
- **Never `pgrep -f <name>` inside a command whose own line contains the name:** it matches the shell and a
  "wait until it finishes" loop never ends. Check with `ps aux | grep "[n]ame"`.
- **A moving master re-conflicts PRs between pushes:** after a push check `gh pr view <n> --json
  mergeable` once more (an AppVeyor "unable to build non-mergeable pull request" is the same signal).
- **`--filter 'testValidCode@name$'` runs nothing** (the data-set name is not at the end of the id; AGENTS.md says
  so): a loop that treats "No tests executed" as skip checked nothing for a whole batch. Use `@name` without `$`,
  and make a verification script report a case that ran neither kind as a problem (`NOT RUN`), not skip it. A
  prefix of another name only runs more cases.
- **A PR whose fix master now has is closed with evidence, found by the conflict:** when both sides change the
  same lines of an analyzer (`$record_alternatives` vs `$impossible_alternatives`, a `documenting` docblock fix),
  read what master's commit says and run the PR's own cases against master's source (copy the PR's test file over
  `origin/master` in a scratch worktree); if they pass, comment and close instead of merging.
- **Separate PRs that a maintainer asks for are created by the user:** the classifier refuses `gh pr create`
  from this session; commit and push the branch to the fork, tell the maintainer where it is, and ask the user.
- **When the same exemption draws a second remark, drop it and change what is reported.** Name-based and
  AST-based exemptions (`floor()`, `round()`, `octdec()` of an `ImplicitFloatToIntCast`, #12623) each left the
  next false positive in the perf report and wrong hits for user functions of the same name. Report only what
  is *definitely* wrong (a literal with a fraction), not what might be (a `float` of unknown value).
- **Put the logic in the narrowest predicate that owns the question.** "Can these two be identical" belongs in
  `canBeIdentical()`, not in general containment (`ScalarTypeComparator`), which changes overload resolution and
  coercion for everything else. Honour the bound of the type: `class-string<callable-object>` is not `'stdClass'`
  (`TUnknownClassString::as_unknown_type`, `TDependentGetClass::as_type`, #12949).
- **Resolve names and constants with the codebase, never with `defined()`/`constant()` of Psalm's own runtime**
  (`namespace Foo; const E_ERROR = 4;` resolved to the global 1, #13200). Grep for an existing deferred atomic
  first (`TGlobalConstant` with `fallback_const_name` already did the namespace fallback). A reference that stays
  unresolved has to stay in the expanded type and in the visitor (`getChildNodeKeys()`), or the checker never
  reports it (`TypeExpander` turned the int-mask into plain `int`).
- **State restored in one construct has to be restored in its siblings:** after `if`, check the ternary (also
  `match (true)`), `||`/`&&`/`??` and nested `if`s. Scope what is restored to what the *current* condition added
  (snapshot before, diff after): promoting the whole set re-enabled the classes of an enclosing negated condition
  in an unrelated nested `if` (#13293, `Context::promoteNegatedPhantomClasses()`).
- **Reviewing a perf-report diagnostic:** fetch the project file as of the report (`gh api
  'repos/<o>/<r>/commits?path=<file>&until=<date>'`, then raw at that sha; `main` has moved), reduce it, and run
  the non-recursive or unchanged analogue on master. If master reports it too, say it is an existing rule or a
  trade-off with that evidence (#13077 Symfony/Tempest, #13350 `DateTimeImmutable`); if a type is lost, that is
  the bug and the reduction usually finds it (`$this` in a closure of a templated class lost the class
  templates, also on master, #13077).
- **After merging master, the PR's own cases can fail through an overlapping master change** (#13258: master's
  nullsafe expansion): run them, find where the PR's logic no longer takes effect, and adapt it. State read after
  an analysis can already be overwritten by it, so read it before (`NullsafeAnalyzer`); when master is now more
  precise (`NullArgument` instead of `PossiblyNullArgument`), change the expectation and say why.
- **A maintainer's patch is applied with `git am` (author kept)**; run its test, and apply the PR description
  they suggest after checking the example on master and on the branch (#12842).
- **Before every push `git fetch` the fork branch and gate on `git merge-base --is-ancestor FETCH_HEAD HEAD`:**
  a parallel session (`blackie`, "Merge master into ...") had pushed in between. Merge the remote tip and keep
  your side of a conflict that is the feature itself (#13200).
- **"Keep both" provider conflicts:** when a hunk ends mid-entry git has factored the shared tail out, so the
  result is `head + tail + master + tail`. A verifier that compares the 12-space entries of both parents flags
  deliberate removals of the PR (a case moved to the other provider); check those by hand instead of "fixing" them.
- **Never run a whole test file to check a docs page or a neighbour** (`DocumentationTest` was refused by the
  classifier): `--filter` with the issue name, or the single case.
- **Asked "is this an unavoidable trade-off?":** answer with the same behaviour of the sibling that exists today,
  the opt-out (`ignoreInternalFunctionFalseReturn`), and what a precise treatment would be (a separate feature).
  Keep a test of the untouched path (a call-map method) next to the changed one (#13350).
- **`class-string<A>` vs `A::class` is invisible to the usual pins:** `@psalm-check-type-exact $x = A::class` and a
  `@return A::class` both accept a `class-string<A>`, so a "literal" case passed before the fix (#14316). Pin it with a
  comparison that only the literal makes impossible (`if ($x !== A::class)` → `TypeDoesNotContainType`).
- **A reviewer's helper may not be loadable where the code runs:** `Path::isAbsolute()` broke `psalter -r` because the
  CLI builds that message before `requireAutoloaders()`. Run the real entry points before swapping in a library
  call, and answer with the crash output when you keep the hand-written version (#14345).
- **Scan-time inference sees only what is scanned so far:** `SimpleTypeInferer` must not take the PHP constant for an
  unqualified name in a namespace when a scanned file declares `<ns>\NAME`; defer to the resolver that mirrors PHP's
  order, and state the ordering limit (declared later / another file) in the reply (#14325).
- **When the fix is already on the branch but unanswered, answer with proof:** run each case at the head and at the
  fix commit's parent (one worktree, copy the head's test file), and say which cases are guards (#14434, #14365).
- **Review rounds that keep finding new cases mean the approach is wrong, so say it:** when each round of a
  (semi-automatic) review asks for one more fix of the same kind, or the PR adds hundreds of corpus issues, stop
  patching, tell the maintainer the review is going nowhere and propose the smallest fix at the place that reports
  the issue. orklah asked for exactly this on 2026-12-09 ("don't hesitate if my semi-auto reviews go nowhere or
  you need to prioritize some PR"); also ask him to prioritise a PR when it blocks others. Case: #15445 resumed the
  analysis after a missing class (~2,000 new issues) and was reduced to one check in `FunctionLikeAnalyzer`. He thanked for the heads up ("the review was leading you to the wrong way"), so saying it early is the wanted behaviour; see the first bullet of `psalm-pr-checklist` section 5 on examining every comment.
- **Reducing a PR without a force push:** merge `origin/master` with `-s ours --no-commit`, `git read-tree -u
  --reset origin/master`, re-apply the small fix, commit; say in the reply that the tree is master plus N files.
- **A maintainer-accepted behaviour change goes into the PR description and into a pinning test** (one line after
  the Before/After, a case asserting the new type) when asked for it (#15353, `Arr::wrap(array|string)`).
- **CI analyses the merge with current master:** a method at the `ComplexMethod` limit can fail `build` although
  self-analysis of the branch is clean; merge master before the final self-analysis and move a block into a helper,
  never suppress (#15353, `TemplateStandinTypeReplacer::replace()`).
- **Fixes found along the way go out as separate small PRs** when the maintainer offers it; `w.sh` needs an issue
  number, so file the issue with the repro first (#16463 → #16464).
- **Sweep 2026-11-13..12-13** (orklah: 91 substantive comments among ~1,000, the rest "bugbot review" triggers
  and merge thanks; Bugbot: 153 findings on 595 PRs). Bugbot's findings fall into a few classes, which the
  checklist (`psalm-pr-checklist`, section 2) turns into pre-push questions: missing guard on an index or a
  nullable (the High ones), a sibling site not mirrored, flow state merged by only some constructs (`finally`,
  `continue` cases, `break N`, ternary, by-ref capture, `compact()`), unpacked shapes with optional keys, template
  bounds with an intersection, parser changes breaking old syntax, wrong test expectations.
- **A new annotation or feature is reviewed against a fixed list** (orklah on #13353-#13355, `@psalm-overload`):
  templates in the new tag; validation against the real signature at scan time (`InvalidDocblock`, renamed
  parameters break named arguments); a union argument against several candidates; a missing return type falls
  back to the real one, the same rule for functions, methods and constructors; the message names the tag; every
  call form (static, `new self`/`new static`, `parent::__construct()`, first-class callable, named arguments,
  override of a method that has it); taint sinks and `@param-out` of the real parameters still apply; the docs
  example agrees with what the tests pin (it claimed two issues, the test one); a refactor that moves code goes in
  its own commit. In a stack of PRs the points of the lower PR apply to the upper ones.
- **Skipping analysis silently is a design question** (#13213): a skipped body should be visible (a dedicated
  issue that survives a baseline, or a longer message), and note that master already analyses the body when the
  issue is suppressed. Offer the options and ask.
- **Rework rounds can chase a PR master has already fixed:** run every case of the PR against the current
  merge-base before each round. #15339 (and #12924, #12771, #15407) were closed after rounds because master's
  own change made the cases pass; the one case left expected a false positive that came from the maintainer's own
  suggested rule, so check a suggested rule against a probe too.
- **Taint propagation has several entry points** (#13112): a call through `parent::`, an override with a variadic
  parameter (`getDispatchNode()` nodes keyed `max($param_offset, $i)`) and a named argument after positional ones
  each lost the taint after the direct-call fix; a lookup loop that exists twice becomes one method.
- **Reply format:** English; what was fixed and why, a "**Behaviour change**" list of exactly
  the verified effects, tests named, and what was *not* run. `@mention` after the push.

