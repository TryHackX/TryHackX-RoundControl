#!/bin/bash
# The way of a new mail server, on a clean Debian 13 with systemd: packages, Roundcube, a certificate and one run of
# install.sh; then mail_test.py uses it, install.sh runs again and has to find nothing to do, and undo.sh takes it back.
#   bash tests/server/trial.sh [ARCHIVE]     ARCHIVE: Roundcube, when it is already on the disk; KEEP=1: without undo.sh
# It turns the machine into a mail server, so it starts only where the file /etc/roundcontrol-trial exists.
# Exit codes: 0 everything works, 1 something does not, 2 not the machine for it
set -uo pipefail
export LC_ALL=C.UTF-8 DEBIAN_FRONTEND=noninteractive PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin HOME=/root

ROUNDCUBE=1.7.7
SHA256=cc9358a27cda7b3e62c4b6758897bc0f132fe58420d02b2e842be7e10a1dd3fb
DOMAIN=example.test
MAIL=mail.$DOMAIN
PANEL=panel.$DOMAIN
ADMIN=boss@$DOMAIN
RC=/var/www/roundcube
CERT=/etc/ssl/trial.pem
KEY=/etc/ssl/private/trial.key

[ -f /etc/roundcontrol-trial ] || { echo "This is not a machine for a trial (there is no /etc/roundcontrol-trial)." >&2; exit 2; }
[ "$(. /etc/os-release && echo "$ID$VERSION_ID")" = debian13 ] || { echo "This is not Debian 13." >&2; exit 2; }
package=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
work=$(mktemp -d)
cd "$work" || exit 1
good=0
bad=0

step() { printf '\n== %s (%d s)\n' "$1" "$SECONDS"; }

check() {
  local name=$1 out
  shift
  if out=$("$@" 2>&1); then
    good=$((good + 1))
    echo "  ok    $name"
    return 0
  fi
  bad=$((bad + 1))
  echo "  FAIL: $name  -> $(tail -n 12 <<<"$out" | tr '\n' ' ')"
  return 1
}

must() { check "$@" || finish; }

