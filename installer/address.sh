# shellcheck shell=bash disable=SC2034

PANEL_ROOT=/var/www/roundcontrol-panel

section_address() {
  local site="$ETC/apache2/sites-available/roundcontrol-panel.conf" name webmail cert="${PANEL_CERT:-}" key="${PANEL_KEY:-}" page out
  if [ -z "${PANEL_HOST:-}" ] && [ -f "$site" ]; then PANEL_HOST=$(sed -nE 's/^[[:space:]]*ServerName[[:space:]]+([a-z0-9.-]+)$/\1/p' "$site" | head -n 1); fi
  if ! ask_value PANEL_HOST "An address only for the panel, for example panel.example.org (it needs a DNS record first)" valid_domain; then
    note "The panel stays at the address of the webmail, under /panel/. Safer is an address of its own:"
    note "PANEL_HOST=panel.example.org bash install.sh --only=address"
    return 0
  fi
  webmail=${WEBMAIL_HOST:-$(webmail_host)}
  if [ -z "$webmail" ] || [ "$webmail" = "$PANEL_HOST" ]; then
    warn "the address of the webmail was not found in the Apache sites, or it is the same: WEBMAIL_HOST=mail.example.org PANEL_HOST=$PANEL_HOST bash install.sh --only=address"
    return 1
  fi
  if ! pool_ready && ! { [ "$DRY" -eq 1 ] && wanted php; }; then
    warn "PHP of the panel has no pool of its own: run the section php first"
    return 1
  fi
  CHANGED=0
  [ -d "$PANEL_ROOT" ] || make_dir "$PANEL_ROOT" 755 root root || return 1
  for name in portal.php panel assets; do
    [ "$(readlink "$PANEL_ROOT/$name")" != "$RC_DIR/$name" ] || continue
    [ "$DRY" -eq 1 ] || keep "$PANEL_ROOT/$name" || return 1
    run ln -sfn "$RC_DIR/$name" "$PANEL_ROOT/$name" || return 1
  done
  need_modules ssl headers expires rewrite proxy_fcgi || return 1

  if [ -z "$cert" ] || [ -z "$key" ]; then
    if ! name=$(certificate_for "$PANEL_HOST") && [ "$DRY" -eq 0 ]; then
      get_certificate "$site" "$webmail" || return 1
      name=$(certificate_for "$PANEL_HOST")
    fi
    cert="${name:-$ETC/letsencrypt/live/$PANEL_HOST}/fullchain.pem"
    key="${name:-$ETC/letsencrypt/live/$PANEL_HOST}/privkey.pem"
  fi
  put_text "$site" 644 root root < <(panel_site "$cert" "$key") || return 1
  enable_site "$site" || return 1
  change_settings "PANEL_URL=https://$PANEL_HOST" "WEBMAIL_URL=https://$webmail" || return 1
  [ "$DRY" -eq 0 ] || return 0
  for page in portal.php assets/panel/v-00000000/main.js; do
    have curl || break
    out=$(curl -sk -o /dev/null -w '%{http_code} %{redirect_url}' --max-time 15 --resolve "$PANEL_HOST:443:127.0.0.1" "https://$PANEL_HOST/$page")
    if [ "${out%% *}" != 200 ] && [ "$page $out" != "portal.php 302 https://$webmail/portal.php" ]; then
      warn "https://$PANEL_HOST/$page answers ${out%% *} instead of 200: $VAR/log/apache2/roundcontrol-panel_error.log"
      return 1
    fi
  done
  ok "the panel has its own address: https://$PANEL_HOST"
}

panel_site() {
  sed -e '/^#   /d' -e '/^#$/d' -e '/^# @/d' "$SRC/system/apache/roundcontrol-panel-vhost.conf" \
    | fill - @PANEL_HOST@ "$PANEL_HOST" @PHP_SOCKET@ "$(pool_socket)" @CERT@ "$1" @KEY@ "$2"
}

get_certificate() {
  local site=$1 out="" command=(certbot certonly --webroot -w "$PANEL_ROOT" -d "$PANEL_HOST" --deploy-hook 'systemctl reload apache2')
  note "There is no certificate for $PANEL_HOST yet."
  put_text "$site" 644 root root < <(panel_site none none | sed '/^<IfModule mod_ssl.c>/,$d') || return 1
  enable_site "$site" || return 1
  if have certbot; then
    if on_terminal && [ "$YES" -eq 0 ]; then
      if ask "  Get one from Let's Encrypt now (the DNS record has to exist)?"; then "${command[@]}" <&"$ANSWERS"; fi
    elif [ -n "$(find "$ETC/letsencrypt/accounts" -name regr.json -print -quit 2>/dev/null)" ]; then
      out=$("${command[@]}" --non-interactive 2>&1)
    fi
  fi
  if certificate_for "$PANEL_HOST" >/dev/null; then
    ok "certificate for $PANEL_HOST"
    return 0
  fi
  [ -z "$out" ] || note "certbot: $(last_lines 4 "$out")"
  warn "$PANEL_HOST needs a certificate: certbot certonly --webroot -w $PANEL_ROOT -d $PANEL_HOST --deploy-hook 'systemctl reload apache2', then run this section again"
  return 1
}
