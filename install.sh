#!/bin/bash
# Installer of TryHackX RoundControl, run as root from the unpacked package. The same command installs and updates:
#   bash install.sh --help
# Exit codes: 0 everything is done, 1 something needs attention (listed at the end), 2 wrong arguments
set -uo pipefail
umask 022
export LC_ALL=C.UTF-8 PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin

SRC=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)

# shellcheck source=installer/lib.sh
. "$SRC/installer/lib.sh"
# shellcheck source=installer/apache.sh
. "$SRC/installer/apache.sh"
# shellcheck source=installer/database.sh
. "$SRC/installer/database.sh"
# shellcheck source=installer/mail.sh
. "$SRC/installer/mail.sh"
# shellcheck source=installer/fail2ban.sh
. "$SRC/installer/fail2ban.sh"
# shellcheck source=installer/code.sh
. "$SRC/installer/code.sh"
# shellcheck source=installer/php.sh
. "$SRC/installer/php.sh"
# shellcheck source=installer/settings.sh
. "$SRC/installer/settings.sh"
# shellcheck source=installer/roundcube.sh
. "$SRC/installer/roundcube.sh"
# shellcheck source=installer/files.sh
. "$SRC/installer/files.sh"
# shellcheck source=installer/helpers.sh
. "$SRC/installer/helpers.sh"
# shellcheck source=installer/postfix.sh
. "$SRC/installer/postfix.sh"
# shellcheck source=installer/dovecot.sh
. "$SRC/installer/dovecot.sh"
# shellcheck source=installer/logs.sh
. "$SRC/installer/logs.sh"
# shellcheck source=installer/timers.sh
. "$SRC/installer/timers.sh"
# shellcheck source=installer/address.sh
. "$SRC/installer/address.sh"
# shellcheck source=installer/autoconfig.sh
. "$SRC/installer/autoconfig.sh"
# shellcheck source=installer/check.sh
. "$SRC/installer/check.sh"

SECTIONS=(database mail fail2ban code php settings roundcube files helpers postfix dovecot logs timers address autoconfig check)
declare -A ABOUT=(
  [database]="the database mailserver: tables, accounts with random passwords, rights, the first mail domain"
  [mail]="base settings of Postfix, Dovecot and OpenDKIM, only on a server that has no mail yet"
  [fail2ban]="filters and jails: the sign-in page, Dovecot, Postfix, the bans made in the panel"
  [code]="the files of the portal and the panel, copied into the Roundcube directory"
  [php]="PHP of Roundcube and the panel as a user of its own that no other site can reach"
  [settings]="the file .env with the database access and the secret key, the first administrator"
  [roundcube]="Roundcube uses the portal for signing in and lets people change their passwords"
  [files]="links in public_html, owners and rights of the files, the directory for added languages"
  [helpers]="the commands the panel runs as root, and sudo rules for exactly these commands"
  [postfix]="people send only as themselves, up to the daily limit, to at most 50 recipients at once"
  [dovecot]="sign-in history, warnings about full mailboxes, filters and absence replies in the webmail"
  [logs]="logs of Roundcube with e-mail and IP addresses are kept for five weeks at most"
  [timers]="the job of every minute, the quarantine of deleted mailboxes, the daily self-check"
  [address]="the panel under an address of its own, away from the webmail"
  [autoconfig]="Thunderbird finds the settings of a mailbox by itself"
  [check]="a self-check of the whole mail server"
)

usage() {
  cat <<'TEXT'
Usage: sudo bash install.sh [options]

  (no options)       every section in turn, each after a question
  --list             the names of the sections
  --only=NAME,NAME   only these sections, for example --only=php,fail2ban
  --skip=NAME,NAME   every section but these
  --yes              no questions, the answer is always yes
  --dry-run          shows what would change and changes nothing

Values can stand in front of the command: sudo MAIL_DOMAIN=example.org bash install.sh

  RC_DIR             the Roundcube directory (/var/www/roundcube)
  PANEL_USER         the user that runs PHP of Roundcube and the panel (mailweb)
  APACHE_USER        the user of Apache (www-data)
  PHP_VER            the PHP version, when several run (the newest one)
  MAIL_DOMAIN        the first mail domain, for example example.org
  MAIL_HOST          the name of the mail server, for example mail.example.org
  PANEL_HOST         an address only for the panel, for example panel.example.org
  ADMIN_EMAIL        with --yes: the first administrator of the panel, with a random password
  MAIL_CERT, MAIL_KEY, PANEL_CERT, PANEL_KEY
                     files of certificates that are not in /etc/letsencrypt

Before a file is changed, a copy goes to /var/backups/roundcontrol/DATE/, and undo.sh there puts everything back.
TEXT
}

ONLY=()
SKIP=()
choose() {
  local -n into=$1
  local name names
  IFS=, read -r -a names <<<"$2"
  for name in "${names[@]}"; do
    if [ -z "${ABOUT[$name]:-}" ]; then
      echo "There is no section '$name'. bash install.sh --list shows them all." >&2
      exit 2
    fi
    into+=("$name")
  done
}

for argument in "$@"; do
  case "$argument" in
    --help | -h) usage; exit 0 ;;
    --list) for name in "${SECTIONS[@]}"; do printf '%-11s %s\n' "$name" "${ABOUT[$name]}"; done 2>/dev/null; exit 0 ;;
    --only=*) choose ONLY "${argument#*=}" ;;
    --skip=*) choose SKIP "${argument#*=}" ;;
    --yes | -y) YES=1 ;;
    --dry-run) DRY=1 ;;
    *) echo "Unknown option: $argument (bash install.sh --help)" >&2; exit 2 ;;
  esac
