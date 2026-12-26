#!/bin/bash
# mailpanel-sudoers-cleanup.sh [--apply]        as root; WEB_USER=name for another user than www-data
# Lists the sudo rules outside /etc/sudoers.d/mailpanel that give the user of the web server a command of the panel, every
# command or a pattern of commands; --apply comments out those that name the user and grant nothing but commands of the
# panel (copies in /root/sudoers-backup-<time>/), the others are left to `visudo -f FILE`.
# Exit codes: 0 nothing (left), 1 something found (without --apply), 2 something has to be edited by hand or went wrong
SUDOERS_MAIN="/etc/sudoers"
SUDOERS_DIR="/etc/sudoers.d"
OWN_FILE="mailpanel"
VISUDO="/usr/sbin/visudo"
SUDO="/usr/bin/sudo"
BACKUP_ROOT="/root"
WEB_USER="${WEB_USER:-www-data}"

set -u
set -o pipefail
umask 077

APPLY=0
[ "${1:-}" = "--apply" ] && APPLY=1

if ! [[ "$WEB_USER" =~ ^[a-z_][a-z0-9_-]*$ ]]; then
    echo "WEB_USER '$WEB_USER' is not a plain user name" >&2
    exit 2
fi

CMD_RE='(fail2ban-client|doveadm|update-postfix-limits|mailpanel-)'
BASE_RE='^(fail2ban-client|doveadm|update-postfix-limits[.]sh|mailpanel-(scan|delete-user|restore-user)[.]sh|mailpanel-(f2b-apply|check)|mailpanel-f2b-reload[.]php)$'
STAMP=$(date +%Y%m%d%H%M%S)
STATUS=0

