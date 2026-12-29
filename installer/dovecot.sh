# shellcheck shell=bash disable=SC2034

section_dovecot() {
  local out conf="$ETC/dovecot/dovecot.conf" sieve=0
  if [ "$MAIL_PLANNED" -eq 1 ]; then
    would "add the sign-in history, the warnings about full mailboxes and the filters to the new mail server"
    return 0
  fi
  if ! have doveconf; then
    warn "Dovecot was not found: apt install dovecot-imapd dovecot-lmtpd dovecot-mysql"
    return 1
  fi
  if ! out=$(doveconf -n 2>&1); then
    warn "doveconf -n reports an error before any change, so nothing was changed: $(last_lines 1 "$out")"
    return 1
  fi
  if ! id -u vmail >/dev/null 2>&1; then
    warn "there is no account vmail, and the files for Dovecot name it as the owner of the mail: adapt system/dovecot/*.snippet by hand"
    return 1
  fi
  CHANGED=0
  sign_in_history "$out" || return 1
  fixed_pause
  quota_warning "$out" || return 1
  if sieve_filters "$out"; then sieve=1; fi
  if ! grep -qE '^[[:space:]]*!include(_try)?[[:space:]]+(/etc/dovecot/)?conf\.d/(\*|99-)' "$conf"; then
    rewrite "$conf" < <(cat -- "$conf"; printf '\n!include_try conf.d/99-roundcontrol-*.conf\n') || return 1
  fi
  if [ "$DRY" -eq 0 ] && [ "$CHANGED" -eq 1 ]; then restart_dovecot || return 1; fi
  if [ "$sieve" -eq 1 ]; then webmail_filters; fi
  [ "$DRY" -eq 1 ] || dovecot_state "$sieve"
}

dovecot_file() { put "${2:-$SRC/system/dovecot/$1.conf.snippet}" "$ETC/dovecot/conf.d/99-roundcontrol-$1.conf" 644 root root; }

sign_in_history() {
  local file="$ETC/dovecot/mysql-mailpanel.cnf" script="$LOCAL/bin/dovecot-postlogin.sh" password=""
  if [ "$(file_kv "$file" user)" = mailpostlogin ] && db --defaults-extra-file="$file" -N -B -e 'SELECT 1' >/dev/null 2>&1; then
    password=$(file_kv "$file" password)
  fi
  service_account mailpostlogin "${password:-${NEW_PASSWORD[mailpostlogin]:-}}" || return 1
  if [ -z "$password" ]; then
    put_text "$file" 400 dovecot dovecot < <(fill "$SRC/system/dovecot/mysql-mailpanel.cnf.example" HASLO_MAILPOSTLOGIN "$ACCOUNT_PASSWORD") || return 1
    sql_file sql/postlogin_grants.sql || return 1
  else
    set_rights "$file" 400 dovecot dovecot || return 1
  fi
  put "$SRC/scripts/dovecot-postlogin.sh" "$script" 750 root dovecot || return 1
  if [ "$DRY" -eq 0 ] && ! runuser -u dovecot -- test -x "$script"; then
    warn "the account dovecot cannot start $script, and with it in the configuration nobody could read mail"
    return 1
  fi
  if [[ "$1" == *"$script"* ]] && [ ! -f "$ETC/dovecot/conf.d/99-roundcontrol-postlogin.conf" ]; then return 0; fi
  dovecot_file postlogin
}

fixed_pause() {
  if fail2ban-client status dovecot >/dev/null 2>&1 && { [ "$DRY" -eq 1 ] || [ -f "$ETC/fail2ban/filter.d/dovecot.local" ]; }; then
    dovecot_file login
  else
    note "the jail dovecot does not run, so the growing pause after wrong passwords stays on in Dovecot"
  fi
}

quota_warning() {
  local name target="$ETC/dovecot/conf.d/99-roundcontrol-quota.conf" tmp rc
  name=$(sed -nE 's/^quota "(.*)" \{$/\1/p; s/^quota ([^" ]*) \{$/\1/p' <<<"$1" | head -n 1)
  if [ -z "$name" ]; then
    warn "Dovecot has no quota, so the sizes of mailboxes set in the panel have no effect"
    return 0
  fi
  if [ ! -f "$target" ] && [[ "$1" == *quota_storage_percentage* ]]; then
    note "Dovecot already has warnings about full mailboxes, they stay as they are"
    return 0
  fi
  put "$SRC/scripts/mailpanel-quota-warning.sh" "$LOCAL/bin/mailpanel-quota-warning.sh" 755 root root || return 1
  tmp=$(mktemp) || return 1
  fill "$SRC/system/dovecot/quota.conf.snippet" @QUOTA_NAME@ "$name" > "$tmp"
  dovecot_file quota "$tmp"
  rc=$?
  rm -f -- "$tmp"
  return "$rc"
}

sieve_filters() {
  if [ ! -f "$ETC/dovecot/conf.d/99-roundcontrol-sieve.conf" ] && [[ "$1" == *"sieve_script "* ]]; then
    note "Dovecot already has filters (sieve_script), they stay as they are"
    return 1
  fi
  need_packages dovecot-sieve dovecot-managesieved || return 1
  dovecot_file sieve
}

# Dovecot 2.4.1 crashes on a reload that takes a service or a socket away, so this is always a restart.
restart_dovecot() {
  local out
  touched dovecot
  if out=$(doveconf -n 2>&1 >/dev/null); then
    systemctl stop dovecot
    [ ! -f "$ETC/dovecot/conf.d/99-roundcontrol-login.conf" ] || rm -f "$RUN/dovecot/anvil-auth-penalty"
    if systemctl start dovecot && sleep 1 && doveadm service status >/dev/null 2>&1; then
      ok "Dovecot: new settings, checked and restarted"
      return 0
    fi
  fi
  revert_under "$ETC/dovecot/"
  systemctl restart dovecot
  warn "Dovecot does not accept the new settings, so the previous ones are back: $(last_lines 1 "$out")"
  return 1
}

webmail_filters() {
  if [ ! -f "$RC_DIR/config/config.inc.php" ] || [ ! -d "$RC_DIR/plugins/managesieve" ]; then
    warn "Roundcube or its plugin managesieve was not found, so the filters have no page in the webmail"
    return 0
  fi
  put "$SRC/system/roundcube/managesieve.inc.php" "$RC_DIR/config/managesieve.inc.php" 644 root root && hook_roundcube managesieve
}

dovecot_state() {
  local open
  if [ "$1" -eq 1 ]; then
    open=$(ss -H -ltn 2>/dev/null | awk '{ print $4 }' | grep -E ':(4190|2000)$' | sort -u | tr '\n' ' ')
    if [ "$open" != "127.0.0.1:4190 " ]; then
      warn "the port for filters should be open only on 127.0.0.1:4190, now: ${open:-closed} (ss -ltn)"
      return 1
    fi
  fi
  ok "Dovecot: sign-in history, warnings about full mailboxes$([ "$1" -eq 0 ] || echo ', filters and absence replies')"
}
