# shellcheck shell=bash disable=SC2034

AUTOCONFIG_ROOT=/var/www/roundcontrol-autoconfig

section_autoconfig() {
  local host=${MAIL_HOST:-$(webmail_host)} domain first="" list="" out names here=()
  if ! valid_domain "$host"; then
    warn "the name of the mail server is not known: MAIL_HOST=mail.example.org bash install.sh --only=autoconfig"
    return 1
  fi
  names=$(site_names)
  while IFS= read -r domain; do
    valid_domain "$domain" || continue
    first=${first:-$domain}
    list+="${list:+$'\n'}    <domain>$domain</domain>"
    if grep -qxF "$domain" <<<"$names"; then here+=("$domain"); fi
  done < <(db_value 'SELECT LOWER(name) FROM mailserver.virtual_domains ORDER BY id')
  if [ -z "$first" ]; then
    note "There is no mail domain yet, so there is nothing to describe."
    return 0
  fi
  CHANGED=0
  [ -d "$AUTOCONFIG_ROOT" ] || make_dir "$AUTOCONFIG_ROOT" 755 root root || return 1
  put_text "$AUTOCONFIG_ROOT/config-v1.1.xml" 644 root root \
    < <(fill "$SRC/system/autoconfig/config-v1.1.xml" "    <domain>@DOMAIN@</domain>" "$list" @DOMAIN@ "$first" @MAIL_HOST@ "$host") || return 1
  put "$SRC/system/autoconfig/apache.conf" "$ETC/apache2/conf-available/roundcontrol-autoconfig.conf" 644 root root || return 1
  if [ ! -e "$ETC/apache2/conf-enabled/roundcontrol-autoconfig.conf" ]; then
    CHANGED=1
    if [ "$DRY" -eq 1 ]; then
      would "switch on roundcontrol-autoconfig.conf in Apache"
    elif out=$(a2enconf -q roundcontrol-autoconfig 2>&1); then
      undo_step a2disconf -q roundcontrol-autoconfig
    else
      warn "a2enconf roundcontrol-autoconfig failed: $(last_lines 1 "$out")"
      return 1
    fi
  fi
  if [ "$DRY" -eq 1 ]; then return 0; fi
  if [ "$CHANGED" -eq 1 ]; then
    touched apache2
    if ! out=$(apache2ctl configtest 2>&1) || ! systemctl reload apache2; then
      a2disconf -q roundcontrol-autoconfig >/dev/null
      systemctl reload apache2
      warn "Apache does not accept roundcontrol-autoconfig.conf, so it is off again: $(last_lines 2 "$out")"
      return 1
    fi
  fi
  ok "Thunderbird can set itself up: https://$first/.well-known/autoconfig/mail/config-v1.1.xml (server $host)"
  if [ "${#here[@]}" -eq 0 ]; then
    later "the website of $first is not on this server: copy $AUTOCONFIG_ROOT/config-v1.1.xml to https://$first/.well-known/autoconfig/mail/config-v1.1.xml"
  fi
}

