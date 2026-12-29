# shellcheck shell=bash disable=SC2016,SC2034,SC2317,SC2329
# A healthy mail server made of shell functions, read through BASH_ENV by tests/scripts_check_test.php.
# WORLD is a piece of shell code that breaks something in it.

NOW=$(command date +%s)
declare -A U=() MAIN=() SUB=() LISTEN=() BANNER=() CERT=() OPEN=() REGEX_COUNT=()
for unit in mariadb postfix dovecot fail2ban opendkim apache2 mailpanel-from-check php8.4-fpm mailpanel-tempban-expire.timer \
    mailpanel-purge-deleted.timer mailpanel-check.timer; do
    U[$unit.LoadState]=loaded U[$unit.ActiveState]=active U[$unit.UnitFileState]=enabled
done
U[mailpanel-tempban-expire.timer.Last]=$((NOW - 30))
U[mailpanel-tempban-expire.service.Result]=success
U[mailpanel-tempban-expire.service.ConditionResult]=yes
U[mailpanel-tempban-expire.service.User]=mailweb
U[mailpanel-tempban-expire.service.ExecStart]='{ path=/usr/bin/php ; argv[]=/usr/bin/php /srv/rc/app/cli/minute.php ; ignore_errors=no }'
U[mailpanel-purge-deleted.service.Result]=success
U[php8.4-fpm.MainPID]=4242
U[php8.4-fpm.ReadWritePaths]='-/etc/fail2ban/jail.local -/etc/postfix'

for port in 25 143 443 465 587 993; do LISTEN[$port]=0.0.0.0; done
BANNER[25]='220 mail.example.org ESMTP' BANNER[143]='* OK [CAPABILITY IMAP4rev1] ready'
CERT[465]=$((NOW + 60 * 86400)) CERT[993]=$((NOW + 60 * 86400)) CERT[443]=$((NOW + 60 * 86400))
DISK=$((NOW + 60 * 86400))
OPEN[8891]=1 OPEN[8892]=1

SERVICES='submission submissions'
POLICY_ENTRY=policy-daily
MAIN[smtpd_policy_service_default_action]=DUNNO
MAIN[mua_data_restrictions]='reject_unauth_pipelining, check_policy_service unix:private/policy-daily'
MAIN[mua_sender_restrictions]='reject_non_fqdn_sender, reject_authenticated_sender_login_mismatch'
MAIN[mua_milters]='{ inet:127.0.0.1:8892, connect_timeout=5s, default_action=accept }, inet:localhost:8891'
MAIN[smtpd_milters]=inet:localhost:8891 MAIN[non_smtpd_milters]=inet:localhost:8891
MAIN[virtual_mailbox_domains]=mysql:/etc/postfix/domains.cf
MAIN[virtual_mailbox_maps]=proxy:mysql:/etc/postfix/maps.cf
MAIN[virtual_alias_maps]='hash:/etc/postfix/virtual, mysql:/etc/postfix/aliases.cf'
MAIN[queue_directory]=/var/spool/postfix MAIN[myhostname]=mail.example.org MAIN[myorigin]=example.org MAIN[mydestination]='localhost, mail.example.org'
MAIN[smtpd_tls_cert_file]=cert-on-disk
for service in $SERVICES; do
    SUB[$service/smtpd_data_restrictions]=${MAIN[mua_data_restrictions]}
    SUB[$service/smtpd_sender_restrictions]=${MAIN[mua_sender_restrictions]}
    SUB[$service/smtpd_sender_login_maps]=mysql:/etc/postfix/senders.cf
    SUB[$service/smtpd_milters]=${MAIN[mua_milters]}
    SUB[$service/smtpd_recipient_limit]=50
done

