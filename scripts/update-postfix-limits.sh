#!/bin/bash
# update-postfix-limits.sh MESSAGES CONNECTIONS SIMULTANEOUS              for every SMTP port, incoming mail included (main.cf)
# update-postfix-limits.sh submission MESSAGES CONNECTIONS SIMULTANEOUS   only for the ports 587 and 465 (master.cf)
# Limits for one client address: messages and new connections a minute, connections at the same time. Whole numbers of
# 1 to 6 digits, 0 = no limit.
# Exit codes: 0 saved and reloaded
#             1 bad arguments
#             2 the current settings cannot be read or copied
#             3 saving failed
#             4 `postfix check` refused the new settings
#             5 saved and checked, but Postfix was not reloaded: run `systemctl reload postfix`
# After 1 to 4 the previous settings are in place. A copy of the file is kept in BACKUP_DIR.
#
# Under PHP-FPM /etc is read-only for this script too, until ReadWritePaths of the service names /etc/postfix.

POSTCONF="/usr/sbin/postconf"
POSTFIX="/usr/sbin/postfix"
SYSTEMCTL="/usr/bin/systemctl"
CONFIG_DIR="/etc/postfix"
BACKUP_DIR="/var/backups/mailpanel"
KEEP_BACKUPS=20

set -uo pipefail
umask 077

die() {
    echo "Error: $2"
    exit "$1"
}

file="$CONFIG_DIR/main.cf"
scope=all
if [ "${1:-}" = submission ]; then
    scope=submission
    file="$CONFIG_DIR/master.cf"
    shift
fi
[ "$#" -eq 3 ] || die 1 "Inputs must be integers"
values=()
for v in "$@"; do
    [[ "$v" =~ ^[0-9]{1,6}$ ]] || die 1 "Inputs must be integers"
    values+=("$((10#$v))")
done

names=()
if [ "$scope" = submission ]; then
    for service in submission submissions; do
        [ -n "$("$POSTCONF" -c "$CONFIG_DIR" -M "$service/inet" 2>/dev/null)" ] || continue
        for name in smtpd_client_message_rate_limit smtpd_client_connection_rate_limit smtpd_client_connection_count_limit; do
            names+=("$service/inet/$name")
        done
    done
    [ "${#names[@]}" -gt 0 ] || die 2 "master.cf has no service submission or submissions"
    if [ "${#names[@]}" -gt 3 ]; then
        values+=("${values[@]}")
    fi
    edit=(-P -e)
    read_back=(-P -h)
else
    names=(smtpd_client_message_rate_limit smtpd_client_connection_rate_limit smtpd_client_connection_count_limit)
    edit=(-e)
    read_back=(-h)
fi

mkdir -p -- "$BACKUP_DIR" || die 2 "cannot create $BACKUP_DIR"
backup="$BACKUP_DIR/${file##*/}.$(date +%Y%m%d%H%M%S)-$$"
if ! cp -p -- "$file" "$backup" || ! cmp -s -- "$file" "$backup"; then
    rm -f -- "$backup"
    die 2 "cannot copy $file to $BACKUP_DIR"
fi
copies=("$BACKUP_DIR/${file##*/}".[0-9]*-[0-9]*)
for ((i = 0; i < ${#copies[@]} - KEEP_BACKUPS; i++)); do
    rm -f -- "${copies[$i]}"
done

undo() {
    local code=$1 why=$2
    if ! cmp -s -- "$backup" "$file"; then
        if ! cp -p -- "$backup" "$file.previous" || ! mv -f -- "$file.previous" "$file" || ! cmp -s -- "$backup" "$file"; then
            die "$code" "$why. THE PREVIOUS SETTINGS COULD NOT BE PUT BACK, they are in $backup"
        fi
    fi
    die "$code" "$why. The previous settings are in place."
}

settings=()
for i in "${!names[@]}"; do
    settings+=("${names[$i]}=${values[$i]}")
done
if ! out=$("$POSTCONF" -c "$CONFIG_DIR" "${edit[@]}" "${settings[@]}" 2>&1); then
    undo 3 "postconf could not save (is $CONFIG_DIR writable? PHP-FPM needs ReadWritePaths=$CONFIG_DIR): $out"
fi
for i in "${!names[@]}"; do
    got=$("$POSTCONF" -c "$CONFIG_DIR" "${read_back[@]}" "${names[$i]}" 2>/dev/null)
    [ "$got" = "${values[$i]}" ] || undo 3 "${names[$i]} is '$got' after saving, not '${values[$i]}'"
done
if ! out=$("$POSTFIX" -c "$CONFIG_DIR" check 2>&1); then
    undo 4 "postfix check failed: $out"
fi

if ! out=$("$SYSTEMCTL" reload postfix 2>&1); then
    die 5 "saved and checked, but Postfix was not reloaded: $out. Run: systemctl reload postfix"
fi
echo "Postfix limits updated ($scope): messages ${values[0]}, connections ${values[1]}, simultaneous ${values[2]}"
exit 0
