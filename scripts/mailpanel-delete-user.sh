#!/bin/bash
# mailpanel-delete-user.sh user@domain
# Moves the mailbox files of an account that no longer exists to the quarantine /var/mail/deleted, under the name
# <domain>__<user>__<YYYYmmddHHMMSS> (the time of the deletion; mailpanel-purge-deleted reads it from there).
# Exit codes: 0 moved                              1 not one e-mail address
#             2 forbidden characters               3 the path leads outside the mail directory
#             4 no such directory                  5 the move failed
#             6 the account still exists           7 Dovecot could not be asked
#             8 the quarantine cannot be used
# Never read the three paths below from the environment: any code of the panel may call this script with any address.
BASE_DIR="/var/mail/vhosts"
QUARANTINE_DIR="/var/mail/deleted"
DOVEADM="/usr/bin/doveadm"

set -uo pipefail
umask 077

die() {
    echo "$2"
    exit "$1"
}

if [ "$#" -ne 1 ] || [ -z "$1" ]; then
    die 1 "Error: Invalid email format"
fi
EMAIL="${1,,}"
case "$EMAIL" in
    */* | *\\* | *..*) die 2 "Error: Invalid characters detected" ;;
esac
if [[ "$EMAIL" =~ [[:space:][:cntrl:]] ]]; then
    die 2 "Error: Invalid characters detected"
fi
if [[ ! "$EMAIL" =~ ^[^@]+@[^@]+$ ]]; then
    die 1 "Error: Invalid email format"
fi
USER_PART="${EMAIL%@*}"
DOMAIN_PART="${EMAIL##*@}"
re_local='^[a-z0-9]([a-z0-9._+-]{0,62}[a-z0-9])?$'
re_domain='^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$'
if [[ ! "$USER_PART" =~ $re_local ]] || [[ ! "$DOMAIN_PART" =~ $re_domain ]]; then
    die 1 "Error: Invalid email format"
fi

TARGET="$BASE_DIR/$DOMAIN_PART/$USER_PART"
if [ ! -e "$TARGET" ] && [ ! -L "$TARGET" ]; then
    die 4 "Warning: Directory not found, nothing to delete: $TARGET"
fi
if [ -L "$TARGET" ] || [ ! -d "$TARGET" ]; then
    die 3 "Error: Path sanity check failed (not a plain directory): $TARGET"
fi
BASE_REAL=$(realpath -e -- "$BASE_DIR") || die 3 "Error: Path sanity check failed (mail base missing)"
DOMAIN_REAL=$(realpath -e -- "$BASE_DIR/$DOMAIN_PART") || die 3 "Error: Path sanity check failed (domain directory)"
REAL=$(realpath -e -- "$TARGET") || die 3 "Error: Path sanity check failed (realpath)"
if [ "$(dirname -- "$DOMAIN_REAL")" != "$BASE_REAL" ] \
    || [ "$(dirname -- "$REAL")" != "$DOMAIN_REAL" ] \
    || [ "$(basename -- "$REAL")" != "$USER_PART" ]; then
    die 3 "Error: Path sanity check failed (resolved outside $BASE_DIR/$DOMAIN_PART): $REAL"
fi

if [ ! -x "$DOVEADM" ]; then
    die 7 "Error: cannot verify the account with doveadm ($DOVEADM missing) - refusing"
fi
"$DOVEADM" auth cache flush "$EMAIL" >/dev/null 2>&1 || true
dove_out=$("$DOVEADM" user "$EMAIL" 2>&1)
rc=$?
if [ "$rc" -eq 0 ]; then
    die 6 "Error: account $EMAIL still exists in Dovecot - refusing to move its mailbox"
elif [ "$rc" -ne 67 ] && ! grep -qiE "(doesn'?t|does not) exist|no such user|unknown user" <<<"$dove_out"; then
    die 7 "Error: doveadm could not confirm that $EMAIL does not exist (exit $rc) - refusing"
fi

if [ -L "$QUARANTINE_DIR" ]; then
    die 8 "Error: $QUARANTINE_DIR is a symlink - refusing"
fi
if [ ! -d "$QUARANTINE_DIR" ]; then
    mkdir -p -- "$QUARANTINE_DIR" || die 8 "Error: cannot create $QUARANTINE_DIR"
fi
chmod 700 -- "$QUARANTINE_DIR" || die 8 "Error: cannot set mode 700 on $QUARANTINE_DIR"
DEST="$QUARANTINE_DIR/${DOMAIN_PART}__${USER_PART}__$(date +%Y%m%d%H%M%S)"
if [ -e "$DEST" ]; then
    DEST="$DEST-$$"
fi
if ! mv -T -- "$REAL" "$DEST"; then
    die 5 "Error: could not move $REAL to $DEST"
fi
echo "Success: $EMAIL moved to quarantine $DEST"
exit 0