RUNNING='dovecot postfix-sasl mailpanel-portal recidive'
REGEX_COUNT[dovecot]=3
DUMP="['set', 'syslogsocket', 'auto']
['add', 'dovecot', 'systemd']
['multi-set', 'dovecot', 'addfailregex', ['a <HOST>', 'b \\\\S <HOST>', \"c's <HOST>\"]]
['add', 'postfix-sasl', 'systemd']
['set', 'postfix-sasl', 'addfailregex', '^x <HOST>']
['add', 'mailpanel-portal', 'systemd']
['set', 'mailpanel-portal', 'addfailregex', '^y <HOST>']
['add', 'recidive', 'auto']
['set', 'recidive', 'addfailregex', '^z <HOST>']
['start', 'dovecot']"
BANNED='' RULES='' ACTIONS=nftables F2B_DOWN='' F2B_TEST=0 F2B_TEST_TEXT='OK: configuration test is successful' JOURNAL=0 MATCHED=''
SQL_ERROR='' ACCOUNT=jan@example.org DOVEADM=0 BROKEN_MAP='' EMPTY_MAP='' POSTFIX_CHECK=0 POLICY_ANSWER=action=DUNNO POLICY_SELFTEST=0 FROM="echo '550 5.7.1 no'; exit 0"
PAGE=200 DOOR='' AGAIN='' PAGE_TEXT='<html><body>sign in</body></html>' MISSING='' READ_ONLY='' SOCKET='' MEMBER='' LOGIN_WIRED=1
GRANTS='GRANT EXECUTE ON PROCEDURE `mailserver`.`sp_register_login` TO `mailpostlogin`@`localhost`'
QUEUE='0 3' DF='/ 40 /var 60' CLOCK=yes CAN=yes VIRT=none NOTIFY='' ALIAS=admin@example.org SENDMAIL=0 SLEPT='' STARTED='' ROOT_ID=0 LIMIT_MISSED=2 FROM_MISSED=2

break_server() {
    eval "$1"
    printf '%s\n' "$FROM" >"$FAKE_DIR/from"
}
break_server "$WORLD"

date() {
    case "$*" in
        '-d @'*) command date -u "$@" ;;
        *) command date "$@" ;;
    esac
}
id() { case "$1" in -u) echo "$ROOT_ID" ;; *) echo "www-data $MEMBER" ;; esac; }
flock() { :; }
sleep() { eval "$SLEPT"; }
timeout() {
    while [[ "$1" == -* ]]; do shift 2; done
    shift
    "$@"
}

systemctl() {
    case "$1" in
        start) eval "$STARTED"; return ;;
        show) ;;
        *) return 1 ;;
    esac
    if [ "$2" = --timestamp=unix ]; then
        printf '@%s\n@%s\n' "${U[${!#}.Last]}" "$((NOW - 5000))"
    else
        printf '%s\n' "${U[$6.$3]:-}"
    fi
}

ss() {
    local port=${2##*:}
    [ "$1" = -ltnH ] && [ -n "${LISTEN[$port]:-}" ] && printf 'LISTEN 0 100 %s:%s 0.0.0.0:*\n' "${LISTEN[$port]}" "$port"
}

bash() {
    if [ "$#" -eq 6 ]; then
        [ -n "${BANNER[$5]:-}" ] && printf '%s' "${BANNER[$5]}"
    else
        [ -n "${OPEN[$5]:-}" ]
    fi
}

openssl() {
    local port end
    case "$*" in
        s_client*)
            port=${3##*:}
            [ -n "${CERT[$port]:-}" ] && echo "END ${CERT[$port]}" ;;
        *-enddate)
            read -r _ end || return 1
            [ "${end:-0}" -gt 0 ] && command date -u -d "@$end" '+notAfter=%b %e %H:%M:%S %Y GMT' ;;
        *) command cat ;;
    esac
}

cat() {
    if [ "$*" = '-- cert-on-disk' ]; then echo "END $DISK"; else command cat "$@"; fi
}

