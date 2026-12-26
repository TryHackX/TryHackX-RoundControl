# shellcheck shell=bash disable=SC2034

SOCKET_GROUP=webfpm
RESTART_PHP=0

fpm_versions() {
  local dir version
  for dir in "$ETC"/php/*/fpm/pool.d; do
    version=${dir#"$ETC/php/"}
    version=${version%%/*}
    if [ -d "$dir" ] && [[ "$version" =~ ^[0-9]+\.[0-9]+$ ]]; then echo "$version"; fi
  done | sort -V
}

detect_php_ver() {
  local version found="" all
  all=$(fpm_versions)
  for version in $all; do
    if systemctl is-active --quiet "php$version-fpm"; then found=$version; fi
  done
  if [ -z "$found" ] && [ "$(grep -c . <<<"$all")" -eq 1 ]; then found=$all; fi
  printf '%s' "$found"
}

pool_socket() { printf '%s/php/php%s-fpm-%s.sock' "$RUN" "$PHP_VER" "$PANEL_USER"; }
pool_file()   { printf '%s/php/%s/fpm/pool.d/%s.conf' "$ETC" "$PHP_VER" "$PANEL_USER"; }
sandbox_file() { printf '%s/systemd/system/php%s-fpm.service.d/mailpanel.conf' "$ETC" "$PHP_VER"; }

pool_ready() {
  local file sites=()
  if [ "$PANEL_USER" = "$APACHE_USER" ] || [ -z "$PHP_VER" ] || [ ! -f "$(pool_file)" ] || ! id -u "$PANEL_USER" >/dev/null 2>&1; then
    return 1
  fi
  mapfile -t sites < <(webmail_sites)
  for file in "${sites[@]}"; do
    if grep -qF "unix:$(pool_socket)|" "$file"; then return 0; fi
  done
  return 1
}

find_run_user() {
  local file sites=()
  RUN_USER=$APACHE_USER
  id -u "$PANEL_USER" >/dev/null 2>&1 || return 0
  mapfile -t sites < <(webmail_sites)
  for file in "${sites[@]}"; do
    if grep -qF -- "-fpm-$PANEL_USER.sock|" "$file"; then RUN_USER=$PANEL_USER; fi
  done
}

section_php() {
  local out
  if [ -z "$PHP_VER" ] || ! have "php-fpm$PHP_VER"; then
    warn "PHP-FPM was not found: apt install php-fpm (or name the version: PHP_VER=8.4)"
    return 1
  fi
  if ! have apache2ctl; then
    warn "Apache was not found: apt install apache2"
    return 1
  fi
  if ! out=$("php-fpm$PHP_VER" -t 2>&1); then
    warn "php-fpm$PHP_VER -t reports an error before any change, so nothing was changed: $(last_lines 1 "$out")"
    return 1
  fi
  if ! out=$(apache2ctl configtest 2>&1); then
    warn "apache2ctl configtest reports an error before any change, so nothing was changed: $(last_lines 2 "$out")"
    return 1
  fi
  if [ "$PANEL_USER" = "$APACHE_USER" ]; then
    warn "PANEL_USER=$PANEL_USER: Roundcube and the panel share PHP with every other site here, so a flaw in any of them opens the mail panel"
  elif [ -z "$(webmail_sites)" ]; then
    warn "no enabled Apache site has DocumentRoot $RC_DIR/public_html (or $RC_DIR), so the pool was not created"
    return 1
  elif grep -qx "$SOCKET_GROUP" <<<"$(id -nG "$APACHE_USER" | tr ' ' '\n')"; then
    warn "$APACHE_USER is a member of $SOCKET_GROUP, so every site can reach PHP of the panel: gpasswd -d $APACHE_USER $SOCKET_GROUP, then run this section again"
    return 1
  fi

  if [ "$DRY" -eq 1 ]; then
    CHANGED=0
    write_php
    [ "$CHANGED" -eq 0 ] || would "restart Apache and PHP-FPM $PHP_VER: every site of this server is away for a few seconds"
    RUN_USER=$PANEL_USER
    RESTART_PHP=0
    return
  fi
  CHANGED=0
  DRY=1
  write_php >/dev/null
  DRY=0
  if [ "$CHANGED" -eq 0 ]; then
    ok "PHP $PHP_VER: pool $PANEL_USER, socket for the group $SOCKET_GROUP, exceptions in /etc: nothing to change"
  elif ask "  Apache and PHP-FPM $PHP_VER have to restart: every site of this server is away for a few seconds. Go on?"; then
    if write_php && restart_php; then
      RESTART_PHP=0
    else
      undo_php
      return 1
    fi
  else
    warn "PHP was not changed: Roundcube and the panel run as $RUN_USER"
    return 1
  fi
  find_run_user
  old_php_versions
}

write_php() {
  local file bad=0
  if [ "$PANEL_USER" != "$APACHE_USER" ]; then
    socket_group && need_modules proxy_fcgi headers rewrite expires || return 1
    need_user "$PANEL_USER" --user-group || return 1
    make_dir "$VAR/lib/php/sessions-$PANEL_USER" 700 "$PANEL_USER" "$PANEL_USER" || return 1
    put_text "$(pool_file)" 644 root root < <(fill "$SRC/system/php-fpm/roundcontrol-pool.conf" @POOL@ "$PANEL_USER" @PANEL_USER@ "$PANEL_USER" \
      @SOCKET@ "$(pool_socket)" @SESSION_DIR@ "/var/lib/php/sessions-$PANEL_USER") || return 1
    opcache_rights || return 1
    rewrite "$ETC/apache2/envvars" < <(apache_group) || return 1
    while IFS= read -r file; do
      rewrite "$file" < <(site_with_pool "$file") || bad=1
    done < <(site_files)
    [ "$bad" -eq 0 ] || return 1
    writable_for "$PANEL_USER" || return 1
  fi
  [ "$DRY" -eq 1 ] || mkdir -p "$(dirname "$(sandbox_file)")"
  put_text "$(sandbox_file)" 644 root root <<'UNIT'
# The panel's commands started through sudo see /etc as PHP-FPM does: read-only, apart from these two paths.
[Service]
ReadWritePaths=-/etc/fail2ban/jail.local -/etc/postfix
UNIT
}

socket_group() {
  if ! getent group "$SOCKET_GROUP" >/dev/null; then
    CHANGED=1
    run groupadd --system "$SOCKET_GROUP" || { warn "the group $SOCKET_GROUP was not created"; return 1; }
  fi
  if ! grep -qx "$APACHE_USER" <<<"$(getent group "$APACHE_USER" | cut -d: -f4 | tr ',' '\n')"; then
    CHANGED=1
    run usermod -aG "$APACHE_USER" "$APACHE_USER" || { warn "$APACHE_USER was not added to its own group"; return 1; }
  fi
}

opcache_rights() {
  local info
  info=$("php-fpm$PHP_VER" -i 2>/dev/null)
  if grep -q '^opcache.validate_permission => On' <<<"$info"; then return 0; fi
  put_text "$ETC/php/$PHP_VER/fpm/conf.d/90-roundcontrol.ini" 644 root root <<'INI'
; Without this another site could read the passwords of Roundcube from the memory that all PHP pools share.
opcache.validate_permission = 1
INI
}

apache_group() {
  awk -v line="export APACHE_RUN_GROUP=$SOCKET_GROUP" '
    /^[ \t]*export[ \t]+APACHE_RUN_GROUP=/ { if (!done) print line; done = 1; next }
    { print }
    END { if (!done) print line }
  ' "$ETC/apache2/envvars"
}

site_with_pool() {
  RC_ROOT="$RC_DIR" RC_MARK="-fpm-$PANEL_USER.sock|" RC_SOCKET="$(pool_socket)" \
  RC_BLOCK="$(fill "$SRC/system/apache/roundcontrol-fpm-handler.conf" @SOCKET@ "$(pool_socket)" @PANEL_USER@ "$PANEL_USER" @RC_DIR@ "$RC_DIR")" awk '
    BEGIN { root = ENVIRON["RC_ROOT"]; mark = ENVIRON["RC_MARK"]; block = ENVIRON["RC_BLOCK"]; socket = ENVIRON["RC_SOCKET"] }
    function path(word) { gsub(/["<>]/, "", word); sub(/\/+$/, "", word); return word }
    function flush() { printf "%s", comments; comments = "" }
    /^[ \t]*<VirtualHost[ \t>]/ { inside = 1; ours = 0; done = 0 }
    inside && /^[ \t]*DocumentRoot[ \t]/ { if (path($2) == root || path($2) == root "/public_html") ours = 1 }
    inside && !held && $1 == "<Directory" && path($2) == root { held = 1; text = "" }
    held {
      text = text $0 "\n"
      if ($0 !~ /^[ \t]*<\/Directory>/) next
      held = 0
      if (!ours || index(text, mark) == 0) { flush(); printf "%s", text; next }
      sub(/[ \t]*# RoundControl:.*/, "", comments)
      flush()
      if (!done) print block
      done = 1
      next
    }
    /^[ \t]*<\/VirtualHost>/ { flush(); if (inside && ours && !done) print block; inside = 0 }
    /^[ \t]*#/ { comments = comments $0 "\n"; next }
    {
      flush()
      if ((at = index($0, mark)) > 0 && (from = index($0, "unix:")) > 0 && from < at) $0 = substr($0, 1, from + 4) socket substr($0, at + length(mark) - 1)
      print
    }
    END { flush() }
  ' "$1"
}

