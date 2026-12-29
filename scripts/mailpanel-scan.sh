#!/bin/bash
# mailpanel-scan.sh SINCE UNTIL [ssh|dovecot|postfix|portal]
# Failed sign-ins in the journal between two dates (YYYY-MM-DD, both included): lines "COUNT SOURCE ADDRESS", the busiest
# first, at most 500, and "LOG_FROM DATE" when the journal begins later than SINCE. Without a source it reads all four.
# Exit codes: 0 every source was read, 1 bad arguments, 2 a source could not be read (the list is incomplete).
# Take the address only from the place where the program itself writes it: the client chooses the user name in all these lines.

JOURNALCTL="/usr/bin/journalctl"

set -uo pipefail
export LC_ALL=C

since=${1:-}
until=${2:-}
sources=(ssh dovecot postfix portal)

is_date() {
    [[ "$1" =~ ^[0-9]{4}-[0-9]{2}-[0-9]{2}$ ]] && [ "$(date -d "$1" +%F 2>/dev/null)" = "$1" ]
}
if [ "$#" -lt 2 ] || [ "$#" -gt 3 ] || ! is_date "$since" || ! is_date "$until" || [[ "$since" > "$until" ]]; then
    echo "ERR_DATE"
    exit 1
fi
if [ "$#" -eq 3 ]; then
    [[ "$3" =~ ^(ssh|dovecot|postfix|portal)$ ]] || { echo "ERR_SRC"; exit 1; }
    sources=("$3")
fi

journal() {
    "$JOURNALCTL" "$1" --since "$since" --until "$until 23:59:59" --quiet --no-pager --output=cat
}

scan() {
    case "$1" in
        ssh)
            journal --unit=ssh | sed -nE \
                -e 's/^(Connection (closed|reset) by|Disconnected from|Disconnecting) (invalid|authenticating) user .* ([0-9a-fA-F:.]+) port [0-9]+(: .*)?( \[preauth\])?$/ssh \4/p' \
                -e 's/^Failed password for .* from ([0-9a-fA-F:.]+) port [0-9]+( ssh2)?$/ssh \1/p'
            ;;
        dovecot)
            journal --unit=dovecot | sed -nE \
                '/\(auth failed, /s/^.*, rip=([0-9a-fA-F:.]+), lip=[^<>]*(, session=<[^>]*>)?$/dovecot \1/p'
            ;;
        postfix)
            journal --unit='postfix*' | sed -nE \
                -e '/^warning: [^][ ]+\[[0-9a-fA-F:.]+\]: SASL [A-Za-z0-9-]+ authentication failed: Connection lost to authentication server/d' \
                -e 's/^warning: [^][ ]+\[([0-9a-fA-F:.]+)\]: SASL .*authentication failed.*/postfix \1/p'
            ;;
        portal)
            journal --identifier=mailpanel | sed -nE \
                's/^auth-failure ip=([0-9a-fA-F:.]+) kind=(admin|webmail) user=[^ ]*$/portal \1/p'
            ;;
    esac
}

log_from() {
    local first
    read -r first < <("$JOURNALCTL" --system --quiet --no-pager --output=short-iso 2>/dev/null)
    first=${first:0:10}
    if is_date "$first" && [[ "$first" > "$since" ]]; then echo "LOG_FROM $first"; fi
}

(
    status=0
    for source in "${sources[@]}"; do
        scan "$source" || { echo "the journal of $source could not be read" >&2; status=2; }
    done
    exit "$status"
) | sort | uniq -c | sort -k1,1nr -k2 | awk 'NR <= 500 { print $1, $2, $3 }'
rc=("${PIPESTATUS[@]}")

for code in "${rc[@]}"; do
    [ "$code" -eq 0 ] || exit 2
done
log_from
exit 0
