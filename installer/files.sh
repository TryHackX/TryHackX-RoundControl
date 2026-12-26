# shellcheck shell=bash disable=SC2034

SECRET_COPIES=(-name 'config.inc.php.*' -o -name 'config.inc.php~' -o -name 'config.old.php' -o -name '*.pre-*' -o -name '.env.*' ! -name '.env.example')

rc_option() {
  local file="$RC_DIR/config/config.inc.php"
  [ -f "$file" ] || return 0
  grep -E "^[[:space:]]*\\\$config\[['\"]$1['\"]\][[:space:]]*=" "$file" | tail -n 1 \
    | sed -nE "s/^[^=]*=[[:space:]]*['\"]([^'\"]*)['\"][[:space:]]*;.*/\1/p"
}

log_dir() {
  local dir
  dir=$(rc_option log_dir)
  dir=${dir%/}
  if [[ "$dir" =~ ^/[A-Za-z0-9._/-]+$ ]] && [[ "$dir" != *..* ]]; then printf '%s' "$dir"; else printf '%s/logs' "$RC_DIR"; fi
}

own_log_dir() {
  local dir
  dir=$(log_dir)
  if [ "$dir" = "$RC_DIR/logs" ] || [[ "${dir##*/}" =~ ^(roundcube|rcube|webmail) ]]; then printf '%s' "$dir"; fi
}

writable_for() {
  local user=$1 dir file old
  while IFS= read -r dir; do
    if [ ! -d "$dir" ] || { id -u "$user" >/dev/null 2>&1 && [ -z "$(find "$dir" \( ! -user "$user" -o ! -group "$user" \) -print -quit)" ]; }; then continue; fi
    CHANGED=1
    if [ "$DRY" -eq 1 ]; then
      would "give $dir to $user"
      continue
    fi
    old=$(stat -c %U:%G -- "$dir")
    chown -R "$user:$user" "$dir" || { warn "$dir was not given to $user"; return 1; }
    undo_step chown -R "$old" "$dir"
    ok "$dir belongs to $user"
  done < <(printf '%s\n' "$RC_DIR/temp" "$RC_DIR/logs" "$(own_log_dir)" | sort -u)
  for file in "$RC_DIR/config/config.inc.php" "$RC_DIR/plugins/password/config.inc.php" "$RC_DIR/.env" "$ETC/mailpanel/panel.env"; do
    if [ -f "$file" ] && [ ! -L "$file" ]; then set_rights "$file" 640 root "$user" || return 1; fi
  done
  [ ! -d "$ETC/mailpanel" ] || set_rights "$ETC/mailpanel" 750 root "$user"
}

section_files() {
  webroot_links || return 1
  writable_for "$RUN_USER" || return 1
  if ask "  Everything else in $RC_DIR belongs to root, so PHP cannot change its own code. Go on?"; then
    code_of_root
  else
    warn "the owners in $RC_DIR stay as they are: files of $RUN_USER can be changed through a flaw in any page"
  fi
  secret_copies
  [ "$DRY" -eq 1 ] || [ -d "$VAR/lib/roundcontrol" ] || install -d -o root -g root -m 755 "$VAR/lib/roundcontrol"
  make_dir "$VAR/lib/roundcontrol/lang" 750 "$RUN_USER" "$RUN_USER"
}

webroot_links() {
  local name
  if [ ! -d "$RC_DIR/public_html" ]; then
    note "$RC_DIR has no public_html (Roundcube 1.6): the site itself is $RC_DIR, protected by .htaccess (AllowOverride All)"
    return 0
  fi
  for name in assets portal.php panel; do
    [ "$(readlink "$RC_DIR/public_html/$name")" != "$RC_DIR/$name" ] || continue
    CHANGED=1
    if [ "$DRY" -eq 1 ]; then
      would "link $RC_DIR/public_html/$name to $RC_DIR/$name"
    elif keep "$RC_DIR/public_html/$name" && ln -sfn "$RC_DIR/$name" "$RC_DIR/public_html/$name"; then
      ok "$RC_DIR/public_html/$name -> $RC_DIR/$name"
    else
      warn "$RC_DIR/public_html/$name was not created"
      return 1
    fi
  done
}

not_of_root() {
  find "$RC_DIR" \( -path "$RC_DIR/temp" -o -path "$RC_DIR/logs" \) -prune -o ! -type l \( ! -user root -o -perm /022 \) -print "$@"
}

code_of_root() {
  local left
  if [ -n "$(not_of_root -quit)" ]; then
    CHANGED=1
    if [ "$DRY" -eq 1 ]; then
      would "give $(not_of_root | wc -l) files and directories in $RC_DIR to root and take the right to write from everyone else"
      return 0
    fi
    find "$RC_DIR" \( -path "$RC_DIR/temp" -o -path "$RC_DIR/logs" \) -prune -o ! -user root -exec chown -h root:root {} +
    find "$RC_DIR" \( -path "$RC_DIR/temp" -o -path "$RC_DIR/logs" \) -prune -o ! -type l -perm /022 -exec chmod go-w {} +
    writable_for "$RUN_USER"
    if [ -n "$(not_of_root -quit)" ]; then
      warn "still not owned by root, or writable for others: $(not_of_root 2>/dev/null | head -n 5 | tr '\n' ' ')"
    else
      ok "$RC_DIR belongs to root, only temp/ and logs/ to $RUN_USER"
    fi
  fi
  [ "$DRY" -eq 0 ] || return 0
  left=$(runuser -u "$RUN_USER" -- find "$RC_DIR" \( -path "$RC_DIR/temp" -o -path "$RC_DIR/logs" \) -prune -o -type f ! -readable \
    ! \( "${SECRET_COPIES[@]}" \) -print 2>/dev/null | head -n 5)
  [ -z "$left" ] || warn "$RUN_USER cannot read: $(tr '\n' ' ' <<<"$left")(chown root:$RUN_USER and chmod 640)"
}

secret_copies() {
  local dir file
  for dir in "$RC_DIR" "$RC_DIR/config" "$RC_DIR/plugins/password"; do
    [ -d "$dir" ] || continue
    while IFS= read -r -d '' file; do
      set_rights "$file" 600 root root
    done < <(find "$dir" -maxdepth 1 -type f \( "${SECRET_COPIES[@]}" \) ! -name '*.dist' ! -name '*.example' ! -name '*.sample' -print0)
  done
}
