# shellcheck shell=bash disable=SC2034

settings_file() {
  if [ -f "$ETC/mailpanel/panel.env" ]; then printf '%s/mailpanel/panel.env' "$ETC"; else printf '%s/.env' "$RC_DIR"; fi
}

section_settings() {
  local options=(--dir="$RC_DIR" --user="$RUN_USER") wishes=()
  if ! have php; then
    warn "php was not found: apt install php-cli"
    return 1
  fi
  if [ -n "${MAIL_HOST:-}" ] && valid_domain "${MAIL_HOST,,}"; then wishes+=("MAIL_HOST=${MAIL_HOST,,}"); fi
  if have_settings; then
    change_settings "${wishes[@]}" || return 1
    if [ "$DRY" -eq 0 ] && [ "$(db_value 'SELECT COUNT(*) FROM mailserver.panel_admins')" = 0 ]; then
      warn "the panel has no administrator yet: ADMIN_EMAIL=admin@example.org php $SRC/install.php --yes --dir=$RC_DIR"
    fi
    return 0
  fi
  if [ "$DRY" -eq 1 ]; then
    would "ask for the settings and the first administrator, and write $(settings_file)"
    return 0
  fi
  if [ -z "${NEW_PASSWORD[mailpanel]:-}" ] && ! on_terminal; then
    later "write .env and add the first administrator: php $SRC/install.php --dir=$RC_DIR"
    return 0
  fi
  keep "$(settings_file)" || return 1
  [ "$YES" -eq 0 ] && on_terminal || options+=(--yes)
  if PANEL_DB_PASS="${NEW_PASSWORD[mailpanel]:-}" ADMIN_EMAIL="${ADMIN_EMAIL:-}" php "$SRC/install.php" "${options[@]}" <&"$ANSWERS"; then
    unset 'NEW_PASSWORD[mailpanel]'
    [ "${#wishes[@]}" -eq 0 ] || change_settings "${wishes[@]}"
  else
    warn "the settings are not finished: php $SRC/install.php --dir=$RC_DIR"
    return 1
  fi
}

change_settings() {
  local out command=(php "$SRC/install.php" --update --dir="$RC_DIR" --user="$RUN_USER")
  if [ "$DRY" -eq 1 ] && ! have_settings; then
    [ $# -eq 0 ] || would "write into $(settings_file): $*"
    return 0
  fi
  if ! out=$("${command[@]}" --dry-run "$@" 2>&1); then
    warn "$(settings_file) cannot be changed: $(last_lines 2 "$out")"
    return 1
  fi
  [ -n "$out" ] || return 0
  CHANGED=1
  if [ "$DRY" -eq 1 ]; then
    would "change $(settings_file): $out"
    return 0
  fi
  keep "$(settings_file)" || return 1
  if ! out=$("${command[@]}" "$@" 2>&1); then
    warn "$(settings_file) was not changed: $(last_lines 2 "$out")"
    return 1
  fi
  ok "$(settings_file): $out"
}
