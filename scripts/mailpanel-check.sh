#!/bin/bash
# mailpanel-check            looks whether the mail server and its protections really work and prints the result
# mailpanel-check NAME...    only these checks; the names stand in the second column
# mailpanel-check run        also stores the result for the panel and sends postmaster one e-mail when something breaks and
#                            one when it works again (started every day by mailpanel-check.timer)
# Exit codes: 0 nothing is broken, 1 something does not work, 2 the check could not be done
# shellcheck disable=SC1111,SC2317,SC2329
PATH="/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin"
ETC="/etc"
RESULT_DIR="/var/lib/roundcontrol"
DATABASE="mailserver"
SECOND_LOOK=15
SECOND_LOOK_BEFORE=45
CERTIFICATE_DAYS=14
DISK_WARN=90
DISK_FAIL=97
QUEUE_HOURS=4
QUEUE_WARN=25
MISSED_WARN=3

set -u
set -o pipefail
umask 022

SCREEN=en
case "${LC_ALL:-${LC_MESSAGES:-${LANG:-}}}" in pl*) SCREEN=pl ;; esac
export PATH LC_ALL=C

CHECKS=(database postfix dovecot fail2ban jails dovecot-ban postfix-ban portal-ban firewall accounts maps
    settings limit sender from-check milters certificate portal schema panel-write panel-access logins
    minute-job purge-job check-job queue disk clock)
POLICY="/usr/local/bin/mailpanel-policy-daily.php"
FROM_CHECK="/usr/local/bin/mailpanel-from-check.py"
POSTLOGIN="/usr/local/bin/dovecot-postlogin.sh"
declare -A STATE=() PL=() EN=() FIX=()
NAME=''

ok()   { STATE[$NAME]=ok   PL[$NAME]=$1 EN[$NAME]=$2 FIX[$NAME]=''; }
warn() { STATE[$NAME]=warn PL[$NAME]=$1 EN[$NAME]=$2 FIX[$NAME]=${3:-}; }
fail() { STATE[$NAME]=fail PL[$NAME]=$1 EN[$NAME]=$2 FIX[$NAME]=${3:-}; }
skip() { STATE[$NAME]=skip PL[$NAME]=$1 EN[$NAME]=$2 FIX[$NAME]=''; }

among() {
    local word=$1 one
    shift
    for one in "$@"; do
        if [ "$one" = "$word" ]; then return 0; fi
    done
    return 1
}

unit() { systemctl show -p "$2" --value -- "$1" 2>/dev/null; }
installed() { [ "$(unit "$1" LoadState)" = loaded ]; }
active() { [ "$(unit "$1" ActiveState)" = active ]; }

starts_with_server() {
    local other
    case "$(unit "$1" UnitFileState)" in disabled | masked) ;; *) return 0 ;; esac
    for other in $(unit "$1" TriggeredBy); do
        [ "$(unit "$other" UnitFileState)" = enabled ] && return 0
    done
    return 1
}

runs() {
    if starts_with_server "$1"; then
        ok "$3" "$4"
    else
        warn "Ta usługa działa, ale nie uruchomi się po restarcie serwera: $2." \
            "This service runs, but it will not start after the server restarts: $2." "systemctl enable $1"
    fi
}

broken() { [ "${STATE[$1]:-}" = fail ]; }

without() {
    case "$1" in
        fail2ban) skip "Nie sprawdzono, bo Fail2Ban nie działa." "Not checked, because Fail2Ban does not work." ;;
        postfix) skip "Nie sprawdzono, bo Postfix nie działa." "Not checked, because Postfix does not work." ;;
        dovecot) skip "Nie sprawdzono, bo Dovecot nie działa." "Not checked, because Dovecot does not work." ;;
        database) skip "Nie sprawdzono, bo baza danych nie działa." "Not checked, because the database does not work." ;;
    esac
}

needs() {
    local other
    for other in "$@"; do
        if broken "$other"; then without "$other"; return 1; fi
    done
}

sql() {
    local client=mariadb
    command -v mariadb >/dev/null || client=mysql
    timeout 10 "$client" --connect-timeout=5 -N -B "$DATABASE" -e "$1"
}

listening() {
    local where
    where=$(ss -ltnH "sport = :$1" 2>/dev/null | awk '{ sub(/:[0-9]+$/, "", $4); gsub(/[][]/, "", $4); sub(/%.*/, "", $4); print $4 }' | sort -u)
    [ -n "$where" ] || return 1
    case $'\n'"$where"$'\n' in
        *$'\n0.0.0.0\n'* | *$'\n*\n'* | *$'\n127.0.0.1\n'*) echo 127.0.0.1 ;;
        *$'\n::\n'* | *$'\n::1\n'*) echo ::1 ;;
        *) head -n 1 <<<"$where" ;;
    esac
}

greeting() {
    local where
    where=$(listening "$1") || return 1
    # shellcheck disable=SC2016
    timeout 12 bash -c 'exec 3<>"/dev/tcp/$1/$2" && IFS= read -r line <&3 && printf "%s\r\n" "$3" >&3 && printf "%s" "$line"' - "$where" "$1" "$2" 2>/dev/null
}

served() {
    local where options=()
    where=$(listening "$1") || return 1
    [[ "$where" != *:* ]] || where="[$where]"
    [ -z "$2" ] || options+=(-starttls "$2")
    [ -z "$3" ] || options+=(-servername "$3")
    timeout 8 openssl s_client -connect "$where:$1" "${options[@]}" </dev/null 2>/dev/null | openssl x509 2>/dev/null
}

sending_services() {
    postconf -M 2>/dev/null | awk '$2 == "inet" && $1 ~ /(^|:)(submission|submissions|smtps|587|465)$/ { print $1 }'
}

effective() {
    local line
    line=$(postconf -Px "$1/inet/$2" 2>/dev/null)
    case "$line" in
        *=*) line=${line#*=}; printf '%s' "${line# }" ;;
        *) postconf -hx "$2" 2>/dev/null ;;
    esac
}

settings_file() {
    local file="$ETC/mailpanel/panel.env"
    [ -f "$file" ] || file="$PANEL_DIR/.env"
    printf '%s' "$file"
}

