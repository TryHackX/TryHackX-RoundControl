# shellcheck shell=bash disable=SC2034

section_helpers() {
  local version user users=("$RUN_USER")
  if ! have php; then
    warn "php was not found (apt install php-cli): the command that saves the Fail2Ban tab needs it"
    return 1
  fi
  put "$SRC/scripts/mailpanel-scan.sh"          "$LOCAL/bin/mailpanel-scan.sh"          755 root root || return 1
  put "$SRC/scripts/update-postfix-limits.sh"   "$LOCAL/bin/update-postfix-limits.sh"   755 root root || return 1
  put "$SRC/scripts/mailpanel-delete-user.sh"   "$LOCAL/bin/mailpanel-delete-user.sh"   700 root root || return 1
  put "$SRC/scripts/mailpanel-restore-user.sh"  "$LOCAL/bin/mailpanel-restore-user.sh"  700 root root || return 1
  put "$SRC/scripts/mailpanel-f2b-apply.php"    "$LOCAL/sbin/mailpanel-f2b-apply"       755 root root || return 1
  put "$SRC/scripts/mailpanel-check.sh"         "$LOCAL/sbin/mailpanel-check"           755 root root || return 1

  version=$(sudo -V 2>/dev/null | sed -nE '1s/.* ([0-9]+(\.[0-9]+)+).*/\1/p')
  if [ -z "$version" ] || [ "$(printf '%s\n1.9.10\n' "$version" | sort -V | head -n 1)" != 1.9.10 ]; then
    warn "sudo ${version:-is missing}: the rules need sudo 1.9.10 or newer, so they were not installed"
    return 1
  fi
  sudo_rules || return 1
  [ "$APACHE_USER" = "$RUN_USER" ] || users+=("$APACHE_USER")
  for user in "${users[@]}"; do old_sudo_rules "$user"; done
  try_helpers
}

sudo_rules() {
  local tmp rc=0 target="$ETC/sudoers.d/mailpanel"
  tmp=$(mktemp) || return 1
  fill "$SRC/system/sudoers.d/mailpanel" "User_Alias ROUNDCONTROL_USER = mailweb" "User_Alias ROUNDCONTROL_USER = $RUN_USER" > "$tmp"
  if ! grep -qx "User_Alias ROUNDCONTROL_USER = $RUN_USER" "$tmp"; then
    warn "system/sudoers.d/mailpanel has no User_Alias line, so the sudo rules were not installed"
    rc=1
  elif cmp -s -- "$tmp" "$target" && [ "$(rights "$target")" = "440 root root" ]; then
    :
  elif [ "$DRY" -eq 1 ]; then
    CHANGED=1
    would "write $target (rules for $RUN_USER)"
  else
    CHANGED=1
    install_sudoers_file "$tmp" "$target" || rc=1
  fi
  rm -f -- "$tmp"
  return "$rc"
}

# A mistake here locks out every user of sudo, so the whole configuration is checked before and after.
install_sudoers_file() {
  local from=$1 to=$2 stage="$2.new" why
  if ! visudo -c >/dev/null 2>&1; then
    warn "visudo -c reports an error before any change, so the sudo rules were not touched: repair that first"
    return 1
  fi
  if ! visudo -cf "$from" >/dev/null 2>&1; then
    warn "visudo refuses the new rules, so nothing was changed"
    return 1
  fi
  keep "$to" || return 1
  if ! install -o root -g root -m 440 "$from" "$stage" || ! mv -f -- "$stage" "$to"; then
    rm -f -- "$stage"
    warn "$to was not written"
    return 1
  fi
  if visudo -c >/dev/null 2>&1; then
    ok "$to (rules for $RUN_USER, visudo -c passed)"
    return 0
  fi
  why=$(visudo -c 2>&1 | grep -v 'parsed OK$' | head -n 3 | tr '\n' ' ')
  revert "$to"
  warn "together with the other files of sudo the new rules are an error, so the previous state is back: $why"
  visudo -c >/dev/null 2>&1 || warn "visudo -c STILL reports an error: repair it before you close this root shell"
  return 1
}

old_sudo_rules() {
  local user=$1 found
  if found=$(WEB_USER="$user" bash "$SRC/scripts/mailpanel-sudoers-cleanup.sh" 2>&1); then return 0; fi
  if [ "$DRY" -eq 1 ]; then
    would "offer to switch off old sudo rules of $user:"
    printf '%s\n' "$found" | sed 's/^/    /'
    return 0
  fi
  printf '%s\n' "$found" | sed 's/^/    /'
  if ! ask "  These older sudo rules of $user let it run more than the panel needs. Switch them off (with copies in /root)?" \
      || ! WEB_USER="$user" bash "$SRC/scripts/mailpanel-sudoers-cleanup.sh" --apply; then
    warn "older sudo rules of $user are still in force: WEB_USER=$user bash $SRC/scripts/mailpanel-sudoers-cleanup.sh"
  fi
}

try_helpers() {
  local answer
  [ "$DRY" -eq 0 ] || return 0
  answer=$(runuser -u "$RUN_USER" -- sudo -n "$LOCAL/bin/update-postfix-limits.sh" 2>&1)
  if [[ "$answer" == *"Inputs must be integers"* ]]; then
    ok "$RUN_USER can start the commands of the panel"
  else
    warn "$RUN_USER cannot start the commands of the panel: ${answer:-no answer} (sudo -l -U $RUN_USER)"
  fi
  [ -f "$ETC/fail2ban/jail.local" ] || return 0
  answer=$(systemd-run --quiet --wait --pipe --collect -p ProtectSystem=full -p ReadWritePaths="$ETC/fail2ban/jail.local" \
    "$LOCAL/sbin/mailpanel-f2b-apply" --selftest 2>&1)
  [ "$answer" = "selftest ok" ] || warn "mailpanel-f2b-apply cannot write jail.local from PHP-FPM: ${answer:-no answer}"
  answer=$(runuser -u "$RUN_USER" -- sudo -n "$LOCAL/sbin/mailpanel-f2b-apply" 2>&1 < "$ETC/fail2ban/jail.local")
  [ "$answer" = unchanged ] || warn "the Fail2Ban tab cannot save: ${answer:-no answer}"
}
