# shellcheck shell=bash disable=SC2034

POLICY_SCRIPT=mailpanel-policy-daily.php

section_roundcube() {
  if [ ! -f "$RC_DIR/config/config.inc.php" ]; then
    warn "$RC_DIR/config/config.inc.php is missing: set up Roundcube first, then run this section again"
    return 1
  fi
  if ! have php; then
    warn "php was not found: apt install php-cli"
    return 1
  fi
  if [ ! -f "$RC_DIR/plugins/custom_auth/custom_auth.php" ] && [ "$DRY" -eq 0 ]; then
    warn "$RC_DIR/plugins/custom_auth is missing: run the section code first"
    return 1
  fi
  if password_plugin; then
    hook_roundcube custom_auth password
  else
    hook_roundcube custom_auth
  fi
}

password_plugin() {
  local file="$RC_DIR/plugins/password/config.inc.php" password=""
  if [ ! -d "$RC_DIR/plugins/password" ]; then
    warn "Roundcube has no plugin password, so people cannot change their own passwords"
    return 1
  fi
  if [ -f "$file" ]; then
    password=$(sed -nE 's#.*mysql://roundcubepw:([^@/]+)@.*#\1#p' "$file" | head -n 1)
    if [ -z "$password" ]; then
      note "$file is your own: it stays as it is (it has to write SHA512-CRYPT to mailserver.virtual_users)"
      return 0
    fi
    valid_secret "$password" || password=""
  fi
  service_account roundcubepw "$password" || return 1
  if [[ "$(db_value "SHOW GRANTS FOR 'roundcubepw'@'localhost'")" != *UPDATE* ]]; then
    sql "let roundcubepw change the passwords of mailboxes" \
      "GRANT SELECT (email), UPDATE (password) ON mailserver.virtual_users TO 'roundcubepw'@'localhost'" || return 1
  fi
  put_text "$file" 640 root "$RUN_USER" < <(fill "$SRC/plugins/password/config.inc.php.example" SILNE_HASLO_POLICY "$ACCOUNT_PASSWORD") || return 1
  service_rights if_script_is_new
}

service_rights() {
  # shellcheck disable=SC2016
  local policy="" webmail="" wide='GRANT SELECT(, UPDATE)? ON `mailserver`\.`virtual_users`'
  if db_account mailpolicy; then
    policy=$(db_value "SHOW GRANTS FOR 'mailpolicy'@'localhost'")
    if [ "$1" = if_script_is_new ] && ! cmp -s "$SRC/scripts/$POLICY_SCRIPT" "$LOCAL/bin/$POLICY_SCRIPT"; then return 0; fi
  fi
  if db_account roundcubepw; then webmail=$(db_value "SHOW GRANTS FOR 'roundcubepw'@'localhost'"); fi
  [[ "$policy$webmail" =~ $wide ]] || return 0
  if [ "$DRY" -eq 1 ]; then
    would "take the right to read password hashes from mailpolicy and roundcubepw"
    return 0
  fi
  if ! open_backup || ! cp -- "$SRC/sql/service_grants_undo.sql" "$BACKUP/"; then return 1; fi
  undo_line "mariadb < \"\$here/service_grants_undo.sql\" && echo 'put back: the rights of mailpolicy and roundcubepw'"
  sql_file sql/service_grants.sql && ok "mailpolicy and roundcubepw can no longer read the password hashes of the mailboxes"
}

hook_roundcube() {
  local file="$RC_DIR/config/config.inc.php" tmp out rc
  tmp=$(mktemp) || return 1
  with_panel "$file" "$@" > "$tmp"
  rc=$?
  if [ "$rc" -eq 1 ]; then
    warn "no \$config['plugins'] list was found in $file: add these plugins to it by hand: $*"
  fi
  if ! out=$(php -l "$tmp" 2>&1); then
    rm -f -- "$tmp"
    warn "$file was not changed: the result would not be valid PHP ($(last_lines 1 "$out"))"
    return 1
  fi
  rewrite "$file" < "$tmp"
  rc=$?
  rm -f -- "$tmp"
  return "$rc"
}

with_panel() {
  RC_PLUGINS="${*:2}" php -- "$1" <<'PHP'
<?php
$text = (string) file_get_contents($argv[1]);
$code = 0;
if (preg_match('/^[ \t]*(?:require|include)(?:_once)?\b[^;\n]*panel_config\.php/m', $text) !== 1) {
    $text = rtrim((string) preg_replace('/\?>\s*$/', '', $text)) . "\n\nrequire_once __DIR__ . '/panel_config.php';\n";
}
if (preg_match('/^[ \t]*\$config\[[\'"]plugins[\'"]\][ \t]*=[ \t]*(?:\[|array[ \t]*\()(.*?)(?:\]|\))[ \t]*;/ms', $text, $m, PREG_OFFSET_CAPTURE) === 1) {
    $add = '';
    foreach (explode(' ', (string) getenv('RC_PLUGINS')) as $plugin) {
        if (preg_match('/[\'"]' . preg_quote($plugin, '/') . '[\'"]/', $m[1][0]) !== 1) {
            $add .= "'$plugin', ";
        }
    }
    $text = substr($text, 0, $m[1][1]) . (trim($m[1][0]) === '' ? rtrim($add, ', ') : $add) . substr($text, $m[1][1]);
} else {
    $code = 1;
}
echo $text;
exit($code);
PHP
}
