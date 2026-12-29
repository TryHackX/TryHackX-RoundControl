# shellcheck shell=bash disable=SC2034

section_fail2ban() {
  local out file refused=""
  need_packages fail2ban python3-systemd nftables || return 1
  if ! out=$(fail2ban-client -t 2>&1); then
    warn "fail2ban-client -t reports an error before any change, so nothing was changed: $(last_lines 2 "$out")"
    return 1
  fi
  CHANGED=0
  [ -f "$ETC/fail2ban/filter.d/dovecot.local" ] || recent_failures
  for file in panel-permaban.conf panel-tempban.conf mailpanel-portal.conf dovecot.local; do
    put "$SRC/system/fail2ban/filter.d/$file" "$ETC/fail2ban/filter.d/$file" 644 root root || return 1
  done
  for file in "$VAR/log/mailpanel-permaban.log" "$VAR/log/mailpanel-tempban.log"; do
    if [ ! -e "$file" ] && ! run install -o root -g adm -m 640 /dev/null "$file"; then
      warn "$file was not created, and its jail does not start without it"
      return 1
    fi
  done
  if ! jail_local || ! panel_jails; then
    refused="a file could not be written"
  elif [ "$DRY" -eq 1 ]; then
    return 0
  elif ! out=$(fail2ban-client -t 2>&1); then
    refused=$(last_lines 3 "$out")
  fi
  if [ -n "$refused" ]; then
    revert_under "$ETC/fail2ban/"
    RESTART_PHP=0
    warn "Fail2Ban does not accept the new files, so the previous ones are back: $refused"
    return 1
  fi
  if [ "$CHANGED" -eq 1 ]; then
    touched fail2ban
    reload_fail2ban || return 1
  fi
  running_jails
}

recent_failures() {
  local list
  list=$(bash "$SRC/scripts/mailpanel-scan.sh" "$(date -d '3 days ago' +%F)" "$(date +%F)" dovecot 2>/dev/null | awk 'NR <= 10 && /^[0-9]/ { printf "%s%s (%s)", (NR > 1 ? ", " : ""), $3, $1 }')
  [ -n "$list" ] || return 0
  note "From now on wrong passwords of mail programs lead to a ban. In the last three days they came from: $list"
  note "Is one of these addresses yours? Correct the password there, or add the address to ignoreip in jail.local."
}

