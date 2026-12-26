# shellcheck shell=bash disable=SC2034

site_files() {
  local link file seen=" "
  for link in "$ETC"/apache2/sites-enabled/*; do
    [ -e "$link" ] || continue
    file=$(readlink -f -- "$link") || continue
    case "$seen" in *" $file "*) continue ;; esac
    seen="$seen$file "
    printf '%s\n' "$file"
  done
}

webmail_sites() {
  local file
  while IFS= read -r file; do
    if grep -qE "^[[:space:]]*DocumentRoot[[:space:]]+\"?${RC_DIR//./\\.}(/public_html)?/?\"?[[:space:]]*$" "$file"; then printf '%s\n' "$file"; fi
  done < <(site_files)
}

webmail_host() {
  local file name sites=()
  mapfile -t sites < <(webmail_sites)
  for file in "${sites[@]}"; do
    name=$(RC_ROOT="$RC_DIR" awk '
      function path(word) { gsub(/["<>]/, "", word); sub(/\/+$/, "", word); return word }
      found { next }
      $1 ~ /^<VirtualHost/ { name = ""; ours = 0 }
      $1 == "ServerName" { name = $2 }
      $1 == "DocumentRoot" && (path($2) == ENVIRON["RC_ROOT"] || path($2) == ENVIRON["RC_ROOT"] "/public_html") { ours = 1 }
      $1 == "</VirtualHost>" && ours && name != "" { sub(/:.*/, "", name); print name; found = 1 }
    ' "$file")
    if [ -n "$name" ]; then
      printf '%s' "$name"
      return 0
    fi
  done
}

site_names() {
  site_files | while IFS= read -r file; do awk '$1 == "ServerName" || $1 == "ServerAlias" { for (i = 2; i <= NF; i++) print tolower($i) }' "$file"; done
}

certificate_for() {
  local dir
  for dir in "$ETC"/letsencrypt/live/*/; do
    if [ -f "${dir}fullchain.pem" ] && [ -f "${dir}privkey.pem" ] \
        && [[ "$(openssl x509 -in "${dir}fullchain.pem" -noout -checkhost "$1" 2>/dev/null)" == *"does match"* ]] \
        && openssl x509 -in "${dir}fullchain.pem" -noout -checkend 0 >/dev/null 2>&1; then
      printf '%s' "${dir%/}"
      return 0
    fi
  done
  return 1
}

need_modules() {
  local module out
  for module in "$@"; do
    [ ! -e "$ETC/apache2/mods-enabled/$module.load" ] || continue
    CHANGED=1
    if [ "$DRY" -eq 1 ]; then
      would "enable the Apache module $module"
    elif out=$(a2enmod -q "$module" 2>&1); then
      ok "Apache module $module enabled"
      undo_step a2dismod -q -f "$module"
    else
      warn "a2enmod $module failed: $(last_lines 1 "$out")"
      return 1
    fi
  done
}

enable_site() {
  local name=${1##*/} out
  if [ ! -e "$ETC/apache2/sites-enabled/$name" ]; then
    CHANGED=1
    if [ "$DRY" -eq 1 ]; then
      would "switch on the Apache site $name"
    elif out=$(a2ensite -q "$name" 2>&1); then
      undo_step a2dissite -q "$name"
    else
      warn "a2ensite $name failed: $(last_lines 1 "$out")"
      return 1
    fi
  fi
  if [ "$DRY" -eq 1 ] || [ "$CHANGED" -eq 0 ]; then return 0; fi
  touched apache2
  if ! out=$(apache2ctl configtest 2>&1) || ! systemctl reload apache2; then
    a2dissite -q "$name" >/dev/null
    revert "$1"
    systemctl reload apache2
    warn "Apache does not accept $name, so it is off again: $(last_lines 2 "$out")"
    return 1
  fi
}