restart_php() {
  local out socket
  if ! out=$("php-fpm$PHP_VER" -t 2>&1); then
    warn "php-fpm$PHP_VER -t refuses the new files: $(last_lines 1 "$out")"
    return 1
  fi
  if ! out=$(apache2ctl configtest 2>&1); then
    warn "apache2ctl configtest refuses the new files: $(last_lines 2 "$out")"
    return 1
  fi
  touched apache2
  touched "php$PHP_VER-fpm"
  systemctl daemon-reload
  if ! systemctl restart apache2 || ! systemctl restart "php$PHP_VER-fpm"; then
    warn "Apache or PHP-FPM did not start: systemctl status apache2 php$PHP_VER-fpm"
    return 1
  fi
  if [ "$PANEL_USER" = "$APACHE_USER" ]; then
    ok "Apache and PHP-FPM $PHP_VER restarted"
    return 0
  fi
  socket=$(pool_socket)
  for _ in $(seq 1 20); do
    [ ! -S "$socket" ] || break
    sleep 0.5
  done
  if [ "$(rights "$socket")" != "660 root $SOCKET_GROUP" ]; then
    warn "the socket $socket is missing or has the wrong rights ($(rights "$socket"), expected 660 root $SOCKET_GROUP)"
    return 1
  fi
  if [[ $'\n'"$(ps -o group= -C apache2)" != *$'\n'"$SOCKET_GROUP"* ]]; then
    warn "Apache does not run in the group $SOCKET_GROUP, so it cannot reach $socket"
    return 1
  fi
  # shellcheck disable=SC2016
  if runuser -u "$APACHE_USER" -- php -r 'exit(@stream_socket_client("unix://" . $argv[1]) ? 0 : 1);' "$socket" >/dev/null 2>&1; then
    warn "$APACHE_USER can still open $socket, so another site of this server could reach PHP of the panel"
    return 1
  fi
  ok "Apache and PHP-FPM $PHP_VER restarted: only Apache can open $socket"
}