jail_local() {
  local file="$ETC/fail2ban/jail.local" tmp rc
  tmp=$(mktemp) || return 1
  if [ ! -e "$file" ]; then
    fill "$SRC/system/fail2ban/jail.local.example" @MAIL_BACKEND@ systemd > "$tmp"
    put "$tmp" "$file" 644 root root && RESTART_PHP=1
  else
    with_portal_jail "$file" > "$tmp"
    rewrite "$file" < "$tmp" && set_rights "$file" 644 root root
  fi
  rc=$?
  rm -f -- "$tmp"
  [ "$rc" -eq 0 ] || return 1
  for file in "$ETC"/fail2ban/jail.d/*; do
    if [ "$file" = "$ETC/fail2ban/jail.d/mailpanel.local" ] || ! has_section "$file" mailpanel-portal; then continue; fi
    if [ "$(grep -cE '^[[:space:]]*\[[^]]+\]' "$file")" -eq 1 ]; then
      remove_file "$file" || return 1
    else
      rewrite "$file" < <(without_section "$file" mailpanel-portal) || return 1
    fi
  done
}

panel_jails() {
  local file="$ETC/fail2ban/jail.local"
  if [ -f "$file" ] && has_section "$file" panel-tempban; then
    if [ "$(ini_value "$file" panel-tempban bantime)" != 90d ]; then
      warn "[panel-tempban] in $file needs bantime = 90d: a shorter one ends the bans of the panel too early"
    fi
    remove_file "$ETC/fail2ban/jail.d/mailpanel.local"
    return
  fi
  put "$SRC/system/fail2ban/jail.d/mailpanel.local" "$ETC/fail2ban/jail.d/mailpanel.local" 644 root root
}

has_section() {
  [ -f "$1" ] && awk -v want="[$2]" '{ gsub(/[ \t\r]+$/, ""); sub(/^[ \t]+/, "") } $0 == want { found = 1 } END { exit !found }' "$1"
}

ini_value() {
  awk -v want="[$2]" -v key="$3" '
    /^[ \t]*\[/ { inside = (index($0, want) > 0); next }
    inside && match($0, /^[A-Za-z0-9_.]+[ \t]*=/) {
      name = substr($0, 1, RLENGTH - 1); sub(/[ \t]+$/, "", name)
      if (name == key) { value = substr($0, RLENGTH + 1); gsub(/^[ \t]+|[ \t\r]+$/, "", value) }
    }
    END { print value }
  ' "$1"
}

without_section() {
  awk -v want="[$2]" '/^[ \t]*\[/ { skip = (index($0, want) > 0) } !skip { print }' "$1"
}

with_portal_jail() {
  local file=$1 old="" other key value section
  if has_section "$file" mailpanel-portal; then
    cat -- "$file"
    return
  fi
  for other in "$ETC"/fail2ban/jail.d/*; do
    if has_section "$other" mailpanel-portal; then old=$other; fi
  done
  section=$(awk '/^\[/ { inside = ($0 == "[mailpanel-portal]") } inside && NF && !/^#/ { print }' "$SRC/system/fail2ban/jail.local.example")
  if [ -n "$old" ]; then
    for key in port maxretry findtime bantime; do
      value=$(ini_value "$old" mailpanel-portal "$key")
      [ -z "$value" ] || section=$(JAIL_KEY="$key" JAIL_VALUE="$value" awk '
        $1 == ENVIRON["JAIL_KEY"] { print $1 " = " ENVIRON["JAIL_VALUE"]; next } { print }' <<<"$section")
    done
    value=$(ini_value "$old" mailpanel-portal ignoreip)
    [ -z "$value" ] || section+=$'\n'"ignoreip = $value"
  fi
  JAIL_SECTION="$section" awk '
    /^[ \t]*\[/ {
      auth = (index($0, "[roundcube-auth]") > 0)
      if (!done && index($0, "[DEFAULT]") == 0) {
        printf "\n%s\n%s", ENVIRON["JAIL_SECTION"], comments == "" ? "\n" : ""
        done = 1
      }
      printf "%s", comments; comments = ""
      print
      next
    }
    !done && seen && (/^[ \t]*#/ || /^[ \t]*$/) { comments = comments $0 "\n"; next }
    { seen = 1; printf "%s", comments; comments = "" }
    auth && /^enabled[ \t]*=/ { print "enabled = false"; next }
    { print }
    END { printf "%s", comments; if (!done) printf "\n%s\n", ENVIRON["JAIL_SECTION"] }
  ' "$file"
}

reload_fail2ban() {
  local out
  if ! systemctl is-active --quiet fail2ban; then
    enable_unit fail2ban.service
    return
  fi
  if out=$(fail2ban-client reload 2>&1); then
    ok "Fail2Ban reloaded"
    return 0
  fi
  warn "Fail2Ban did not reload: $(last_lines 1 "$out") (systemctl status fail2ban)"
  return 1
}

running_jails() {
  local jail list off=()
  for _ in 1 2 3 4 5 6 7 8 9 10; do
    list=$(fail2ban-client status 2>/dev/null) && break
    sleep 0.5
  done
  for jail in mailpanel-portal dovecot postfix-sasl recidive panel-permaban panel-tempban; do
    grep -qE "[[:space:],]$jail(,|$)" <<<"$list" || off+=("$jail")
  done
  if [ "${#off[@]}" -eq 0 ]; then
    ok "jails at work: mailpanel-portal, dovecot, postfix-sasl, recidive, panel-permaban, panel-tempban"
  else
    warn "these jails do not run: ${off[*]} (fail2ban-client status; switched off in jail.local?)"
  fi
}
