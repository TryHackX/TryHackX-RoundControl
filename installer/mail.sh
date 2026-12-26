# shellcheck shell=bash disable=SC2034

section_mail() {
  local cert="${MAIL_CERT:-}" key="${MAIL_KEY:-}" dir password
  if [ -n "$(postconf -h virtual_mailbox_maps 2>/dev/null)" ]; then
    ok "Postfix already serves mailboxes from a database: the base settings stay as they are"
    return 0
  fi
  if [[ "$(doveconf -n 2>/dev/null)" == *'passdb sql {'* ]]; then
    ok "Dovecot already reads mailboxes from a database: the base settings stay as they are"
    return 0
  fi
  if ! ask_value MAIL_HOST "The name of this mail server, for example mail.example.org (it needs a DNS record and a certificate)" valid_domain; then
    later "set up Postfix and Dovecot: MAIL_HOST=mail.example.org bash install.sh --only=mail"
    return 0
  fi
  MAIL_DOMAIN=${MAIL_DOMAIN:-$(db_value 'SELECT LOWER(name) FROM mailserver.virtual_domains ORDER BY id LIMIT 1')}
  if ! valid_domain "$MAIL_DOMAIN"; then
    warn "there is no mail domain yet: MAIL_DOMAIN=example.org bash install.sh --only=database,mail"
    return 1
  fi
  if [ -z "$cert" ] || [ -z "$key" ]; then
    if ! dir=$(certificate_for "$MAIL_HOST"); then
      warn "$MAIL_HOST has no certificate in $ETC/letsencrypt/live. Get one first (certbot certonly --standalone -d $MAIL_HOST) or name the files: MAIL_CERT=... MAIL_KEY=..."
      return 1
    fi
    cert="$dir/fullchain.pem"
    key="$dir/privkey.pem"
  fi
  need_packages postfix postfix-mysql dovecot-imapd dovecot-lmtpd dovecot-mysql opendkim opendkim-tools || return 1
  service_account mailuser "${NEW_PASSWORD[mailuser]:-}" || return 1
  password=$ACCOUNT_PASSWORD

  if ! getent passwd vmail >/dev/null; then
    run groupadd --gid 5000 vmail || return 1
    run useradd --uid 5000 --gid vmail --no-create-home --home-dir "$VAR/mail" --shell /usr/sbin/nologin vmail || return 1
  fi
  make_dir "$VAR/mail/vhosts" 750 vmail vmail || return 1
  new_dkim_key || return 1
  new_postfix "$cert" "$key" "$password" || return 1
  put_text "$ETC/dovecot/dovecot.conf" 600 root root \
    < <(fill "$SRC/system/mail-server/dovecot.conf" @MAIL_DOMAIN@ "$MAIL_DOMAIN" @PASSWORD@ "$password" @CERT@ "$cert" @KEY@ "$key") || return 1
  renewed_certificates
  start_mail || return 1
  unset 'NEW_PASSWORD[mailuser]'
}

new_postfix() {
  local cert=$1 key=$2 password=$3 line service map
  local -A query=(
    [mysql-virtual-mailbox-domains.cf]="SELECT 1 FROM virtual_domains WHERE name='%s'"
    [mysql-virtual-mailbox-maps.cf]="SELECT 1 FROM virtual_users WHERE email='%s'"
    [mysql-virtual-alias-maps.cf]="SELECT destination FROM virtual_aliases WHERE source='%s'"
  )
  for map in "${!query[@]}"; do
    put_text "$ETC/postfix/$map" 640 root postfix <<MAP || return 1
user = mailuser
password = $password
hosts = 127.0.0.1
dbname = mailserver
query = ${query[$map]}
MAP
  done
  if [ "$DRY" -eq 1 ]; then
    would "set $(grep -c '^[a-z]' "$SRC/system/mail-server/main.cf") options of Postfix (system/mail-server/main.cf) and open the ports 587 and 465"
    return 0
  fi
  keep "$ETC/postfix/main.cf" "$ETC/postfix/master.cf" || return 1
  while IFS= read -r line; do
    postconf -e "$line" || return 1
  done < <(fill "$SRC/system/mail-server/main.cf" @MAIL_HOST@ "$MAIL_HOST" @MAIL_DOMAIN@ "$MAIL_DOMAIN" @CERT@ "$cert" @KEY@ "$key" | grep '^[a-z]')
  postconf -M -e "submission/inet=submission inet n - y - - smtpd" "submissions/inet=submissions inet n - y - - smtpd" || return 1
  postconf -P -e submission/inet/syslog_name=postfix/submission submission/inet/smtpd_tls_security_level=encrypt \
    submissions/inet/syslog_name=postfix/submissions submissions/inet/smtpd_tls_wrappermode=yes || return 1
  for service in submission submissions; do
    postconf -P -e "$service/inet/smtpd_sasl_auth_enable=yes" "$service/inet/smtpd_client_restrictions=permit_sasl_authenticated,reject" \
      "$service/inet/smtpd_soft_error_limit=1" "$service/inet/smtpd_hard_error_limit=3" "$service/inet/smtpd_client_auth_rate_limit=5" || return 1
  done
  ok "Postfix: 25 for other servers, 587 and 465 for people who sign in"
}