curl() {
    local out head url
    while [ "$#" -gt 0 ]; do
        case "$1" in
            -o) out=$2 ;;
            -D) head=$2 ;;
            https://*) url=$1 ;;
        esac
        shift
    done
    printf 'HTTP/1.1 302 Found\r\nLocation: %s\r\n%s' "$DOOR" "${AGAIN:+Retry-After: $AGAIN}" >"$head"
    printf '%s\n' "$PAGE_TEXT" >"$out"
    if [ -n "$DOOR" ] && [[ "$url" == https://panel.* ]]; then printf 302; else printf '%s' "$PAGE"; fi
}

postconf() {
    local key service
    case "$1" in
        -M)
            if [ "${2:-}" = smtp/inet ]; then echo 'smtp inet n - y - - smtpd'; return; fi
            echo 'smtp inet n - y - - smtpd'
            for service in $SERVICES; do echo "$service inet n - y - - smtpd"; done
            [ -z "$POLICY_ENTRY" ] || echo "$POLICY_ENTRY unix - n n - 0 spawn user=nobody argv=/usr/bin/php /usr/local/bin/mailpanel-policy-daily.php" ;;
        -Px)
            if [ "$#" -eq 1 ]; then
                for key in "${!SUB[@]}"; do echo "${key%%/*}/inet/${key#*/} = ${SUB[$key]}"; done
                return
            fi
            key=${2/\/inet\//\/}
            if [ -n "${SUB[$key]+set}" ]; then echo "$2 = ${SUB[$key]}"; else echo "postconf: warning: unmatched request: \"$2\"" >&2; fi ;;
        -h | -hx)
            shift
            for key in "$@"; do echo "${MAIN[$key]:-}"; done ;;
        -n) : ;;
    esac
}
postfix() { return "$POSTFIX_CHECK"; }
postmap() {
    if [ -n "$BROKEN_MAP" ] && [[ "$3" == *"$BROKEN_MAP" ]]; then echo "postmap: fatal: table $3: query error" >&2; return 1; fi
    if [[ "$3" == *aliases.cf ]] && [[ "$2" == postmaster@* ]]; then [ -n "$ALIAS" ] && echo "$ALIAS"; return; fi
    if [ "$2" = postmaster@example.org ] || { [ -n "$EMPTY_MAP" ] && [[ "$3" == *"$EMPTY_MAP" ]]; } || [[ "$3" == hash:* ]]; then return 1; fi
    echo found
}
postalias() { return 1; }
postqueue() {
    local i
    [ "$QUEUE" != broken ] || return 69
    # shellcheck disable=SC2086
    set -- $QUEUE
    for ((i = 0; i < $1; i++)); do echo "{\"queue_name\": \"deferred\", \"queue_id\": \"A$i\", \"arrival_time\": $((NOW - 20000)), \"sender\": \"a@example.org\"}"; done
    for ((i = 0; i < $2; i++)); do echo "{\"queue_name\": \"active\", \"queue_id\": \"B$i\", \"arrival_time\": $((NOW - 60)), \"sender\": \"a@example.org\"}"; done
    for ((i = 0; i < ${3:-0}; i++)); do echo "{\"queue_name\": \"hold\", \"queue_id\": \"C$i\", \"arrival_time\": $((NOW - 90000)), \"sender\": \"a@example.org\"}"; done
}
sendmail() {
    local file="$FAKE_DIR/sent.$RANDOM$RANDOM"
    [ "$SENDMAIL" -eq 0 ] || return "$SENDMAIL"
    { echo "X-Args: [args $*]"; command cat; } >"$file"
}

doveadm() { return "$DOVEADM"; }
doveconf() {
    case "$1" in
        -h) echo dovecot ;;
        -n)
            printf 'ssl_server {\n  cert_file = cert-on-disk\n}\n'
            [ "$LOGIN_WIRED" -eq 0 ] || printf 'service imap-postlogin {\n  executable = script-login %s\n}\n' "$FAKE_DIR/postlogin" ;;
    esac
}

