#!/bin/bash
# mailpanel-restore-user.sh list
#   the mailboxes in the quarantine, the newest first, one line each, fields separated by a tab:
#   ADDRESS  TIME (YYYYmmddHHMMSS, when the account was deleted)  SIZE in KB  EPOCH (when the files are removed for good, 0 = never)
# mailpanel-restore-user.sh user@domain YYYYmmddHHMMSS
#   moves that mailbox back to /var/mail/vhosts/<domain>/<user>, before the account is created again
# Exit codes: 0 done                               1 bad arguments
#             2 not in the quarantine              3 a path leads outside its directory
#             4 the mailbox directory exists       5 the move failed
#             6 the account exists already         7 Dovecot could not be asked
# Never read the paths below from the environment: any code of the panel may call this script with any address.
BASE_DIR="/var/mail/vhosts"
QUARANTINE_DIR="/var/mail/deleted"
DOVEADM="/usr/bin/doveadm"
PURGE_SCRIPT="/usr/local/sbin/mailpanel-purge-deleted"

set -uo pipefail
umask 077
export LC_ALL=C

die() {
    echo "$2"
    exit "$1"
}

re_name='^([a-z0-9-]+(\.[a-z0-9-]+)+)__([a-z0-9]([a-z0-9._+-]*[a-z0-9])?)__([0-9]{14})(-[0-9]+)?$'

list() {
    local days entry name stamp kb end
    [ -e "$QUARANTINE_DIR" ] || return 0
    { [ -d "$QUARANTINE_DIR" ] && [ ! -L "$QUARANTINE_DIR" ]; } || die 3 "Error: $QUARANTINE_DIR is not a plain directory"
    days=$(sed -n 's/^RETENTION_DAYS=\([0-9]\{1,5\}\)$/\1/p' "$PURGE_SCRIPT" 2>/dev/null)
    days=${days%%$'\n'*}
    days=${days:-30}
    for entry in "$QUARANTINE_DIR"/*; do
        name=${entry##*/}
        if [ -L "$entry" ] || [ ! -d "$entry" ] || ! [[ "$name" =~ $re_name ]]; then
            continue
        fi
        stamp=${BASH_REMATCH[5]}
        name="${BASH_REMATCH[3]}@${BASH_REMATCH[1]}"
        end=0
        if [ "$days" -gt 0 ]; then
            end=$(date -d "${stamp:0:4}-${stamp:4:2}-${stamp:6:2} ${stamp:8:2}:${stamp:10:2}:${stamp:12:2} $days days" +%s 2>/dev/null) || continue
        fi
        kb=$(du -sk -- "$entry" 2>/dev/null | cut -f1)
        printf '%s\t%s\t%s\t%s\n' "$name" "$stamp" "${kb:-0}" "$end"
    done | sort -t $'\t' -k2,2r -k1,1
}

if [ "$#" -eq 1 ] && [ "$1" = list ]; then
    list
    exit $?
fi
[ "$#" -eq 2 ] || die 1 "Error: Invalid arguments"
EMAIL=$1
STAMP=$2
re_address='^[a-z0-9]([a-z0-9._+-]{0,62}[a-z0-9])?@([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$'
if ! [[ "$EMAIL" =~ $re_address && "$STAMP" =~ ^[0-9]{14}$ ]] || [[ "$EMAIL" == *..* ]]; then
    die 1 "Error: Invalid arguments"
fi
USER_PART="${EMAIL%@*}"
DOMAIN_PART="${EMAIL##*@}"

NAME="${DOMAIN_PART}__${USER_PART}__$STAMP"
found=()
for entry in "$QUARANTINE_DIR/$NAME" "$QUARANTINE_DIR/$NAME"-*; do
    if [ -e "$entry" ] || [ -L "$entry" ]; then
        [[ "${entry##*/}" =~ $re_name ]] && found+=("$entry")
    fi
done
[ "${#found[@]}" -gt 0 ] || die 2 "Error: $EMAIL of $STAMP is not in the quarantine"
SOURCE=${found[0]}
if [ -L "$QUARANTINE_DIR" ] || [ -L "$SOURCE" ] || [ ! -d "$SOURCE" ]; then
    die 3 "Error: $SOURCE is not a plain directory"
fi

BASE_REAL=$(realpath -e -- "$BASE_DIR") || die 3 "Error: $BASE_DIR is missing"
DOMAIN_DIR="$BASE_REAL/$DOMAIN_PART"
TARGET="$DOMAIN_DIR/$USER_PART"
if [ -L "$DOMAIN_DIR" ] || { [ -e "$DOMAIN_DIR" ] && [ ! -d "$DOMAIN_DIR" ]; }; then
    die 3 "Error: $DOMAIN_DIR is not a plain directory"
fi
if [ -e "$TARGET" ] || [ -L "$TARGET" ]; then
    die 4 "Error: $TARGET exists already"
fi

[ -x "$DOVEADM" ] || die 7 "Error: $DOVEADM is missing, the account cannot be checked"
"$DOVEADM" auth cache flush "$EMAIL" >/dev/null 2>&1 || true
dove_out=$("$DOVEADM" user "$EMAIL" 2>&1)
rc=$?
if [ "$rc" -eq 0 ]; then
    die 6 "Error: the account $EMAIL exists already"
elif [ "$rc" -ne 67 ] && ! grep -qiE "(doesn'?t|does not) exist|no such user|unknown user" <<<"$dove_out"; then
    die 7 "Error: Dovecot did not say whether $EMAIL exists (exit $rc)"
fi

if [ ! -d "$DOMAIN_DIR" ]; then
    if ! mkdir -- "$DOMAIN_DIR" || ! chown --reference="$SOURCE" -- "$DOMAIN_DIR" || ! chmod --reference="$BASE_REAL" -- "$DOMAIN_DIR"; then
        die 5 "Error: cannot create $DOMAIN_DIR"
    fi
fi
if ! mv -T -- "$SOURCE" "$TARGET" || [ ! -d "$TARGET" ]; then
    die 5 "Error: could not move $SOURCE to $TARGET"
fi
echo "Success: $EMAIL is back in $TARGET"
exit 0
