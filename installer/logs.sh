# shellcheck shell=bash disable=SC2034

section_logs() {
  local dir target="$ETC/logrotate.d/roundcontrol" other paths out
  if [ "$(rc_option log_driver)" = syslog ]; then
    ok "Roundcube writes to the journal, there is nothing to rotate"
    return 0
  fi
  need_packages logrotate || return 1
  dir=$(log_dir)
  for other in "$ETC"/logrotate.d/*; do
    if [ ! -f "$other" ] || [ "$other" = "$target" ] || ! grep -qF -- "$dir/" "$other"; then continue; fi
    paths=$(sed 's/#.*//' "$other" | grep -oE '(^|[[:space:]"])/[^[:space:]{"]+' | tr -d '" \t' | grep -vF -- "$dir/")
    if [ -n "$paths" ] && grep -qvE '^/(dev/null|usr/|bin/)' <<<"$paths"; then
      warn "$other rotates logs of Roundcube together with others: take the line with $dir out of it, then run this section again"
      return 1
    fi
    remove_file "$other" || return 1
  done
  put_text "$target" 644 root root < <(fill "$SRC/system/logrotate/roundcontrol" @LOG_DIR@ "$dir" @PANEL_USER@ "$RUN_USER") || return 1
  [ "$DRY" -eq 0 ] || return 0
  if ! out=$(logrotate -d "$target" 2>&1) || grep -qi '^error:' <<<"$out"; then
    revert_under "$ETC/logrotate.d/"
    warn "logrotate does not accept the new file, so the previous state is back: $(grep -i '^error:' <<<"$out" | head -n 1)"
    return 1
  fi
  ok "logs of Roundcube in $dir: a new file every week, the old ones for four weeks"
}