done

old_panel_user() {
  sed -nE 's/^User_Alias ROUNDCONTROL_USER = ([a-z_][a-z0-9_-]*)$/\1/p' "$ETC/sudoers.d/mailpanel" 2>/dev/null | head -n 1
}

prepare() {
  local file
  [ "$(id -u)" -eq 0 ] || die "Run it as root: sudo bash install.sh"
  exec 3<&0 </dev/null
  ANSWERS=3
  exec 9>"$RUN/lock/roundcontrol-install.lock"
  flock -n 9 || die "Another install.sh is running."

  APACHE_USER=${APACHE_USER:-www-data}
  PANEL_USER=${PANEL_USER:-$(old_panel_user)}
  PANEL_USER=${PANEL_USER:-mailweb}
  RC_DIR=${RC_DIR:-/var/www/roundcube}
  RC_DIR=${RC_DIR%/}
  PHP_VER=${PHP_VER:-$(detect_php_ver)}
  for file in "$PANEL_USER" "$APACHE_USER"; do
    [[ "$file" =~ ^[a-z_][a-z0-9_-]{0,30}$ ]] || die "'$file' is not a user name."
  done
  case "$PANEL_USER" in
    root | daemon | nobody | bin | sys | vmail | dovecot | postfix | mysql) die "PANEL_USER=$PANEL_USER: choose a user of its own, for example mailweb." ;;
  esac
  [ -z "$PHP_VER" ] || [[ "$PHP_VER" =~ ^[0-9]+\.[0-9]+$ ]] || die "PHP_VER='$PHP_VER' should look like 8.4."
  [[ "$RC_DIR" =~ ^/[A-Za-z0-9._/-]+$ ]] || die "RC_DIR='$RC_DIR' should be a full path without spaces."
  [ -f "$RC_DIR/program/include/iniset.php" ] || die "$RC_DIR is not a Roundcube directory. Set up Roundcube first (README) or name it: RC_DIR=/path bash install.sh"
  [ "$SRC" != "$(readlink -f "$RC_DIR")" ] || die "Unpack the package next to Roundcube, not into its directory: install.sh copies what belongs there."
  id -u "$APACHE_USER" >/dev/null 2>&1 || die "The user $APACHE_USER does not exist: apt install apache2, or name the user of Apache: APACHE_USER=..."
  for file in sql/panel_schema.sql system/sudoers.d/mailpanel scripts/mailpanel-check.sh app/bootstrap.php; do
    [ -f "$SRC/$file" ] || die "The package is not complete, $file is missing."
  done
  # shellcheck source=/dev/null
  if [ "$(. "$ETC/os-release" 2>/dev/null && echo "${ID:-}${VERSION_ID:-}")" != debian13 ]; then
    warn "This is not Debian 13. The installer was tried only there."
    ask "Go on anyway?" || exit 1
    PROBLEMS=()
  fi
  find_run_user
}

wanted() {
  local name
  for name in "${SKIP[@]}"; do [ "$name" != "$1" ] || return 1; done
  [ "${#ONLY[@]}" -gt 0 ] || return 0
  for name in "${ONLY[@]}"; do [ "$name" != "$1" ] || return 0; done
  return 1
}

summary() {
  local line account
  echo
  echo "${BOLD}Summary${PLAIN}"
  for account in "${!NEW_PASSWORD[@]}"; do
    if [ "$account" = mailpostlogin ] || [ "$DRY" -eq 1 ]; then continue; fi
    printf '  new password of the database account %s, shown only now: %s\n' "$account" "${NEW_PASSWORD[$account]}"
  done
  if [ "${#PROBLEMS[@]}" -gt 0 ]; then
    echo "${YELLOW}Needs attention:${PLAIN}"
    printf '  - %s\n' "${PROBLEMS[@]}"
  fi
  if [ "${#NEXT[@]}" -gt 0 ]; then
    echo "Still to do:"
    printf '  - %s\n' "${NEXT[@]}"
  fi
  if [ -n "$BACKUP" ]; then
    echo "Copies of everything that was changed: $BACKUP"
    echo "To go back: bash $BACKUP/undo.sh"
  fi
  if [ "$DRY" -eq 1 ]; then
    echo "This was a dry run: nothing was changed."
  elif [ "${#PROBLEMS[@]}" -eq 0 ]; then
    ok "Everything is done."
  fi
}

prepare
echo "${BOLD}TryHackX RoundControl $(package_version)${PLAIN}"
echo "Roundcube: $RC_DIR | PHP: ${PHP_VER:-not found}, runs as $RUN_USER | Apache: $APACHE_USER"
for SECTION in "${SECTIONS[@]}"; do
  wanted "$SECTION" || continue
  printf '\n%s%s%s: %s\n' "$BOLD" "$SECTION" "$PLAIN" "${ABOUT[$SECTION]}"
  if [ "${#ONLY[@]}" -eq 0 ] && ! ask "Run this section?"; then continue; fi
  SAID=0
  "section_$SECTION"
  [ "$SAID" -eq 1 ] || note "nothing to change"
done
SECTION=""
finish_php
summary
[ "${#PROBLEMS[@]}" -eq 0 ]