new_dkim_key() {
  local dir="$ETC/opendkim/keys/$MAIL_DOMAIN"
  put_text "$ETC/opendkim.conf" 644 root root <<'CONF' || return 1
Syslog                  yes
SyslogSuccess           yes
UMask                   007
Mode                    sv
Socket                  inet:8891@localhost
PidFile                 /run/opendkim/opendkim.pid
UserID                  opendkim
SignatureAlgorithm      rsa-sha256
Canonicalization        relaxed/simple
KeyTable                refile:/etc/opendkim/KeyTable
SigningTable            refile:/etc/opendkim/SigningTable
ExternalIgnoreList      refile:/etc/opendkim/TrustedHosts
InternalHosts           refile:/etc/opendkim/TrustedHosts
CONF
  [ -d "$ETC/opendkim" ] || make_dir "$ETC/opendkim" 755 root root || return 1
  [ -d "$ETC/opendkim/keys" ] || make_dir "$ETC/opendkim/keys" 755 root root || return 1
  make_dir "$dir" 750 opendkim opendkim || return 1
  if [ ! -f "$dir/mail.private" ]; then
    run runuser -u opendkim -- opendkim-genkey -b 2048 -s mail -d "$MAIL_DOMAIN" -D "$dir" || { warn "opendkim-genkey failed"; return 1; }
  fi
  put_text "$ETC/opendkim/KeyTable" 640 root opendkim <<<"mail._domainkey.$MAIL_DOMAIN $MAIL_DOMAIN:mail:$dir/mail.private" || return 1
  put_text "$ETC/opendkim/SigningTable" 640 root opendkim <<<"*@$MAIL_DOMAIN mail._domainkey.$MAIL_DOMAIN" || return 1
  put_text "$ETC/opendkim/TrustedHosts" 640 root opendkim < <(printf '%s\n' 127.0.0.1 ::1 localhost "$MAIL_DOMAIN" "*.$MAIL_DOMAIN") || return 1
  later "add the DKIM record to DNS: cat $dir/mail.txt"
}

renewed_certificates() {
  [ -d "$ETC/letsencrypt" ] || return 0
  [ -d "$ETC/letsencrypt/renewal-hooks/deploy" ] || run mkdir -p "$ETC/letsencrypt/renewal-hooks/deploy" || return 1
  put_text "$ETC/letsencrypt/renewal-hooks/deploy/roundcontrol.sh" 755 root root <<'SH'
#!/bin/sh
systemctl reload postfix dovecot apache2
SH
}

start_mail() {
  local out
  if [ "$DRY" -eq 1 ]; then
    MAIL_PLANNED=1
    return 0
  fi
  if ! out=$(doveconf -n 2>&1 >/dev/null) || ! out=$(postfix check 2>&1); then
    warn "the new settings of the mail server have an error: $(last_lines 2 "$out")"
    return 1
  fi
  touched postfix
  touched dovecot
  systemctl enable opendkim postfix dovecot >/dev/null 2>&1
  if ! systemctl restart opendkim dovecot postfix; then
    warn "a mail service did not start: systemctl status opendkim dovecot postfix"
    return 1
  fi
  ok "Postfix, Dovecot and OpenDKIM serve $MAIL_DOMAIN as $MAIL_HOST"
}