panel_setting() {
    local line
    line=$(grep -E "^[[:space:]]*$1[[:space:]]*=" "$(settings_file)" 2>/dev/null | tail -n 1) || return 0
    line=${line#*=}
    line=${line%$'\r'}
    line="${line#"${line%%[![:space:]]*}"}"
    line="${line%"${line##*[![:space:]]}"}"
    case "$line" in \"*\" | \'*\') line=${line:1:${#line}-2} ;; esac
    printf '%s' "$line"
}

site() {
    local url
    url=$(panel_setting "$1")
    url=${url%/}
    [[ "$url" =~ ^https?://[A-Za-z0-9.-]+(:[0-9]+)?$ ]] && printf '%s' "$url"
}

pool_file() {
    local file found=''
    for file in "$ETC"/php/*/fpm/pool.d/*.conf; do
        grep -qE "^[[:space:]]*user[[:space:]]*=[[:space:]]*${PANEL_USER}[[:space:]]*$" "$file" 2>/dev/null || continue
        found=$file
        if active "$(fpm_of "$file")"; then break; fi
    done
    [ -n "$found" ] && printf '%s' "$found"
}

fpm_of() {
    local version=${1#"$ETC/php/"}
    printf 'php%s-fpm' "${version%%/*}"
}

check_postfix() {
    if ! installed postfix; then
        skip "Na tym serwerze nie ma Postfiksa." "There is no Postfix on this server."
    elif active postfix && { [ -z "$(postconf -M smtp/inet 2>/dev/null)" ] || [[ "$(greeting 25 QUIT)" == 220* ]]; }; then
        runs postfix Postfix "Postfix działa i przyjmuje pocztę." "Postfix is running and takes in mail."
    else
        fail "Postfix nie działa, więc poczta nie wychodzi i nie przychodzi." \
            "Postfix does not work, so no mail goes out or comes in." "systemctl restart postfix"
    fi
}

dovecot_answers() {
    if listening 143 >/dev/null; then [[ "$(greeting 143 'a LOGOUT')" == "* OK"* ]]
    elif listening 993 >/dev/null; then [ -n "$(served 993 '' '')" ]
    elif listening 110 >/dev/null; then [[ "$(greeting 110 QUIT)" == "+OK"* ]]
    else [ -n "$(served 995 '' '')" ]; fi
}

check_dovecot() {
    if ! installed dovecot; then
        skip "Na tym serwerze nie ma Dovecota." "There is no Dovecot on this server."
    elif active dovecot && dovecot_answers; then
        runs dovecot Dovecot "Dovecot działa i wpuszcza programy pocztowe." "Dovecot is running and lets mail programs in."
    elif active dovecot && broken database; then
        without database
    else
        fail "Dovecot nie działa, więc nikt nie odczyta swojej poczty." \
            "Dovecot does not work, so nobody can read their mail." "systemctl restart dovecot"
    fi
}

check_database() {
    local name=mariadb out
    installed mariadb || name=mysql
    if out=$(sql 'SELECT 1' 2>&1) || [[ "$out" == *"Access denied"* || "$out" == *"Unknown database"* ]]; then
        runs "$name" MariaDB "Baza danych działa." "The database is running."
    elif ! installed "$name"; then
        skip "Na tym serwerze nie ma bazy danych." "There is no database on this server."
    else
        fail "Baza danych nie działa, więc nikt nie zaloguje się do poczty." \
            "The database does not work, so nobody can sign in to their mail." "systemctl restart $name"
    fi
}

check_fail2ban() {
    if ! installed fail2ban; then
        skip "Na tym serwerze nie ma Fail2Ban." "There is no Fail2Ban on this server."
    elif timeout 10 fail2ban-client ping >/dev/null 2>&1; then
        runs fail2ban Fail2Ban "Fail2Ban działa." "Fail2Ban is running."
    else
        fail "Fail2Ban nie działa, więc nikt nie jest blokowany za zgadywanie haseł." \
            "Fail2Ban does not work, so nobody is banned for guessing passwords." "systemctl restart fail2ban"
    fi
}

running_jails() { timeout 15 fail2ban-client status 2>/dev/null | sed -n 's/.*Jail list:[[:space:]]*//p' | tr -d ' ' | tr ',' '\n'; }

check_jails() {
    local dump jail count have missing='' old='' running all=0
    installed fail2ban || { skip "Na tym serwerze nie ma Fail2Ban." "There is no Fail2Ban on this server."; return; }
    needs fail2ban || return
    if ! dump=$(timeout 30 fail2ban-client -t 2>&1) || [[ "$dump" == *"Wrong value for"* ]]; then
        fail "W ustawieniach Fail2Ban jest błąd, więc po restarcie część blokad albo wszystkie mogą nie ruszyć." \
            "The settings of Fail2Ban have an error, so after a restart some jails or all of them may not start." "fail2ban-client -t"
        return
    fi
    dump=$(timeout 30 fail2ban-client -d 2>/dev/null)
    running=$(running_jails)
    while read -r jail count; do
        all=1
        if ! grep -qxF -- "$jail" <<<"$running"; then
            missing+="${missing:+, }$jail"
            continue
        fi
        have=$(timeout 15 fail2ban-client get "$jail" failregex 2>/dev/null | grep -cE '^[|`]- \[[0-9]+\]: ')
        [ "$have" = "$count" ] || old+="${old:+, }$jail"
    done < <(python3 -I -c '
import ast, sys
count = {}
for line in sys.stdin:
    try:
        c = ast.literal_eval(line)
    except (ValueError, SyntaxError):
        continue
    if c[0] == "add":
        count[c[1]] = 0
    elif len(c) > 3 and c[2] == "addfailregex":
        count[c[1]] += 1 if c[0] == "set" else len(c[3])
for jail in count:
    print(jail, count[jail])' <<<"$dump" 2>/dev/null)
    if [ "$all" -eq 0 ]; then
        warn "Fail2Ban działa, ale żadna jego lista nie jest włączona." "Fail2Ban is running, but none of its jails is switched on."
    elif [ -n "$missing" ]; then
        fail "Te listy Fail2Ban są włączone w ustawieniach, ale nie działają: $missing." \
            "These Fail2Ban jails are switched on in the settings, but they do not run: $missing." "fail2ban-client reload"
    elif [ -n "$old" ]; then
        warn "Fail2Ban działa jeszcze na starych ustawieniach tych list: $old." \
            "Fail2Ban still runs with the old settings of these jails: $old." "fail2ban-client reload"
    else
        ok "Wszystkie włączone listy Fail2Ban działają." "All Fail2Ban jails that are switched on are running."
    fi
}

jail_filter() {
    local file value found=$2
    for file in "$ETC/fail2ban/jail.local" "$ETC"/fail2ban/jail.d/*.local; do
        [ -f "$file" ] || continue
        value=$(awk -v jail="[$1]" '/^\[/ { inside = ($1 == jail) } inside && /^filter[ \t]*=/ { sub(/^filter[ \t]*=[ \t]*/, ""); print }' "$file" | tail -n 1)
        [ -z "$value" ] || found=${value//%(__name__)s/$1}
    done
    printf '%s' "$found"
}

recognised() {
    local jail=$1 filter total matched lines=$2
    filter=$(jail_filter "$jail" "$3")
    printf '%s\n' "$lines" >"$TMP/lines"
    read -r total matched < <(timeout 30 fail2ban-regex "$TMP/lines" "$filter" 2>/dev/null \
        | sed -n 's/^Lines: \([0-9]*\) lines, .* \([0-9]*\) matched, .*/\1 \2/p')
    [ "${total:-0}" -gt 0 ] && [ $((${matched:-0} * 10)) -ge $((total * 9)) ]
}

journal() { timeout 30 journalctl "$1" --since=-3d --grep="$2" -n 200 -o short -q --no-pager 2>/dev/null; }

ban_check() {
    installed fail2ban || { skip "Na tym serwerze nie ma Fail2Ban." "There is no Fail2Ban on this server."; return 1; }
    needs fail2ban || return 1
    if grep -qxF -- "$1" <<<"$(running_jails)"; then return 0; fi
    ! broken jails || skip "Nie sprawdzono, bo ta lista Fail2Ban nie działa: $1." "Not checked, because this Fail2Ban jail does not run: $1."
    return 1
}

check_dovecot_ban() {
    local lines
    if ! ban_check dovecot; then
        [ -n "${STATE[$NAME]:-}" ] || warn "Nikt nie jest blokowany za błędne hasła do skrzynek, bo ta lista Fail2Ban jest wyłączona: dovecot." \
            "Nobody is banned for wrong mailbox passwords, because this Fail2Ban jail is off: dovecot."
        return
    fi
    lines=$(journal --unit=dovecot '\(auth failed, ' | grep 'rip=')
    [ -n "$lines" ] || lines="$(date '+%b %e %H:%M:%S') mail dovecot[1]: imap-login: Login aborted: Connection closed (auth failed, 1 attempts in 2 secs) (auth_failed): user=<a@example.org>, method=PLAIN, rip=192.0.2.1, lip=192.0.2.2, TLS, session=<x>
$(date '+%b %e %H:%M:%S') mail dovecot[1]: imap-login: Login aborted: Logged out (auth failed, 3 attempts in 9 secs) (auth_failed): user=<a@example.org>, method=PLAIN, rip=192.0.2.1, lip=192.0.2.2, TLS, session=<x>"
    if recognised dovecot "$lines" dovecot; then
        ok "Fail2Ban rozpoznaje błędne hasła do skrzynek." "Fail2Ban recognises wrong passwords for mailboxes."
    else
        fail "Fail2Ban nie rozpoznaje błędnych haseł do skrzynek i nikogo za nie nie blokuje, sprawdź plik /etc/fail2ban/filter.d/dovecot.local." \
            "Fail2Ban does not recognise wrong passwords for mailboxes and bans nobody for them, look at the file /etc/fail2ban/filter.d/dovecot.local."
    fi
}

check_postfix_ban() {
    local lines
    if ! ban_check postfix-sasl; then
        [ -n "${STATE[$NAME]:-}" ] || warn "Nikt nie jest blokowany za błędne hasła przy wysyłaniu poczty, bo ta lista Fail2Ban jest wyłączona: postfix-sasl." \
            "Nobody is banned for wrong passwords when sending mail, because this Fail2Ban jail is off: postfix-sasl."
        return
    fi
    lines=$(journal '--unit=postfix*' ': SASL [A-Za-z0-9-]+ authentication failed: ' | grep -vE 'Connection lost to authentication server|Invalid authentication mechanism')
    [ -n "$lines" ] || lines="$(date '+%b %e %H:%M:%S') mail postfix/submission/smtpd[1]: warning: unknown[192.0.2.1]: SASL PLAIN authentication failed: (reason unavailable), sasl_username=a@example.org"
    if recognised postfix-sasl "$lines" 'postfix[mode=auth]'; then
        ok "Fail2Ban rozpoznaje błędne hasła przy wysyłaniu poczty." "Fail2Ban recognises wrong passwords when mail is sent."
    else
        fail "Fail2Ban nie rozpoznaje błędnych haseł przy wysyłaniu poczty i nikogo za nie nie blokuje, sprawdź plik /etc/fail2ban/filter.d/postfix.conf." \
            "Fail2Ban does not recognise wrong passwords when mail is sent and bans nobody for them, look at the file /etc/fail2ban/filter.d/postfix.conf."
    fi
}

check_portal_ban() {
    local lines
    if ! ban_check mailpanel-portal; then
        [ -n "${STATE[$NAME]:-}" ] || skip "Ta lista Fail2Ban jest wyłączona: mailpanel-portal." "This Fail2Ban jail is off: mailpanel-portal."
        return
    fi
    lines=$(journal --identifier=mailpanel '^auth-failure ')
    [ -n "$lines" ] || lines="$(date '+%b %e %H:%M:%S') mail mailpanel[1]: auth-failure ip=192.0.2.1 kind=webmail user=a%40example.org"
    if recognised mailpanel-portal "$lines" mailpanel-portal; then
        ok "Fail2Ban rozpoznaje błędne hasła na stronie logowania." "Fail2Ban recognises wrong passwords on the sign-in page."
    else
        fail "Fail2Ban nie rozpoznaje błędnych haseł na stronie logowania i nikogo za nie nie blokuje, sprawdź plik /etc/fail2ban/filter.d/mailpanel-portal.conf." \
            "Fail2Ban does not recognise wrong passwords on the sign-in page and bans nobody for them, look at the file /etc/fail2ban/filter.d/mailpanel-portal.conf."
    fi
}

check_firewall() {
    local rules jail address open='' bans=0
    local -A stopped=()
    installed fail2ban || { skip "Na tym serwerze nie ma Fail2Ban." "There is no Fail2Ban on this server."; return; }
    needs fail2ban || return
    rules=$(for tool in 'nft list ruleset' 'iptables-save' 'ip6tables-save' 'ipset save'; do
        # shellcheck disable=SC2086
        if command -v ${tool%% *} >/dev/null; then timeout 20 $tool 2>/dev/null; fi
    done)
    while read -r jail address; do
        bans=1
        [ -n "${stopped[$jail]:-}" ] || stopped[$jail]=no
        if grep -qwF -- "$address" <<<"$rules"; then stopped[$jail]=yes; fi
    done < <(timeout 15 fail2ban-client banned 2>/dev/null | python3 -I -c '
import ast, sys
for entry in ast.literal_eval(sys.stdin.read()):
    for jail, addresses in entry.items():
        for a in addresses[-5:]:
            print(jail, a)' 2>/dev/null)
    for jail in "${!stopped[@]}"; do
        if [ "${stopped[$jail]}" = no ] && grep -qE 'nftables|iptables|firewallcmd|ufw' <<<"$(timeout 15 fail2ban-client get "$jail" actions 2>/dev/null)"; then
            open+="${open:+, }$jail"
        fi
    done
    if [ "$bans" -eq 0 ]; then
        skip "Nikt nie jest teraz zablokowany, więc nie ma czego sprawdzić." "Nobody is banned at the moment, so there is nothing to check."
    elif [ -n "$open" ]; then
        fail "Zapora przepuszcza adresy zablokowane na tych listach Fail2Ban: $open." \
            "The firewall lets through addresses banned in these Fail2Ban jails: $open." "systemctl restart fail2ban"
    else
        ok "Zapora zatrzymuje zablokowane adresy." "The firewall stops banned addresses."
    fi
}

first_account() { sql 'SELECT email FROM virtual_users ORDER BY id LIMIT 1' 2>/dev/null; }

no_access() { skip "Root nie może tu czytać bazy danych, więc nie da się tego sprawdzić." "Root cannot read the database here, so this cannot be checked."; }

check_accounts() {
    local email
    installed dovecot || { skip "Na tym serwerze nie ma Dovecota." "There is no Dovecot on this server."; return; }
    needs database dovecot || return
    email=$(first_account) || { no_access; return; }
    if [ -z "$email" ]; then
        skip "Nie ma jeszcze żadnej skrzynki." "There is no mailbox yet."
    elif timeout 10 doveadm user "$email" >/dev/null 2>&1; then
        ok "Dovecot odczytuje konta z bazy." "Dovecot reads the accounts from the database."
    else
        fail "Dovecot nie może odczytać kont z bazy, więc nikt się nie zaloguje." \
            "Dovecot cannot read the accounts from the database, so nobody can sign in." "journalctl -u dovecot -p warning -n 20 --no-pager"
    fi
}

lookup() {
    local out rc
    out=$(timeout 10 postmap -q "$1" "$2" 2>&1)
    rc=$?
    if [ "$rc" -gt 1 ] || [[ "$out" =~ (fatal|error): ]]; then return 2; fi
    return "$rc"
}

check_maps() {
    local email name map key rc seen=0
    installed postfix || { skip "Na tym serwerze nie ma Postfiksa." "There is no Postfix on this server."; return; }
    needs database || return
    email=$(first_account)
    for name in virtual_mailbox_domains virtual_mailbox_maps virtual_alias_maps; do
        key=${email:-x}
        [ "$name" != virtual_mailbox_domains ] || key=${key##*@}
        for map in $(postconf -hx "$name" 2>/dev/null | tr ',' ' '); do
            map=${map#proxy:}
            [[ "$map" == mysql:* ]] || continue
            seen=1
            lookup "$key" "$map"
            rc=$?
            if [ "$rc" -eq 2 ] || { [ "$rc" -eq 1 ] && [ -n "$email" ] && [ "$name" != virtual_alias_maps ]; }; then
                fail "Postfix nie może odczytać kont z bazy, więc nie przyjmuje poczty." \
                    "Postfix cannot read the accounts from the database, so it takes in no mail." "postmap -q x $map"
                return
            fi
        done
    done
    if [ "$seen" -eq 0 ]; then
        skip "Postfix nie czyta tu kont z bazy." "Postfix does not read accounts from the database here."
    else
        ok "Postfix odczytuje konta i aliasy z bazy." "Postfix reads accounts and aliases from the database."
    fi
}

no_sending() {
    [ -z "$(sending_services)" ] || return 1
    skip "Ten serwer nie przyjmuje poczty do wysłania na portach 587 i 465." "This server takes no outgoing mail on the ports 587 and 465."
}

missed() {
    timeout 30 journalctl "$1" --since=-1d --grep="$2" -n 1000 -o cat -q --no-pager 2>/dev/null | grep -c .
}

wire() {
    local service commands='' value
    value=$(postconf -hx "$2" 2>/dev/null)
    [ -n "$value" ] || value=$(postconf -n 2>&1 >/dev/null | sed -n "s/.* unused parameter: $2=//p")
    [[ "$value" == *"$3"* ]] || return 0
    for service in $4; do commands+=" '$service/inet/$1=\$$2'"; done
    printf 'postconf -P -e%s && systemctl reload postfix' "$commands"
}

check_settings() {
    local service value missing='' fix=''
    installed postfix || { skip "Na tym serwerze nie ma Postfiksa." "There is no Postfix on this server."; return; }
    if ! timeout 30 postfix check >/dev/null 2>&1; then
        fail "W ustawieniach Postfiksa jest błąd i po restarcie poczta może nie ruszyć." \
            "The settings of Postfix have an error and mail may not start after the next restart." "postfix check"
        return
    fi
    ! no_sending || return
    if [ -f "$POLICY" ] && [ "$(postconf -h smtpd_policy_service_default_action 2>/dev/null)" != DUNNO ]; then
        missing="smtpd_policy_service_default_action"
        fix="postconf -e 'smtpd_policy_service_default_action = DUNNO' && "
    fi
    for service in $(sending_services); do
        value=$(effective "$service" smtpd_recipient_limit)
        if ! [[ "$value" =~ ^[0-9]+$ ]] || [ "$value" -gt 100 ]; then
            [[ "$missing" == *smtpd_recipient_limit* ]] || missing+="${missing:+, }smtpd_recipient_limit"
            fix+="postconf -P -e $service/inet/smtpd_recipient_limit=50 && "
        fi
    done
    if [ -n "$missing" ]; then
        warn "W ustawieniach Postfiksa brakuje zabezpieczeń panelu: $missing." \
            "The settings of Postfix lack protections of the panel: $missing." "${fix}systemctl reload postfix"
    else
        ok "Ustawienia Postfiksa są poprawne i mają zabezpieczenia panelu." "The settings of Postfix are correct and have the protections of the panel."
    fi
}

check_limit() {
    local entry service part value open='' answer count
    entry=$(postconf -M 2>/dev/null | awk '/mailpanel-policy-daily/ && !n++ { print $1 }')
    if [ ! -f "$POLICY" ] && [ -z "$entry" ]; then
        skip "Na tym serwerze nie ma dziennego limitu wysyłki." "There is no daily sending limit on this server."
        return
    fi
    ! no_sending || return
    for service in $(sending_services); do
        value=''
        for part in client helo sender relay recipient data end_of_data; do value+=" $(effective "$service" "smtpd_${part}_restrictions")"; done
        if [ -z "$entry" ] || [[ "$value" != *"check_policy_service unix:private/$entry"* ]]; then open+=" $service"; fi
    done
    if [ -n "$open" ]; then
        fail "Dzienny limit wysyłki nie jest włączony w Postfiksie, więc nikogo nie ogranicza." \
            "The daily sending limit is not switched on in Postfix, so it limits nobody." \
            "$([ -z "$entry" ] || wire smtpd_data_restrictions mua_data_restrictions "unix:private/$entry" "$open")"
        return
    fi
    needs postfix database || return
    # shellcheck disable=SC2016
    answer=$(timeout 15 php -r '
        $s = @stream_socket_client("unix://" . $argv[1], $no, $why, 10);
        if ($s === false) exit(1);
        stream_set_timeout($s, 12);
        fwrite($s, "request=smtpd_access_policy\nprotocol_state=DATA\nsasl_username=\n\n");
        echo trim((string) fgets($s));' "$(postconf -h queue_directory)/private/$entry" 2>/dev/null)
    if [[ "$answer" != action=* ]]; then
        fail "Dzienny limit wysyłki nie odpowiada Postfiksowi, więc nikogo nie ogranicza." \
            "The daily sending limit does not answer Postfix, so it limits nobody." "runuser -u nobody -- php $POLICY --selftest"
    elif ! (cd / && timeout 15 runuser -u nobody -- php "$POLICY" --selftest >/dev/null 2>&1); then
        fail "Dzienny limit wysyłki nie może korzystać z bazy, więc nikogo nie ogranicza." \
            "The daily sending limit cannot use the database, so it limits nobody." "runuser -u nobody -- php $POLICY --selftest"
    else
        count=$(missed --identifier=mailpanel-policy 'NOT enforced')
        if [ "$count" -ge "$MISSED_WARN" ]; then
            warn "Dzienny limit wysyłki działa, ale w ciągu ostatniej doby nie zadziałał tyle razy: $count." \
                "The daily sending limit works, but in the last day it was not applied this many times: $count." \
                "journalctl -t mailpanel-policy --since=-1d --grep='NOT enforced' --no-pager"
        else
            ok "Dzienny limit wysyłki działa." "The daily sending limit works."
        fi
    fi
}

check_sender() {
    local service open='' unlisted='' map maps email rc
    installed postfix || { skip "Na tym serwerze nie ma Postfiksa." "There is no Postfix on this server."; return; }
    ! no_sending || return
    for service in $(sending_services); do
        maps=$(effective "$service" smtpd_sender_login_maps)
        [ -n "$maps" ] || unlisted=1
        if [ -z "$maps" ] || [[ "$(effective "$service" smtpd_sender_restrictions)" != *sender_login_mismatch* ]]; then
            open+=" $service"
        fi
    done
    if [ -n "$open" ]; then
        fail "Zalogowana osoba może wysyłać pocztę z cudzego adresu." "A signed-in person can send mail from somebody else's address." \
            "$([ -z "$unlisted" ] && wire smtpd_sender_restrictions mua_sender_restrictions sender_login_mismatch "$open")"
        return
    fi
    needs database || return
    email=$(first_account)
    for map in $(tr ',' ' ' <<<"$maps"); do
        map=${map#proxy:}
        [[ "$map" == mysql:* ]] || continue
        lookup "${email:-x}" "$map"
        rc=$?
        if [ "$rc" -eq 2 ] || { [ "$rc" -eq 1 ] && [ -n "$email" ]; }; then
            fail "Postfix nie może sprawdzić, czyj jest adres nadawcy, więc odrzuca pocztę z programów pocztowych." \
                "Postfix cannot look up whose address the sender uses, so it refuses mail from mail programs." "postmap -q x $map"
            return
        fi
    done
    ok "Z programu pocztowego można wysyłać tylko z własnego adresu." "A mail program can send only from the account's own address."
}

check_from_check() {
    local service open='' out rc count
    if ! installed mailpanel-from-check; then
        skip "Na tym serwerze nie ma kontroli pola „Od”." "There is no check of the From field on this server."
        return
    fi
    ! no_sending || return
    for service in $(sending_services); do
        [[ "$(effective "$service" smtpd_milters)" == *:8892* ]] || open+=" $service"
    done
    if [ -n "$open" ]; then
        fail "Postfix nie używa kontroli pola „Od”, więc zalogowana osoba może podać się za kogoś innego." \
            "Postfix does not use the check of the From field, so a signed-in person can pretend to be somebody else." \
            "$(wire smtpd_milters mua_milters :8892 "$open")"
        return
    fi
    needs database || return
    out=$(timeout 20 "$FROM_CHECK" --probe 2>&1)
    rc=$?
    count=$(missed --unit=mailpanel-from-check 'NOT CHECKED')
    if [ "$rc" -eq 0 ] && [ "$count" -ge "$MISSED_WARN" ]; then
        warn "Pole „Od” jest sprawdzane, ale w ciągu ostatniej doby poczta wyszła bez tego sprawdzenia tyle razy: $count." \
            "The From field is checked, but in the last day mail went out without that check this many times: $count." \
            "journalctl -u mailpanel-from-check --since=-1d --grep='NOT CHECKED' --no-pager"
    elif [ "$rc" -eq 0 ]; then
        runs mailpanel-from-check mailpanel-from-check "Pole „Od” w wysyłanych listach jest sprawdzane." "The From field of outgoing mail is checked."
    elif [ "$rc" -eq 1 ] && [ -n "$out" ] && active mailpanel-from-check; then
        fail "Kontrola pola „Od” przepuszcza podszywanie się, sprawdź jej dziennik." \
            "The check of the From field lets impersonation through, look at its journal." "journalctl -u mailpanel-from-check -n 20 --no-pager"
    else
        fail "Pole „Od” nie jest sprawdzane, więc zalogowana osoba może podać się za kogoś innego." \
            "The From field is not checked, so a signed-in person can pretend to be somebody else." "systemctl restart mailpanel-from-check"
    fi
}

check_milters() {
    local entry dead='' seen=0 where port path fix=''
    installed postfix || { skip "Na tym serwerze nie ma Postfiksa." "There is no Postfix on this server."; return; }
    while read -r entry; do
        case "$entry" in
            *:8892) installed mailpanel-from-check && continue ;;
        esac
        seen=1
        case "$entry" in
            inet:* | inet6:*)
                where=${entry#*:}
                port=${where##*:}
                where=${where%:*}
                where=${where//[][]/}
                # shellcheck disable=SC2016
                timeout 8 bash -c 'exec 3<>"/dev/tcp/$1/$2"' - "$where" "$port" 2>/dev/null || dead+="${dead:+, }$entry" ;;
            unix:* | local:*)
                path=${entry#*:}
                [ -S "$path" ] || path="$(postconf -h queue_directory)/$path"
                if [ ! -S "$path" ] || ! grep -qF -- "${path##*/}" <<<"$(ss -lxH 2>/dev/null)"; then dead+="${dead:+, }$entry"; fi ;;
        esac
    done < <({ postconf -hx smtpd_milters non_smtpd_milters; postconf -Px | grep '/smtpd_milters = '; } 2>/dev/null \
        | grep -oE '(inet6?|unix|local):[^ ,}]+' | sort -u)
    if [ "$seen" -eq 0 ]; then
        skip "Postfix nie używa programów do podpisywania i sprawdzania poczty." "Postfix uses no programs that sign or check mail."
    elif [ -n "$dead" ]; then
        if installed opendkim; then fix="systemctl restart opendkim"; fi
        fail "Poczta może wychodzić bez podpisu, bo Postfix nie może połączyć się z programem: $dead." \
            "Mail may go out without a signature, because Postfix cannot reach this program: $dead." "$fix"
    else
        ok "Programy, które podpisują i sprawdzają pocztę, odpowiadają." "The programs that sign and check mail answer."
    fi
}

ends() {
    local date
    date=$(openssl x509 -noout -enddate 2>/dev/null | sed -n 's/^notAfter=//p')
    [ -n "$date" ] && date -d "$date" +%s
}

certificate_in_use() {
    local port cert
    for port in "$@"; do
        cert=$(served "${port%%:*}" "${port#*:}" '')
        if [ -n "$cert" ]; then ends <<<"$cert"; return; fi
    done
}

file_of_postfix() {
    local file
    file=$(postconf -hx smtpd_tls_chain_files 2>/dev/null | tr ',' ' ' | awk '{ print $NF }')
    printf '%s' "${file:-$(postconf -hx smtpd_tls_cert_file 2>/dev/null)}"
}

file_of_dovecot() {
    doveconf -n 2>/dev/null | awk '/^ssl_server \{/ { inside = 1 } /^\}/ { inside = 0 }
        (/^ssl_server_cert_file = / || (inside && $1 == "cert_file")) && !n++ { print $3 }'
}

check_certificate() {
    local list='' first who_pl who_en end on_disk reload='' url host port key now
    now=$(date +%s)
    end=$(certificate_in_use 465: 587:smtp 25:smtp)
    if [ -n "$end" ]; then
        list+="$end|Postfix|Postfix"$'\n'
        on_disk=$(cat -- "$(file_of_postfix)" 2>/dev/null | ends)
        if [ $((${on_disk:-0} - end)) -ge 86400 ]; then reload="postfix"; fi
    fi
    end=$(certificate_in_use 993: 143:imap 995:)
    if [ -n "$end" ]; then
        list+="$end|Dovecot|Dovecot"$'\n'
        on_disk=$(cat -- "$(file_of_dovecot)" 2>/dev/null | ends)
        if [ $((${on_disk:-0} - end)) -ge 86400 ]; then reload+="${reload:+ }dovecot"; fi
    fi
    for key in PANEL_URL WEBMAIL_URL; do
        url=$(site "$key")
        [[ "$url" == https://* ]] || continue
        host=${url#https://}
        port=443
        [[ "$host" != *:* ]] || port=${host#*:}
        host=${host%%:*}
        end=$(served "$port" '' "$host" | ends)
        [ -z "$end" ] || list+="$end|strona $host|the site $host"$'\n'
    done
    if [ -z "$list" ]; then
        skip "Ten serwer nie używa certyfikatów." "This server uses no certificates."
        return
    fi
    IFS='|' read -r first who_pl who_en < <(sort -n <<<"${list%$'\n'}")
    end=$(date -d "@$first" +%F)
    if [ "$first" -le "$now" ]; then
        fail "Programy pocztowe i przeglądarki odrzucają certyfikat, którego używa $who_pl, bo skończył się $end." \
            "Mail programs and browsers refuse the certificate used by $who_en, because it ended on $end."
    elif [ -n "$reload" ]; then
        warn "Nowy certyfikat jest już na dysku, ale te programy używają jeszcze starego: $reload." \
            "The new certificate is on the disk, but these programs still use the old one: $reload."
    elif [ $(((first - now) / 86400)) -lt "$CERTIFICATE_DAYS" ]; then
        warn "Certyfikat, którego używa $who_pl, nie odnowił się i kończy się $end." \
            "The certificate used by $who_en was not renewed and ends on $end."
    else
        ok "Certyfikaty są ważne co najmniej do $end." "The certificates are valid at least until $end."
        return
    fi
    if [ -n "$reload" ]; then
        FIX[$NAME]="systemctl reload $reload"
    elif command -v certbot >/dev/null; then
        FIX[$NAME]="certbot renew"
    fi
}

page() {
    local code host
    code=$(curl -sk -D "$TMP/page.head" -o "$TMP/page" -w '%{http_code}' --max-time 10 "$1" 2>/dev/null)
    if [ "$code" != 200 ] && [ "$code" != 302 ]; then
        host=${1#*://}
        host=${host%%/*}
        if [[ "$host" == *:* ]]; then :; elif [[ "$1" == https:* ]]; then host+=:443; else host+=:80; fi
        code=$(curl -sk -D "$TMP/page.head" -o "$TMP/page" -w '%{http_code}' --max-time 10 --resolve "$host:127.0.0.1" "$1" 2>/dev/null)
    fi
    printf '%s' "$code"
}

check_portal() {
    local url mail code fix='' fpm
    url=$(site PANEL_URL)
    mail=$(site WEBMAIL_URL)
    [ -n "$url" ] || url=$mail
    if [ -z "$url" ] || ! command -v curl >/dev/null; then
        skip "W ustawieniach panelu nie ma jego adresu, więc strony nie da się sprawdzić." "The settings of the panel do not hold its address, so the page cannot be checked."
        return
    fi
    code=$(page "$url/portal.php")
    if [ "$code" = 302 ] && [ -n "$mail" ] && tr -d '\r' < "$TMP/page.head" | grep -ixF "location: $mail/portal.php" >/dev/null; then
        code=$(page "$mail/portal.php")
    fi
    if [ "$code" = 200 ] && ! grep -qi '</html>' "$TMP/page"; then code=500; fi
    case "$code" in
        200) ok "Strona logowania się otwiera." "The sign-in page opens."; return ;;
        401 | 403) skip "Strona logowania jest dodatkowo chroniona, więc nie da się jej sprawdzić." "The sign-in page has an extra protection, so it cannot be checked."; return ;;
        000) if installed apache2; then fix="systemctl restart apache2"; fi ;;
        500) if installed apache2; then fix="tail -n 20 /var/log/apache2/*error.log"; fi ;;
        502 | 503 | 504) fpm=$(pool_file) && fix="systemctl restart $(fpm_of "$fpm")" ;;
    esac
    if broken database; then without database; return; fi
    if [ "$code" = 503 ] && grep -i '^retry-after:' "$TMP/page.head" >/dev/null; then
        fail "Strona logowania nie łączy się z bazą, sprawdź PANEL_DB_USER i PANEL_DB_PASS w pliku $(settings_file)." \
            "The sign-in page cannot reach its database, look at PANEL_DB_USER and PANEL_DB_PASS in the file $(settings_file)."
        return
    fi
    [ "$code" != 000 ] || code='-'
    fail "Strona logowania się nie otwiera, kod odpowiedzi serwera: $code." "The sign-in page does not open, the code the server answers: $code." "$fix"
}

check_schema() {
    local need present part missing=''
    need="virtual_users.created_at virtual_users.daily_send_limit send_counters.notified app_settings.v panel_admins.totp_backup panel_admins.entry_hash
        registration_events.rules_version pending_accounts.rules_version deleted_accounts.webmail_left ban_history.ended_by
        f2b_tempbans.until_ts throttle_events.kind user_login_events.email policy_settings.v sp_register_login sp_prune_logs"
    needs database || return
    if ! present=$(sql "SELECT CONCAT(table_name, '.', column_name) FROM information_schema.columns WHERE table_schema = DATABASE()
            UNION SELECT routine_name FROM information_schema.routines WHERE routine_schema = DATABASE()" 2>/dev/null); then
        no_access
        return
    fi
    for part in $need; do
        grep -qixF -- "$part" <<<"$present" || missing+="${missing:+, }$part"
    done
    if [ -n "$missing" ]; then
        fail "Baza jest starsza niż panel, wczytaj do niej sql/panel_schema.sql z paczki, brakuje: $missing." \
            "The database is older than the panel, load sql/panel_schema.sql of the package into it, missing: $missing."
    else
        ok "Baza ma wszystko, czego używa panel." "The database has everything the panel uses."
    fi
}

inside() {
    local pid=$1
    shift
    if [ "$(readlink "/proc/$pid/ns/mnt")" = "$(readlink /proc/self/ns/mnt)" ]; then
        "$@"
    else
        nsenter -t "$pid" -m -- "$@"
    fi
}

check_panel_write() {
    local pool fpm pid paths missing_pl='' lost=0
    if ! pool=$(pool_file); then
        skip "Panel nie ma tu własnej puli PHP." "The panel has no PHP pool of its own here."
        return
    fi
    fpm=$(fpm_of "$pool")
    pid=$(unit "$fpm" MainPID)
    if [ "${pid:-0}" -eq 0 ] || ! inside "$pid" true 2>/dev/null; then
        skip "Nie da się sprawdzić, co widzi usługa PHP." "What the PHP service sees cannot be checked."
        return
    fi
    paths=$(unit "$fpm" ReadWritePaths)
    if [ -f "$ETC/fail2ban/jail.local" ] && ! inside "$pid" test -w "$ETC/fail2ban/jail.local"; then
        missing_pl="Fail2Ban"
        [[ "$paths" == */etc/fail2ban* ]] || lost=1
    fi
    if [ -f "$ETC/postfix/main.cf" ] && ! inside "$pid" test -w "$ETC/postfix/main.cf"; then
        missing_pl+="${missing_pl:+, }Postfix"
        [[ "$paths" == */etc/postfix* ]] || lost=1
    fi
    if [ -z "$missing_pl" ]; then
        ok "Panel może zapisywać ustawienia Fail2Ban i Postfiksa." "The panel can save the settings of Fail2Ban and Postfix."
    elif [ "$lost" -eq 1 ]; then
        fail "Panel nie może zapisywać ustawień tych programów: $missing_pl." "The panel cannot save the settings of these programs: $missing_pl." \
            "mkdir -p /etc/systemd/system/$fpm.service.d && printf '[Service]\\nReadWritePaths=-/etc/fail2ban/jail.local -/etc/postfix\\n' > /etc/systemd/system/$fpm.service.d/mailpanel.conf && systemctl daemon-reload && systemctl restart $fpm"
    else
        fail "Panel nie może zapisywać ustawień tych programów, dopóki PHP nie ruszy na nowo: $missing_pl." \
            "The panel cannot save the settings of these programs until PHP starts again: $missing_pl." "systemctl restart $fpm"
    fi
}

check_panel_access() {
    local pool socket kind='' mode='' group='' fix=''
    if [ "$PANEL_USER" = www-data ] || ! pool=$(pool_file); then
        skip "Panel nie ma tu własnej puli PHP." "The panel has no PHP pool of its own here."
        return
    fi
    pool_option() { sed -n "s/^[[:space:]]*$1[[:space:]]*=[[:space:]]*//p" "$pool" | tail -n 1; }
    socket=$(pool_option listen)
    if [[ "$socket" == /* ]]; then
        read -r kind mode group < <(stat -Lc '%F %a %G' -- "$socket" 2>/dev/null)
        if [ "$kind" != socket ]; then
            skip "Usługa PHP panelu nie działa, więc nie ma czego sprawdzić." "The PHP service of the panel does not run, so there is nothing to check."
            return
        fi
        if grep -qxF -- "$group" <<<"$(id -nG www-data 2>/dev/null | tr ' ' '\n')"; then
            if [ "$group" = webfpm ]; then
                fix="gpasswd -d www-data webfpm && systemctl restart apache2 $(fpm_of "$pool")"
            elif [ "$(pool_option listen.group)" = webfpm ]; then
                fix="systemctl restart $(fpm_of "$pool")"
            fi
        elif [ $((8#$mode & 2)) -eq 0 ]; then
            ok "Inne strony na tym serwerze nie mają dostępu do panelu." "Other sites on this server cannot reach the panel."
            return
        elif [[ "$(pool_option listen.mode)" =~ ^0?660$ ]]; then
            fix="systemctl restart $(fpm_of "$pool")"
        fi
    fi
    warn "Inne strony na tym serwerze mogą uruchamiać kod jako panel i czytać jego hasła." \
        "Other sites on this server can run code as the panel and read its passwords." "$fix"
}

check_logins() {
    local user
    if [ ! -f "$POSTLOGIN" ]; then
        skip "Na tym serwerze nie ma zapisywania adresów logowań." "This server does not store the addresses of sign-ins."
        return
    fi
    needs database || return
    user=$(doveconf -h service/imap-postlogin/user 2>/dev/null)
    if ! grep -qE "script-login .*${POSTLOGIN##*/}" <<<"$(doveconf -n 2>/dev/null)"; then
        warn "Adresy logowań do skrzynek nie są zapisywane, bo Dovecot nie uruchamia skryptu $POSTLOGIN." \
            "The addresses of mailbox sign-ins are not stored, because Dovecot does not start the script $POSTLOGIN."
    elif ! grep -qi sp_register_login <<<"$(cd / && timeout 15 runuser -u "${user:-dovecot}" -- "$(command -v mariadb || command -v mysql)" \
        --defaults-extra-file=/etc/dovecot/mysql-mailpanel.cnf --connect-timeout=5 -N -B -e 'SHOW GRANTS' 2>/dev/null)"; then
        warn "Adresy logowań do skrzynek nie są zapisywane, bo skrypt nie może korzystać z bazy." \
            "The addresses of mailbox sign-ins are not stored, because the script cannot use the database." \
            "runuser -u ${user:-dovecot} -- mariadb --defaults-extra-file=/etc/dovecot/mysql-mailpanel.cnf -e 'SELECT 1'"
    else
        ok "Adresy logowań do skrzynek są zapisywane." "The addresses of mailbox sign-ins are stored."
    fi
}

timer_state() {
    installed "$1.timer" || { echo none; return; }
    active "$1.timer" || { echo off; return; }
    starts_with_server "$1.timer" || { echo off; return; }
    case "$(unit "$1.service" Result)" in success | '') echo ok ;; *) echo broken ;; esac
}

check_minute_job() {
    local job=mailpanel-tempban-expire state last
    state=$(timer_state "$job")
    if [ "$state" = broken ] && ! broken database; then
        timeout 60 systemctl start "$job.service" >/dev/null 2>&1
        state=$(timer_state "$job")
    fi
    if [ "$state" = ok ]; then
        last=$(systemctl show --timestamp=unix -p LastTriggerUSec -p ActiveEnterTimestamp --value "$job.timer" 2>/dev/null | tr -dc '0-9\n' | sort -n | tail -n 1)
        if [ "$(unit "$job.service" ConditionResult)" = no ]; then state=broken; fi
        if [ $(($(date +%s) - ${last:-0})) -gt 900 ]; then state=off; fi
    fi
    if [ "$state" = broken ] && broken database; then without database; return; fi
    case "$state" in
        none) skip "Na tym serwerze nie ma zadania panelu uruchamianego co minutę." "This server does not have the every-minute job of the panel." ;;
        ok) ok "Zadanie panelu uruchamiane co minutę działa." "The every-minute job of the panel runs." ;;
        off) fail "Zadanie panelu uruchamiane co minutę nie działa, więc blokady czasowe same się nie kończą." \
            "The every-minute job of the panel does not run, so timed bans do not end on their own." "systemctl enable --now $job.timer && systemctl restart $job.timer" ;;
        *) fail "Zadanie panelu uruchamiane co minutę kończy się błędem, więc blokady czasowe same się nie kończą." \
            "The every-minute job of the panel ends with an error, so timed bans do not end on their own." "journalctl -u $job -n 20 --no-pager" ;;
    esac
}

check_purge_job() {
    local job=mailpanel-purge-deleted
    case "$(timer_state "$job")" in
        none) skip "Na tym serwerze nie ma sprzątania skrzynek po usuniętych kontach." "This server does not clean up mailboxes of deleted accounts." ;;
        ok) ok "Skrzynki usuniętych kont są kasowane, gdy minie ich czas." "The mailboxes of deleted accounts are removed when their time is up." ;;
        off) fail "Skrzynki usuniętych kont nie są kasowane i zajmują miejsce." \
            "The mailboxes of deleted accounts are not removed and take up space." "systemctl enable --now $job.timer" ;;
        *) fail "Kasowanie skrzynek usuniętych kont kończy się błędem i zajmują one miejsce." \
            "The removal of mailboxes of deleted accounts ends with an error and they take up space." "systemctl start $job; journalctl -u $job -n 20 --no-pager" ;;
    esac
}

check_check_job() {
    if ! installed mailpanel-check.timer; then
        skip "To sprawdzenie nie ma tu swojego zegara." "This check has no timer here."
    elif active mailpanel-check.timer && starts_with_server mailpanel-check.timer; then
        ok "To sprawdzenie uruchamia się samo co dzień." "This check runs on its own every day."
    else
        warn "To sprawdzenie nie uruchamia się samo, więc o awarii nie przyjdzie mail." \
            "This check does not run on its own, so no e-mail will tell you about a failure." "systemctl enable --now mailpanel-check.timer"
    fi
}

check_queue() {
    local list all old
    installed postfix || { skip "Na tym serwerze nie ma Postfiksa." "There is no Postfix on this server."; return; }
    needs postfix || return
    if ! list=$(timeout 30 postqueue -j 2>/dev/null); then
        fail "Nie da się odczytać kolejki poczty." "The mail queue cannot be read." "postqueue -p"
        return
    fi
    read -r all old < <(grep -v '"queue_name": *"hold"' <<<"$list" | sed -n 's/.*"arrival_time": *\([0-9]*\).*/\1/p' \
        | awk -v limit="$(($(date +%s) - QUEUE_HOURS * 3600))" '{ all++; if ($1 < limit) old++ } END { print all + 0, old + 0 }')
    if [ "$old" -ge "$QUEUE_WARN" ]; then
        warn "Wielu listów nie udaje się wysłać od ponad $QUEUE_HOURS godzin, tyle ich czeka: $old." \
            "Many messages could not be sent for more than $QUEUE_HOURS hours, this many are waiting: $old." "postqueue -p | tail -n 40"
    else
        ok "Kolejka poczty nie jest zatkana, tyle listów czeka: $all." "The mail queue is not blocked, this many messages are waiting: $all."
    fi
}

check_disk() {
    local dir dirs=() used mount most=0 where=/
    for dir in / /var /var/mail /var/mail/vhosts /var/lib/mysql /var/spool/postfix; do
        [ ! -d "$dir" ] || dirs+=("$dir")
    done
    while read -r used mount; do
        [[ "$used" =~ ^([0-9]+)%$ ]] || continue
        if [ "${BASH_REMATCH[1]}" -gt "$most" ]; then most=${BASH_REMATCH[1]} where=$mount; fi
    done < <({ timeout 20 df --output=pcent,target "${dirs[@]}"; timeout 20 df --output=ipcent,target "${dirs[@]}"; } 2>/dev/null)
    if [ "$most" -ge "$DISK_FAIL" ]; then
        fail "Na dysku $where nie ma już miejsca i poczta może przestać działać, zajęte: $most%." \
            "The disk $where has no space left and mail may stop working, used: $most%." "du -xh --max-depth=2 $where | sort -h | tail -n 20"
    elif [ "$most" -ge "$DISK_WARN" ]; then
        warn "Na dysku $where kończy się miejsce, zajęte: $most%." "The disk $where is running out of space, used: $most%." \
            "du -xh --max-depth=2 $where | sort -h | tail -n 20"
    else
        ok "Na dysku jest miejsce, zajęte: $most%." "There is space on the disk, used: $most%."
    fi
}

check_clock() {
    if [ "$(systemd-detect-virt -c 2>/dev/null)" != none ]; then
        skip "Zegar ustawia tu komputer, na którym działa ten serwer." "The clock is set by the machine this server runs on."
    elif [ "$(timedatectl show -p NTPSynchronized --value 2>/dev/null)" = yes ]; then
        ok "Zegar serwera ustawia się sam." "The clock of the server sets itself."
    elif [ "$(timedatectl show -p CanNTP --value 2>/dev/null)" = yes ]; then
        warn "Zegar serwera nie ustawia się sam, więc kody z telefonu mogą przestać działać." \
            "The clock of the server does not set itself, so codes from the phone may stop working." "timedatectl set-ntp true"
    else
        warn "Zegar serwera nie ustawia się sam, więc kody z telefonu mogą przestać działać." \
            "The clock of the server does not set itself, so codes from the phone may stop working." "apt install systemd-timesyncd"
    fi
}

print_result() {
    local tag text color='' plain='' dim='' found
    if [ -t 1 ]; then plain=$'\033[0m' dim=$'\033[2m'; fi
    for NAME in "$@"; do
        found=${STATE[$NAME]}
        case "$found" in
            ok) tag=' ok ' color=$'\033[32m' ;;
            warn) tag=WARN color=$'\033[33m' ;;
            fail) tag=FAIL color=$'\033[31m' ;;
            *) tag=skip color=$dim ;;
        esac
        [ -t 1 ] || color=''
        if [ "$SCREEN" = pl ]; then text=${PL[$NAME]}; else text=${EN[$NAME]}; fi
        printf '%s[%s]%s %-13s %s\n' "$color" "$tag" "$plain" "$NAME" "$text"
        if [ -n "${FIX[$NAME]}" ]; then printf '%21s%s\n' '-> ' "${FIX[$NAME]}"; fi
    done
}

json() {
    local text=$1
    text=${text//\\/\\\\}
    text=${text//\"/\\\"}
    text=${text//[$'\001'-$'\037']/ }
    printf '"%s"' "$text"
}

write_result() {
    local file="$RESULT_DIR/check.json" new separator='' good=true
    new="$file.new"
    [ "$BROKEN" -eq 0 ] || good=false
    {
        printf '{"at":%s,"ok":%s,"items":[' "$(date +%s)" "$good"
        for NAME in "${CHECKS[@]}"; do
            printf '%s\n{"id":%s,"state":%s,"text":{"pl":%s,"en":%s},"fix":%s}' "$separator" "$(json "$NAME")" "$(json "${STATE[$NAME]}")" \
                "$(json "${PL[$NAME]}")" "$(json "${EN[$NAME]}")" "$(json "${FIX[$NAME]}")"
            separator=,
        done
        printf '\n]}\n'
    } >"$new" && chmod 644 "$new" && mv -f -- "$new" "$file"
}

readers() {
    local origin name=postmaster next map
    origin=$(postconf -hx myorigin 2>/dev/null)
    [[ "$origin" != /* ]] || origin=$(head -n 1 "$origin")
    if grep -qixF -- "$origin" <<<"$(postconf -hx mydestination 2>/dev/null | tr -s ', ' '\n')"; then
        for _ in 1 2 3 4 5; do
            next=''
            for map in $(postconf -hx alias_maps 2>/dev/null | tr ',' ' '); do
                next=$(postalias -q "$name" "$map" 2>/dev/null) && break
            done
            [ -n "$next" ] || break
            name=$next
        done
        case "$name" in postmaster | root) ;; *) echo postmaster; return ;; esac
    else
        for map in $(postconf -hx virtual_alias_maps virtual_mailbox_maps 2>/dev/null | tr ',' ' '); do
            if [ -n "$(timeout 20 postmap -q "postmaster@$origin" "${map#proxy:}" 2>/dev/null)" ]; then echo postmaster; return; fi
        done
    fi
    name=$(sql 'SELECT email FROM panel_admins ORDER BY id' 2>/dev/null)
    printf '%s\n' "${name:-postmaster}"
}

lines() {
    local text
    for NAME in "$@"; do
        if [ "$TEXT" = pl ]; then text=${PL[$NAME]}; else text=${EN[$NAME]}; fi
        printf -- '- %s\n' "$text"
        [ -z "${FIX[$NAME]}" ] || printf '    %s\n' "${FIX[$NAME]}"
    done
}

mail_text() {
    local host TEXT commands=0
    host=$(postconf -h myhostname 2>/dev/null)
    for NAME in "${NEW[@]}"; do [ -z "${FIX[$NAME]}" ] || commands=1; done
    TEXT=pl
    printf 'Serwer: %s\n\n' "$host"
    if [ "${#NEW[@]}" -gt 0 ]; then
        printf 'To przestało działać albo wymaga uwagi:\n'
        lines "${NEW[@]}"
        printf '\n'
        [ "$commands" -eq 0 ] || printf 'Wiersz pod zdaniem to polecenie do wklejenia na serwerze.\n'
        printf 'O tej samej sprawie nie przyjdzie drugi mail. Gdy będzie naprawiona, dostaniesz jeden.\n\n'
    fi
    if [ "${#REPAIRED[@]}" -gt 0 ]; then
        printf 'To znów działa:\n'
        lines "${REPAIRED[@]}"
        printf '\n'
    fi
    printf 'Pełna lista jest w panelu, na karcie „Stan serwera poczty”.\n\n----\n\n'
    TEXT=en
    printf 'Server: %s\n\n' "$host"
    if [ "${#NEW[@]}" -gt 0 ]; then
        printf 'This stopped working or needs attention:\n'
        lines "${NEW[@]}"
        printf '\n'
        [ "$commands" -eq 0 ] || printf 'The line under a sentence is a command to paste on the server.\n'
        printf 'There will be no second e-mail about the same thing. When it is repaired, you get one.\n\n'
    fi
    if [ "${#REPAIRED[@]}" -gt 0 ]; then
        printf 'This works again:\n'
        lines "${REPAIRED[@]}"
        printf '\n'
    fi
    printf 'The whole list is in the panel, on the card “Mail server health”.\n'
}

send() {
    local to=$1 subject='Serwer poczty: naprawione / Mail server: repaired'
    [ "${#NEW[@]}" -eq 0 ] || subject='Serwer poczty: coś wymaga uwagi / Mail server: something needs attention'
    for NAME in "${NEW[@]}"; do
        ! broken "$NAME" || subject='Serwer poczty: coś nie działa / Mail server: something does not work'
    done
    {
        printf 'From: RoundControl <postmaster>\nTo: %s\nSubject: =?UTF-8?B?%s?=\n' "$to" "$(printf '%s' "$subject" | base64 -w0)"
        printf 'MIME-Version: 1.0\nContent-Type: text/plain; charset=UTF-8\nContent-Transfer-Encoding: base64\nAuto-Submitted: auto-generated\n\n'
        mail_text | base64
    } | timeout 30 sendmail -i -f postmaster -- "$to" 2>/dev/null
}

service_down() { broken database || broken postfix || broken dovecot || broken fail2ban; }

tell() {
    local file="$RESULT_DIR/check.told" name state to second sent=0
    local -A told=()
    while IFS=$'\t' read -r name state; do
        [ -z "$name" ] || told[$name]=$state
    done < <(cat -- "$file" 2>/dev/null)
    NEW=() REPAIRED=()
    for name in "${CHECKS[@]}"; do
        case "${STATE[$name]}" in
            fail) [ "${told[$name]:-}" = fail ] || NEW+=("$name") ;;
            warn) [ -n "${told[$name]:-}" ] || NEW+=("$name") ;;
            ok) [ -z "${told[$name]:-}" ] || REPAIRED+=("$name") ;;
        esac
    done
    if [ $((${#NEW[@]} + ${#REPAIRED[@]})) -gt 0 ]; then
        second=$(sql "SELECT v FROM app_settings WHERE k = 'notify_email'" 2>/dev/null)
        [[ "$second" =~ ^[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+$ ]] || second=''
        for to in $(printf '%s\n' "$(readers)" "$second" | sort -u); do
            if send "$to"; then sent=1; else echo "the e-mail to $to could not be sent" >&2; fi
        done
        [ "$sent" -eq 1 ] || return 1
    fi
    for name in "${CHECKS[@]}"; do
        case "${STATE[$name]}" in
            fail | warn) printf '%s\t%s\n' "$name" "${STATE[$name]}" ;;
            skip) if [ -n "${told[$name]:-}" ] && service_down; then printf '%s\t%s\n' "$name" "${told[$name]}"; fi ;;
        esac
    done >"$file.new" && mv -f -- "$file.new" "$file"
}

look() {
    for NAME in "$@"; do
        unset "STATE[$NAME]"
        "check_${NAME//-/_}"
    done
}

RUN=0
WANTED=("${CHECKS[@]}")
if [ "$#" -eq 1 ] && [ "$1" = run ]; then
    RUN=1
elif [ "$#" -gt 0 ]; then
    for NAME in "$@"; do
        if ! among "$NAME" "${CHECKS[@]}"; then
            echo "usage: mailpanel-check [run | NAME...], the names: ${CHECKS[*]}" >&2
            exit 2
        fi
    done
    WANTED=("$@")
fi
if [ "$(id -u)" -ne 0 ]; then
    echo "mailpanel-check has to be started by root" >&2
    exit 2
fi
if ! TMP=$(mktemp -d); then
    echo "no temporary directory" >&2
    exit 2
fi
trap 'rm -rf -- "$TMP"' EXIT
if [ "$RUN" -eq 1 ]; then
    if ! mkdir -p -- "$RESULT_DIR" || ! exec 9>"$RESULT_DIR/.lock" || ! flock -w 100 9; then
        echo "$RESULT_DIR cannot be used" >&2
        exit 2
    fi
fi

PANEL_USER=$(unit mailpanel-tempban-expire.service User)
PANEL_USER=${PANEL_USER:-mailweb}
PANEL_DIR=/var/www/roundcube
if [[ "$(unit mailpanel-tempban-expire.service ExecStart)" =~ (/[^ \;]+)/app/cli/minute\.php ]]; then PANEL_DIR=${BASH_REMATCH[1]}; fi

look "${WANTED[@]}"
if [ "$RUN" -eq 1 ]; then
    AGAIN=()
    for NAME in "${CHECKS[@]}"; do
        case "${STATE[$NAME]}" in fail | warn | skip) AGAIN+=("$NAME") ;; esac
    done
    if [ "$SECONDS" -lt "$SECOND_LOOK_BEFORE" ] && { among fail "${STATE[@]}" || among warn "${STATE[@]}"; }; then
        sleep "$SECOND_LOOK"
        look "${AGAIN[@]}"
    fi
fi

BROKEN=0
PROBLEMS=()
for NAME in "${WANTED[@]}"; do
    case "${STATE[$NAME]}" in
        fail) BROKEN=1; PROBLEMS+=("$NAME") ;;
        warn) PROBLEMS+=("$NAME") ;;
    esac
done
if [ "$RUN" -eq 0 ]; then
    print_result "${WANTED[@]}"
    exit "$BROKEN"
fi
[ "${#PROBLEMS[@]}" -eq 0 ] || print_result "${PROBLEMS[@]}"
if ! write_result; then
    echo "$RESULT_DIR/check.json could not be written" >&2
    exit 2
fi
tell || true
exit "$BROKEN"