analyse() {
    awk -v user="$WEB_USER" -v cmdre="$CMD_RE" -v basere="$BASE_RE" '
        { line[NR] = $0 }
        function ignorable(l) { return (l ~ /^[ \t]*#/ || l ~ /^[ \t]*$/) }
        function paths_ours(l,    s, tok, n, p) {
            s = l
            while (match(s, "/[A-Za-z0-9_./+-]+")) {
                tok = substr(s, RSTART, RLENGTH)
                s = substr(s, RSTART + RLENGTH)
                n = split(tok, p, "/")
                if (p[n] !~ basere) return 0
            }
            return 1
        }
        function cmds_ours(l,    rest, n, items, k, it, m, parts) {
            rest = l
            sub(/^[ \t]*[^ \t]+[ \t]+/, "", rest)
            sub(/^[^=]*=[ \t]*/, "", rest)
            sub(/^\([^)]*\)[ \t]*/, "", rest)
            while (match(rest, /^[A-Z_]+:[ \t]*/)) rest = substr(rest, RLENGTH + 1)
            n = split(rest, items, /,/)
            for (k = 1; k <= n; k++) {
                it = items[k]
                gsub(/^[ \t]+|[ \t]+$/, "", it)
                if (it == "") continue
                if (it in alias) continue
                if (match(it, /^\/[^ \t]+/)) {
                    m = split(substr(it, 1, RLENGTH), parts, "/")
                    if (parts[m] ~ basere) continue
                }
                return 0
            }
            return 1
        }
        END {
            n = 0
            i = 1
            while (i <= NR) {
                s = i; txt = line[i]
                if (!ignorable(txt)) {
                    while (txt ~ /\\[ \t]*$/ && i < NR) {
                        sub(/\\[ \t]*$/, "", txt)
                        i++
                        txt = txt " " line[i]
                    }
                }
                n++; ls[n] = s; le[n] = i; lt[n] = txt
                i++
            }
            urx = "^[ \t]*" user "[ \t]"
            for (k = 1; k <= n; k++) {
                l = lt[k]
                if (ignorable(l)) continue
                if (l ~ /^[ \t]*Cmnd_Alias[ \t]/ && l ~ cmdre) {
                    split(l, f, /[ \t=]+/)
                    alias[f[2]] = 1
                    kind[k] = paths_ours(l) ? "removable" : "manual"
                }
            }
            for (k = 1; k <= n; k++) {
                l = lt[k]
                if (ignorable(l) || (k in kind)) continue
                if (l !~ urx) continue
                hit = (l ~ cmdre)
                if (!hit) { for (a in alias) { if (l ~ ("(^|[^A-Za-z0-9_])" a "([^A-Za-z0-9_]|$)")) { hit = 1 } } }
                if (!hit) continue
                kind[k] = (paths_ours(l) && cmds_ours(l)) ? "removable" : "manual"
            }
            for (k = 1; k <= n; k++) if (k in kind) print kind[k] "\t" ls[k] "\t" le[k] "\t" line[ls[k]]
        }
    ' "$1"
}

rewrite() {
    local file=$1 ranges=$2
    awk -v ranges="$ranges" -v stamp="$STAMP" '
        BEGIN {
            n = split(ranges, a, ",")
            for (i = 1; i <= n; i++) { split(a[i], r, "-"); for (j = r[1]; j <= r[2]; j++) rm[j] = 1 }
        }
        {
            if (NR in rm) { t = $0; sub(/\\[ \t]*$/, "", t); print "# [RoundControl " stamp " removed] " t }
            else print $0
        }
    ' "$file"
}

granted() {
    local list
    id -u "$WEB_USER" >/dev/null 2>&1 || return 0
    list=$("$SUDO" -ll -U "$WEB_USER" 2>&1) || { echo "sudo could not list the rules of $WEB_USER: $list" >&2; return 1; }
    printf '%s\n' "$list" | awk -v own="$SUDOERS_DIR/$OWN_FILE" -v basere="$BASE_RE" '
        /^Sudoers entry:/ { file = $0; sub(/^Sudoers entry:[ \t]*/, "", file); next }
        /^\t/ {
            c = substr($0, 2)
            if (file == own || c ~ /^!/) next
            path = c; sub(/[ \t].*$/, "", path)
            args = substr(c, length(path) + 2)
            n = split(path, p, "/")
            why = ""
            if (path == "ALL") why = "every command"
            else if (p[n] ~ basere) why = "a command of the panel"
            else if (path ~ /[*?[]/ || path ~ /[/]$/ || path ~ /^\^/) why = "a pattern instead of one program"
            else if (args ~ /[*?[]/ && args !~ /^\^.*[$]$/) why = "a wildcard in the arguments"
            if (why != "") print file "\t" c "\t" why
        }'
}

show_granted() {
    local red='' off='' file command why
    [ -t 1 ] && { red=$'\033[31m'; off=$'\033[0m'; }
    echo "$1"
    while IFS=$'\t' read -r file command why; do
        echo "  $red$file: $command    <== $why$off"
    done <<<"$2"
}

TARGETS=()
[ -f "$SUDOERS_MAIN" ] && TARGETS+=("$SUDOERS_MAIN")
if [ -d "$SUDOERS_DIR" ]; then
    for f in "$SUDOERS_DIR"/*; do
        [ -f "$f" ] || continue
        base=$(basename -- "$f")
        [ "$base" = "$OWN_FILE" ] && continue
        case "$base" in *.* | *~) continue ;; esac
        TARGETS+=("$f")
    done
fi

FOUND=0
REPLACED=()
bdir="$BACKUP_ROOT/sudoers-backup-$STAMP"
for file in "${TARGETS[@]}"; do
    out=$(analyse "$file") || { echo "cannot read $file" >&2; STATUS=2; continue; }
    [ -n "$out" ] || continue
    FOUND=1
    removable=""
    manual=0
    while IFS=$'\t' read -r kind first last text; do
        [ -n "$kind" ] || continue
        span=$([ "$first" = "$last" ] && echo "$first" || echo "$first-$last")
        if [ "$kind" = removable ]; then
            echo "  $file:$span: $text"
            removable="${removable:+$removable,}$first-$last"
        else
            echo "  $file:$span: $text    <== also grants other commands: edit it yourself (visudo -f $file)"
            manual=1
        fi
    done <<<"$out"

    [ "$APPLY" -eq 1 ] || continue
    if [ "$manual" -eq 1 ]; then
        STATUS=2
        continue
    fi
    new="$file.new"
    cp -p -- "$file" "$new" || { echo "cannot copy $file" >&2; STATUS=2; continue; }
    if ! rewrite "$file" "$removable" >"$new.body" || ! cat -- "$new.body" >"$new"; then
        echo "cannot write $new" >&2; rm -f -- "$new" "$new.body"; STATUS=2; continue
    fi
    rm -f -- "$new.body"
    if ! "$VISUDO" -cf "$new" >/dev/null 2>&1; then
        echo "  visudo rejects the edited $file - NOT replaced; edit it yourself: visudo -f $file" >&2
        rm -f -- "$new"
        STATUS=2
        continue
    fi
    if ! mkdir -p -- "$bdir" || ! cp -p -- "$file" "$bdir/$(basename -- "$file")"; then
        echo "cannot back up $file" >&2; rm -f -- "$new"; STATUS=2; continue
    fi
    mv -- "$new" "$file" || { echo "cannot replace $file" >&2; rm -f -- "$new"; STATUS=2; continue; }
    REPLACED+=("$file")
    echo "  -> $file cleaned (original in $bdir/)"
done

if [ "$FOUND" -eq 1 ] && [ "$APPLY" -eq 1 ]; then
    if "$VISUDO" -c >/dev/null 2>&1; then
        echo "visudo -c: OK"
    else
        echo "visudo -c refuses the WHOLE configuration - restoring the files this run changed" >&2
        for f in "${REPLACED[@]}"; do
            cp -p -- "$bdir/$(basename -- "$f")" "$f" && echo "  restored $f" >&2
        done
        if "$VISUDO" -c >/dev/null 2>&1; then
            echo "visudo -c: OK after the restore (nothing of this run is left)" >&2
        else
            echo "visudo -c STILL fails - fix it NOW, before closing this root shell: visudo -c" >&2
        fi
        STATUS=2
    fi
fi

left=$(granted) || exit 2
if [ -n "$left" ]; then
    show_granted "sudo lets $WEB_USER run as root or another user, outside $SUDOERS_DIR/$OWN_FILE:" "$left"
fi
if [ "$FOUND" -eq 0 ] && [ -z "$left" ]; then
    echo "No leftover sudo rules for the mail panel ($WEB_USER) outside $SUDOERS_DIR/$OWN_FILE."
    exit "$STATUS"
fi
if [ "$APPLY" -eq 0 ]; then
    echo "Run it again with --apply to comment out the rules it can, edit the others with visudo -f FILE."
    exit 1
fi
[ -z "$left" ] || STATUS=2
exit "$STATUS"
