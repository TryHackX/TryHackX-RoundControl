# shellcheck shell=bash disable=SC2034

have_settings() { [ -f "$ETC/mailpanel/panel.env" ] || [ -f "$RC_DIR/.env" ]; }

section_database() {
  local account
  if ! db_ready; then
    warn "root cannot sign in to the database: apt install mariadb-server, then systemctl status mariadb"
    return 1
  fi
  if [[ "$(db_value 'SELECT VERSION()')" != *MariaDB* ]]; then
    warn "this is not MariaDB, and the schema needs it"
    return 1
  fi
  dump_database || return 1
  if [ "$(db_value "SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = 'mailserver'")" != 0 ]; then
    note "the database mailserver is already there"
  else
    sql "create the database mailserver" "CREATE DATABASE mailserver CHARACTER SET utf8mb4" || return 1
  fi
  sql_file sql/panel_schema.sql mailserver || return 1
  [ "$DRY" -eq 1 ] || ok "tables, procedures and default settings (sql/panel_schema.sql)"

  for account in mailuser mailpanel mailpostlogin; do
    if db_account "$account"; then continue; fi
    service_account "$account" "" || return 1
    # shellcheck disable=SC2004
    NEW_PASSWORD[$account]=$ACCOUNT_PASSWORD
  done
  if [ -n "${NEW_PASSWORD[mailuser]:-}" ]; then
    sql "let mailuser read the domains, mailboxes and aliases" "GRANT SELECT ON mailserver.virtual_domains TO 'mailuser'@'localhost';
GRANT SELECT ON mailserver.virtual_users TO 'mailuser'@'localhost';
GRANT SELECT ON mailserver.virtual_aliases TO 'mailuser'@'localhost';"
  fi
  if sql_file sql/panel_grants.sql && sql_file sql/postlogin_grants.sql; then
    [ "$DRY" -eq 1 ] || ok "rights of the accounts mailpanel and mailpostlogin (sql/panel_grants.sql, sql/postlogin_grants.sql)"
  fi
  lost_panel_password
  first_domain
}

dump_database() {
  local tool=mariadb-dump
  [ "$(db_value "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = 'mailserver' AND TABLE_NAME = 'virtual_users'")" = 1 ] || return 0
  if [ "$DRY" -eq 1 ]; then
    would "copy the database mailserver to a file first"
    return 0
  fi
  have mariadb-dump || tool=mysqldump
  open_backup || return 1
  if ! (umask 077 && "$tool" --single-transaction --routines mailserver > "$BACKUP/mailserver.sql"); then
    warn "the database mailserver could not be copied to $BACKUP/mailserver.sql, so nothing in it was changed"
    return 1
  fi
  ok "the database before the change: $BACKUP/mailserver.sql"
  if [ "$(db_value "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = 'mailserver' AND TABLE_NAME = 'app_settings'")" = 1 ] \
      && (umask 077 && "$tool" --single-transaction mailserver app_settings > "$BACKUP/app_settings.sql"); then
    # shellcheck disable=SC2016
    undo_line '{ mariadb mailserver < "$here/app_settings.sql" && echo "put back: the settings of the panel"; }'
  fi
}

lost_panel_password() {
  if [ -n "${NEW_PASSWORD[mailpanel]:-}" ] || have_settings; then return 0; fi
  if [ "$YES" -eq 1 ]; then
    warn "the database account mailpanel exists, but there is no .env: bash install.sh --only=database without --yes can set a new password"
    return 0
  fi
  note "The database account mailpanel exists, but there is no .env. If its password is lost, a new one can be set now."
  if ask_word "  Set a new password for mailpanel" RESET; then
    ACCOUNT_PASSWORD=$(new_password)
    sql "set a new password for mailpanel" "ALTER USER 'mailpanel'@'localhost' IDENTIFIED BY '$ACCOUNT_PASSWORD'" \
      && NEW_PASSWORD[mailpanel]=$ACCOUNT_PASSWORD
  fi
}

first_domain() {
  [ "$(db_value 'SELECT COUNT(*) FROM mailserver.virtual_domains')" = 0 ] || return 0
  if ! ask_value MAIL_DOMAIN "The first mail domain, for example example.org" valid_domain; then
    later "add the first mail domain: MAIL_DOMAIN=example.org bash install.sh --only=database"
    return 0
  fi
  sql "add the domain $MAIL_DOMAIN" "INSERT INTO mailserver.virtual_domains (name) VALUES ('$MAIL_DOMAIN');
INSERT INTO mailserver.app_settings (k, v) VALUES ('registration_domains', '$MAIL_DOMAIN')
  ON DUPLICATE KEY UPDATE v = IF(v = '', VALUES(v), v);" && ok "mail domain $MAIL_DOMAIN"
}
