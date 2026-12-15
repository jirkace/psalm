#!/bin/bash
# prsweep.sh: gentle sweep of all open PRs of the author. Output: TSV on stdout, one row per PR:
#   pr  mergeable  behind  red_non_label  pending  new_human_comments  unresolved_bot_threads  title
# Rules that keep GitHub from answering 504:
#   * the PR list asks only for light fields (never statusCheckRollup/commits/comments in a list query);
#   * check state comes from REST check-runs of the head sha, one PR per call;
#   * at most 3 PRs in flight, a short pause between calls, every call goes through ghretry.sh.
R=vimeo/psalm; A=${1:-jirkace}; B=$(dirname "$0"); H="bash $B/ghretry.sh"
list=$(mktemp); export R B H list
$H pr list --repo $R --author $A --state open --limit 300 --json number,headRefOid,mergeable,title \
  --jq '.[] | [.number,.headRefOid,.mergeable,.title] | @tsv' > "$list" || { echo "list failed" >&2; exit 1; }
one() {
  n=$1
  IFS=$'\t' read -r _ sha mg title < <(awk -F'\t' -v n="$n" '$1==n' "$list")
  sleep 0.3
  behind=$($H api "repos/$R/compare/master...$sha" --jq .behind_by 2>/dev/null || echo ?)
  cr=$($H api "repos/$R/commits/$sha/check-runs?per_page=100" --jq '[.check_runs[]] | "\([.[]|select(.conclusion=="failure" and .name!="label")]|length)\t\([.[]|select(.status!="completed")]|length)"' 2>/dev/null || printf '?\t?')
  cdate=$($H api "repos/$R/commits/$sha" --jq .commit.committer.date 2>/dev/null)
  filt='select(.user.login != "jirkace") | select((.body // "") | test("psalm-perf-report|^bugbot review$") | not)'
  hc=0
  for e in "pulls/$n/comments?since=$cdate&per_page=100" "issues/$n/comments?since=$cdate&per_page=100"; do
    c=$($H api "repos/$R/$e" --jq "[.[] | select(.created_at > \"$cdate\") | $filt] | length" 2>/dev/null || echo 0); hc=$((hc + c))
  done
  c=$($H api "repos/$R/pulls/$n/reviews?per_page=100" --jq "[.[] | select(.submitted_at > \"$cdate\") | $filt] | length" 2>/dev/null || echo 0); hc=$((hc + c))
  th=$($H api graphql -f query='query($n:Int!){repository(owner:"vimeo",name:"psalm"){pullRequest(number:$n){reviewThreads(first:100){nodes{isResolved isOutdated comments(first:1){nodes{author{login}}}}}}}}' -F n=$n \
     --jq '[.data.repository.pullRequest.reviewThreads.nodes[] | select(.isResolved|not) | select(.isOutdated|not) | select(.comments.nodes[0].author.login|test("bot|cursor"))] | length' 2>/dev/null || echo ?)
  printf '%s\t%s\t%s\t%s\t%s\t%s\t%s\n' "$n" "$mg" "$behind" "$cr" "$hc" "$th" "$title"
}
export -f one
cut -f1 "$list" | xargs -P 3 -n1 bash -c 'one "$0"'
rm -f "$list"