undo_php() {
  local file files=()
  while IFS= read -r file; do files+=("$file"); done < <(site_files)
  revert "$(pool_file)" "$ETC/php/$PHP_VER/fpm/conf.d/90-roundcontrol.ini" "$ETC/apache2/envvars" "$(sandbox_file)" "${files[@]}"
  writable_for "$APACHE_USER"
  systemctl daemon-reload
  systemctl restart apache2
  systemctl restart "php$PHP_VER-fpm"
  find_run_user
  warn "the previous PHP and Apache files are back: Roundcube and the panel run as $RUN_USER"
}

old_php_versions() {
  local version pool
  for version in $(fpm_versions); do
    pool="$ETC/php/$version/fpm/pool.d/$PANEL_USER.conf"
    if [ "$version" = "$PHP_VER" ] || [ "$PANEL_USER" = "$APACHE_USER" ] || [ ! -f "$pool" ]; then continue; fi
    ask "  PHP $version still has a pool $PANEL_USER that nothing uses any more. Remove it?" || continue
    remove_file "$pool" || continue
    if [ "$DRY" -eq 0 ] && systemctl is-active --quiet "php$version-fpm"; then
      touched "php$version-fpm"
      systemctl reload "php$version-fpm"
    fi
  done
  for version in "$ETC"/systemd/system/php*-fpm.service.d/mailpanel.conf; do
    if [ ! -f "$version" ] || [ "$version" = "$(sandbox_file)" ]; then continue; fi
    remove_file "$version" || continue
    [ "$DRY" -eq 1 ] || { rmdir "${version%/*}" 2>/dev/null; systemctl daemon-reload; }
  done
}

finish_php() {
  [ "$RESTART_PHP" -eq 1 ] || return 0
  if [ -z "$PHP_VER" ] || ! systemctl is-active --quiet "php$PHP_VER-fpm"; then return 0; fi
  if [ "$DRY" -eq 1 ]; then
    would "restart php$PHP_VER-fpm, so that the panel can write the new jail.local"
  elif ask "PHP-FPM $PHP_VER has to restart, so that the panel can write the new jail.local (a few seconds). Now?" && systemctl restart "php$PHP_VER-fpm"; then
    ok "PHP-FPM $PHP_VER restarted"
  else
    later "systemctl restart php$PHP_VER-fpm (until then the Fail2Ban tab cannot save)"
  fi
}