mariadb() {
    if [ -n "$SQL_ERROR" ]; then echo "$SQL_ERROR" >&2; return 1; fi
    case "$*" in
        *virtual_users\ ORDER*) [ -z "$ACCOUNT" ] || echo "$ACCOUNT" ;;
        *information_schema*)
            printf '%s\n' virtual_users.created_at virtual_users.daily_send_limit send_counters.notified app_settings.v panel_admins.totp_backup panel_admins.entry_hash \
                registration_events.rules_version pending_accounts.rules_version deleted_accounts.webmail_left ban_history.ended_by \
                f2b_tempbans.until_ts throttle_events.kind user_login_events.email policy_settings.v sp_register_login sp_prune_logs | grep -vxF -- "${MISSING:-.}" ;;
        *notify_email*) echo "$NOTIFY" ;;
        *panel_admins*) echo admin@example.org ;;
        *'SELECT 1'*) echo 1 ;;
    esac
}

fail2ban-client() {
    [ -z "$F2B_DOWN" ] || return 255
    case "$*" in
        ping) echo 'Server replied: pong' ;;
        status) printf 'Status\n|- Number of jail:\t4\n`- Jail list:\t%s\n' "${RUNNING// /, }" ;;
        -t) echo "$F2B_TEST_TEXT"; return "$F2B_TEST" ;;
        -d) printf '%s\n' "$DUMP" ;;
        get*failregex)
            echo 'The following regular expression are defined:'
            local i n=${REGEX_COUNT[$2]:-1}
            for ((i = 0; i < n; i++)); do echo "|- [$i]: ^x"; done ;;
        get*actions) printf 'The jail %s has the following actions:\n%s\n' "$2" "$ACTIONS" ;;
        banned) echo "[$BANNED]" ;;
    esac
}
fail2ban-regex() {
    local n
    n=$(grep -c '' "$1")
    echo "Lines: $n lines, 0 ignored, ${MATCHED:-$n} matched, 0 missed"
}
nft() { echo "$RULES"; }
iptables-save() { :; }
ip6tables-save() { :; }
ipset() { :; }
journalctl() {
    local i
    case "$*" in
        --identifier=mailpanel-policy*) for ((i = 0; i < LIMIT_MISSED; i++)); do echo 'limit NOT enforced for a@example.org: x'; done; return ;;
        --unit=mailpanel-from-check*) for ((i = 0; i < FROM_MISSED; i++)); do echo 'A1: NOT CHECKED, the mail of a@example.org was let through: x'; done; return ;;
    esac
    for ((i = 0; i < JOURNAL; i++)); do echo 'Dec 24 21:38:04 mail dovecot[1]: imap-login: Login aborted: x (auth failed, 1 attempts) user=<a>, rip=192.0.2.1'; done
}

php() { [ -z "$POLICY_ANSWER" ] || echo "$POLICY_ANSWER"; }
runuser() {
    case "$*" in
        *--selftest) return "$POLICY_SELFTEST" ;;
        *'SHOW GRANTS') echo "$GRANTS" ;;
    esac
}
python3() { "$FAKE_PYTHON" "$@" | tr -d '\r'; }
certbot() { :; }

readlink() { echo "ns-$1"; }
nsenter() {
    shift 4
    [ "$1" = test ] || return 0
    [[ " $READ_ONLY " != *" ${3##*/} "* ]]
}
stat() { [ "$SOCKET" = none ] || echo "socket ${SOCKET:-660 webfpm}"; }

df() {
    # shellcheck disable=SC2086
    set -- "$1" $DF
    echo 'Use% Mounted on'
    if [[ "$1" == *ipcent* ]]; then echo '- /boot/efi'; echo '3% /'; return; fi
    shift
    while [ "$#" -gt 1 ]; do echo " $2% $1"; shift 2; done
}
timedatectl() { case "$*" in *NTPSynchronized*) echo "$CLOCK" ;; *) echo "$CAN" ;; esac; }
systemd-detect-virt() { echo "$VIRT"; [ "$VIRT" != none ]; }