finish() {
  if [ "$bad" -gt 0 ]; then
    step "what the services wrote"
    journalctl -q --no-pager -b -p warning -n 60 --facility=daemon,mail,auth,authpriv,syslog,user
    for unit in 'postfix*' dovecot opendkim fail2ban 'mailpanel*' 'php*-fpm' apache2 mariadb; do
      printf -- '-- %s\n' "$unit"
      journalctl -q --no-pager -b -u "$unit" -n 25
    done
    tail -n 30 /var/log/apache2/*error.log "$RC/logs/errors.log" 2>/dev/null
  fi
  printf '\n%s: %d good, %d bad, %d s\n' "$([ "$bad" -eq 0 ] && echo OK || echo FAILED)" "$good" "$bad" "$SECONDS"
  exit "$((bad > 0))"
}

page() { curl -sS -m 30 -o /dev/null -w '%{http_code} %{redirect_url}' "$1"; }
shows() { grep -q -- "$2" <<<"$(curl -sS -m 30 "$1")"; }

# Every file with its rights and content, without what services write all the time.
files() {
  { find /etc /usr/local /var/www -xdev -type f -exec sha256sum {} +
    find /etc /usr/local /var/www -xdev -printf '%m %u:%g %y %p %l\n'
  } | grep -vE "$RC/(logs|temp)/|/etc/(ld\.so\.cache|mtab)" | sort
}
tables() { mariadb-dump --no-data --routines --skip-dump-date --skip-comments mailserver | sed 's/ AUTO_INCREMENT=[0-9]*//'; }

nothing() {
  [ -z "$1" ] && return 0
  cut -c1-160 <<<"$1" | head -n 12
  return 1
}

step "packages"
must "apt-get update" apt-get update -q
must "Apache, PHP, MariaDB and tools" apt-get install -y -q --no-install-recommends apache2 mariadb-server php-fpm php-cli php-mysql php-mbstring php-xml php-intl \
  php-curl php-zip ssl-cert sudo curl openssl python3
php=$(php -r 'echo PHP_MAJOR_VERSION . "." . PHP_MINOR_VERSION;')

step "a certificate for $MAIL, $PANEL and $DOMAIN"
printf '127.0.0.1 %s\n' "$DOMAIN $MAIL $PANEL" >> /etc/hosts
certificate() {
  openssl req -x509 -newkey ec -pkeyopt ec_paramgen_curve:prime256v1 -nodes -days 60 -subj "/CN=Trial CA" -keyout ca.key \
    -addext keyUsage=critical,keyCertSign,cRLSign -out /usr/local/share/ca-certificates/trial.crt \
    && openssl req -newkey ec -pkeyopt ec_paramgen_curve:prime256v1 -nodes -subj "/CN=$MAIL" -keyout "$KEY" -out trial.csr \
    && openssl x509 -req -in trial.csr -CA /usr/local/share/ca-certificates/trial.crt -CAkey ca.key -days 60 -out "$CERT" \
      -extfile <(printf '%s\n' basicConstraints=critical,CA:FALSE keyUsage=critical,digitalSignature extendedKeyUsage=serverAuth \
        subjectKeyIdentifier=hash authorityKeyIdentifier=keyid "subjectAltName=DNS:$MAIL,DNS:$PANEL,DNS:$DOMAIN") \
    && update-ca-certificates
}
must "made and trusted on this machine" certificate

step "Roundcube $ROUNDCUBE"
archive=${1:-$work/roundcube.tar.gz}
if [ $# -eq 0 ]; then
  must "downloaded" curl -fsSL -m 180 --retry 3 -o "$archive" \
    "https://github.com/roundcube/roundcubemail/releases/download/$ROUNDCUBE/roundcubemail-$ROUNDCUBE-complete.tar.gz"
fi
must "the archive is the official one" sha256sum -c <<<"$SHA256  $archive"
roundcube() {
  local password
  password=$(openssl rand -hex 16)
  mkdir -p "$RC" && tar -xzf "$archive" -C "$RC" --strip-components=1 --no-same-owner && rm -rf "$RC/installer" \
    && chown -R www-data:www-data "$RC/temp" "$RC/logs" || return 1
  mariadb -e "CREATE DATABASE roundcube CHARACTER SET utf8mb4; GRANT ALL ON roundcube.* TO 'roundcube'@'localhost' IDENTIFIED BY '$password'" \
    && mariadb roundcube < "$RC/SQL/mysql.initial.sql" || return 1
  cat > "$RC/config/config.inc.php" <<PHP
<?php
\$config = [];
\$config['db_dsnw'] = 'mysql://roundcube:$password@localhost/roundcube';
\$config['imap_host'] = 'ssl://$MAIL:993';
\$config['smtp_host'] = 'tls://$MAIL:587';
\$config['des_key'] = '$(openssl rand -hex 12)';
\$config['plugins'] = ['archive', 'zipdownload'];
PHP
  chown root:www-data "$RC/config/config.inc.php" && chmod 640 "$RC/config/config.inc.php"
}
must "unpacked, with a database and settings" roundcube
site() {
  cat > /etc/apache2/sites-available/mail.conf <<CONF
<VirtualHost *:80>
    ServerName $MAIL
    Redirect permanent / https://$MAIL/
</VirtualHost>
<VirtualHost *:443>
    ServerName $MAIL
    DocumentRoot $RC/public_html
    SSLEngine on
    SSLCertificateFile $CERT
    SSLCertificateKeyFile $KEY
    <Directory $RC/public_html>
        Options FollowSymLinks
        AllowOverride All
        Require all granted
    </Directory>
</VirtualHost>
<VirtualHost *:443>
    ServerName $DOMAIN
    DocumentRoot /var/www/html
    SSLEngine on
    SSLCertificateFile $CERT
    SSLCertificateKeyFile $KEY
</VirtualHost>
CONF
  a2enmod -q ssl rewrite proxy_fcgi setenvif && a2enconf -q "php$php-fpm" && a2ensite -q mail && apache2ctl configtest && systemctl restart apache2 "php$php-fpm"
}
must "Apache serves it" site
must "its own sign-in form opens" shows "https://$MAIL/" rcmloginuser

step "install.sh"
files > before
run_installer() {
  MAIL_DOMAIN=$DOMAIN MAIL_HOST=$MAIL PANEL_HOST=$PANEL ADMIN_EMAIL=$ADMIN MAIL_CERT=$CERT MAIL_KEY=$KEY PANEL_CERT=$CERT PANEL_KEY=$KEY \
    bash "$package/install.sh" --yes 2>&1
}
run_installer > first.log
rc=$?
grep -v 'shown only now' first.log
finished() { [ "$rc" -eq 0 ] || { sed -n '/^Needs attention:/,/^Copies/p' first.log; return 1; }; }
check "one run is enough" finished
files > installed
tables > tables.installed
undo=$(sed -n 's/^To go back: bash //p' first.log)
ADMIN_PASSWORD=$(sed -n "s/^.*$ADMIN, shown only now: //p" first.log)
export ADMIN_PASSWORD

step "what stands there now"
timers=(mailpanel-tempban-expire.timer mailpanel-purge-deleted.timer mailpanel-check.timer)
check "sudo: the rules are valid" visudo -c
check "sudo: the panel's user may start the panel's commands" grep -q mailpanel-f2b-apply <(sudo -l -U mailweb)
check "Dovecot: doveconf -n" doveconf -n
check "Postfix: postfix check" postfix check
check "Fail2Ban: fail2ban-client -t" fail2ban-client -t
check "systemd: the units are valid" systemd-analyze verify /etc/systemd/system/mailpanel-*.service /etc/systemd/system/mailpanel-*.timer
check "systemd: the timers run" systemctl is-active "${timers[@]}"
failed_units() { nothing "$(systemctl list-units --failed --no-legend --plain | cut -d ' ' -f 1)"; }
check "systemd: no unit has failed" failed_units
check "PHP of the panel runs as mailweb" pgrep -u mailweb -f 'pool mailweb'
check "Thunderbird finds the settings" shows "https://$DOMAIN/.well-known/autoconfig/mail/config-v1.1.xml" "$MAIL"
check "the first administrator has a password" test "${#ADMIN_PASSWORD}" -ge 12

step "a person and an administrator"
python3 "$package/tests/server/mail_test.py" "$DOMAIN" --mail="$MAIL" --panel="$PANEL" --admin="$ADMIN" --bans > mail_test.log 2>&1
rc=$?
cat mail_test.log
[ "$rc" -eq 0 ] && good=$((good + 1)) || bad=$((bad + 1))
check "the self-check finds nothing broken" mailpanel-check
errors() { nothing "$(grep -hE 'PHP (Warning|Notice|Deprecated|Fatal error|Parse error)' /var/log/apache2/*.log "/var/log/php$php-fpm.log" "$RC/logs/errors.log" 2>/dev/null)"; }
check "no PHP error in any log" errors

step "install.sh once more"
run_installer > second.log
check "ends well" test $? -eq 0
files > again
tables > tables.again
same() { nothing "$(diff "$1" "$2" | grep '^[<>]')"; }
check "changes no file" same installed again
check "changes no table" same tables.installed tables.again
if [ -n "${KEEP:-}" ]; then finish; fi

step "undo.sh"
check "ends well" bash "${undo:-/no/undo.sh}"
files > after
# Accounts, groups and packages stay, so only files that were there before are compared.
back() { nothing "$(comm -23 before after | grep -vE ' ?/etc/(passwd|group|shadow|gshadow|subuid|subgid)-?( |$)')"; }
check "every file is as it was before install.sh" back
check "Roundcube shows its own form again" shows "https://$MAIL/" rcmloginuser
check "the portal is gone" grep -qE '^(403|404) ' <(page "https://$MAIL/portal.php")
finish
