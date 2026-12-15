#!/bin/bash
# ghretry.sh <gh args...>: runs gh, retries 5xx / secondary rate limit with backoff + jitter, prints stdout only on success.
# Usage in scripts: source it, or call `bash ghretry.sh api ...`.
for try in 1 2 3 4 5; do
  out=$(gh "$@" 2>/tmp/ghretry.$$.err) && { rm -f /tmp/ghretry.$$.err; printf '%s\n' "$out"; exit 0; }
  if grep -qE 'HTTP (5[0-9][0-9]|429)|rate limit|secondary|timeout|EOF|connection' /tmp/ghretry.$$.err; then
    sleep $(( (2 ** try) + RANDOM % 3 ))
  else
    cat /tmp/ghretry.$$.err >&2; rm -f /tmp/ghretry.$$.err; exit 1
  fi
done
cat /tmp/ghretry.$$.err >&2; rm -f /tmp/ghretry.$$.err; exit 1
