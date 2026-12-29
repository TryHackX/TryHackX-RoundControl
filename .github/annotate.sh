#!/usr/bin/env bash
# CI helper: runs a command, prints its whole output and turns every FAIL line, failed test of node --test (TAP) and PHP error into a GitHub annotation.
#   usage: .github/annotate.sh <title> <command> [arguments...]
# Exit code: the command's own; 1 when it ended with 0 but printed a PHP warning, notice or deprecation.
set -u
title=$1
shift
errors='^[[:space:]]*(FAIL|not ok )|^SyntaxError: |^(PHP )?(Fatal error|Parse error|Warning|Deprecated|Notice):|Uncaught '
log=$(mktemp)
"$@" > "$log" 2>&1
rc=$?
cat "$log"
grep -E "$errors" "$log" | head -n 40 \
    | while IFS= read -r line; do
        line=${line//'%'/'%25'}
        printf '::error title=%s::%s\n' "$title" "$line"
    done
if [ "$rc" -eq 0 ] && grep -qE '^(PHP )?(Warning|Deprecated|Notice):' "$log"; then
    rc=1
fi
if [ "$rc" -ne 0 ] && ! grep -qE "$errors" "$log"; then
    printf '::error title=%s::exit code %s; last line: %s\n' "$title" "$rc" "$(tail -n 1 "$log" | sed 's/%/%25/g')"
fi
rm -f "$log"
exit "$rc"
