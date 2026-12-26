# shellcheck shell=bash disable=SC2034

section_timers() {
  local before=$CHANGED
  make_dir "$VAR/mail/deleted" 700 root root || return 1
  [ -d "$VAR/lib/roundcontrol" ] || make_dir "$VAR/lib/roundcontrol" 755 root root || return 1
  CHANGED=0
  put "$SRC/scripts/mailpanel-purge-deleted" "$LOCAL/sbin/mailpanel-purge-deleted" 755 root root || return 1
  unit mailpanel-purge-deleted.service && unit mailpanel-purge-deleted.timer || return 1
  unit mailpanel-tempban-expire.service && unit mailpanel-tempban-expire.timer || return 1
  unit mailpanel-check.service && unit mailpanel-check.timer || return 1
  if [ "$DRY" -eq 0 ] && [ "$CHANGED" -eq 1 ]; then systemctl daemon-reload; fi
  CHANGED=$((CHANGED | before))
  enable_unit mailpanel-purge-deleted.timer
  enable_unit mailpanel-tempban-expire.timer
  enable_unit mailpanel-check.timer
  [ "$DRY" -eq 0 ] || return 0
  if ! have_settings; then
    note "the job of every minute starts to work when .env exists (section settings)"
  elif systemctl start mailpanel-tempban-expire.service; then
    ok "the job of every minute runs as $RUN_USER"
  else
    warn "the job of every minute failed: journalctl -u mailpanel-tempban-expire.service"
  fi
}

unit() {
  put_text "$ETC/systemd/system/$1" 644 root root < <(fill "$SRC/system/systemd/$1" /var/www/roundcube "$RC_DIR" User=mailweb "User=$RUN_USER" Group=mailweb "Group=$RUN_USER")
}
