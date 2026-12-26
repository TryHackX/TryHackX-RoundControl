# shellcheck shell=bash disable=SC2034

ETC=/etc
LOCAL=/usr/local
VAR=/var
RUN=/run
BACKUP_ROOT=/var/backups/roundcontrol
ANSWERS=0

YES=0
DRY=0
SECTION=""
SAID=0
CHANGED=0
BACKUP=""
ACCOUNT_PASSWORD=""
MAIL_PLANNED=0
PROBLEMS=()
NEXT=()
UNDO=()
declare -A KEPT=()
declare -A TOUCHED=()
declare -A NEW_PASSWORD=()

if [ -t 1 ]; then
  GREEN=$'\033[32m' YELLOW=$'\033[33m' RED=$'\033[31m' BOLD=$'\033[1m' PLAIN=$'\033[0m'
else
  GREEN="" YELLOW="" RED="" BOLD="" PLAIN=""
fi

ok()    { SAID=1; printf '%s✓%s %s\n' "$GREEN" "$PLAIN" "$*"; }
note()  { SAID=1; printf '  %s\n' "$*"; }
would() { SAID=1; printf '%s~%s would %s\n' "$YELLOW" "$PLAIN" "$*"; }
warn()  { SAID=1; printf '%s!%s %s\n' "$YELLOW" "$PLAIN" "$*"; PROBLEMS+=("${SECTION:+$SECTION: }$*"); }
die()   { printf '%s✗ %s%s\n' "$RED" "$*" "$PLAIN" >&2; exit 1; }
later() { NEXT+=("$*"); }

last_lines() { tail -n "$1" <<<"$2" | tr '\n' ' ' | sed 's/ *$//'; }

on_terminal() { [ -t "$ANSWERS" ]; }

read_answer() {
  ANSWER=""
  read -r -u "$ANSWERS" ANSWER || echo
  on_terminal || echo
}

ask() {
  if [ "$YES" -eq 1 ] || [ "$DRY" -eq 1 ]; then return 0; fi
  printf '%s [y/N]: ' "$1"
  read_answer
  [[ "$ANSWER" =~ ^[tTyY] ]]
}

ask_word() {
  if [ "$YES" -eq 1 ] || [ "$DRY" -eq 1 ]; then return 1; fi
  printf '%s (type %s to go on): ' "$1" "$2"
  read_answer
  [ "$ANSWER" = "$2" ]
}

ask_value() {
  local -n wanted=$1
  local question=$2 good=$3
  if [ -n "${wanted:-}" ]; then
    wanted=${wanted,,}
    "$good" "$wanted" && return 0
    warn "$1='$wanted' cannot be used"
    wanted=""
  fi
  if [ "$YES" -eq 1 ] || [ "$DRY" -eq 1 ] || ! on_terminal; then return 1; fi
  while :; do
    printf '%s (Enter: not now): ' "$question"
    read_answer
    ANSWER=${ANSWER,,}
    [ -n "$ANSWER" ] || return 1
    if "$good" "$ANSWER"; then
      wanted=$ANSWER
      return 0
    fi
    note "'$ANSWER' cannot be used, try again"
  done
}

valid_domain() {
  [ "${#1}" -le 50 ] && [[ "$1" =~ ^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$ ]]
}

valid_secret() { [[ "${1:-}" =~ ^[A-Za-z0-9._~+-]{16,128}$ ]]; }

new_password() { openssl rand -hex 24; }

file_kv() {
  local file=$1 key=$2 line val
  if [ ! -f "$file" ] || [ -L "$file" ]; then return 1; fi
  line=$(grep -m1 -E "^[[:space:]]*${key}[[:space:]]*=" -- "$file") || return 1
  val=${line#*=}
  val=${val%$'\r'}
  val="${val#"${val%%[![:space:]]*}"}"
  val="${val%"${val##*[![:space:]]}"}"
  case "$val" in
    \"*\") val=${val#\"}; val=${val%\"} ;;
    \'*\') val=${val#\'}; val=${val%\'} ;;
  esac
  printf '%s' "$val"
}

fill() (
  file=$1
  shift
  FILL_COUNT=0
  while [ $# -ge 2 ]; do
    FILL_COUNT=$((FILL_COUNT + 1))
    export "FILL_FIND_$FILL_COUNT=$1" "FILL_VALUE_$FILL_COUNT=$2"
    shift 2
  done
  export FILL_COUNT
  awk '{
    for (k = 1; k <= ENVIRON["FILL_COUNT"]; k++) {
      find = ENVIRON["FILL_FIND_" k]; value = ENVIRON["FILL_VALUE_" k]; out = ""
      while ((i = index($0, find)) > 0) { out = out substr($0, 1, i - 1) value; $0 = substr($0, i + length(find)) }
      $0 = out $0
    }
    print
  }' "$file"
)

open_backup() {
  local dir
  [ -z "$BACKUP" ] || return 0
  dir="$BACKUP_ROOT/$(date +%Y%m%d-%H%M%S)"
  while [ -e "$dir" ]; do dir+=x; done
  if ! (umask 077 && mkdir -p "$BACKUP_ROOT" && mkdir "$dir"); then
    warn "the directory for copies $dir could not be created"
    return 1
  fi
  BACKUP=$dir
}

write_undo() {
  local i service
  [ -n "$BACKUP" ] || return 0
  {
    cat <<'SH'
#!/bin/bash
# Puts back every file that install.sh changed in this run. Accounts, groups and packages stay.
set -u
cd /
here=$(dirname "$(readlink -f "$0")")
back()     { mkdir -p "$(dirname "$1")" && cp -a --remove-destination -- "$here/files$1" "$1" && echo "put back: $1"; }
in_place() { cat -- "$here/files$1" > "$1" && echo "put back: $1"; }
gone()     { rm -f -- "$1" && echo "removed: $1"; }
SH
    for ((i = ${#UNDO[@]} - 1; i >= 0; i--)); do
      printf '%s\n' "${UNDO[$i]}"
    done
    echo 'systemctl daemon-reload'
    for service in "${!TOUCHED[@]}"; do
      case "$service" in
        apache2) echo 'if apache2ctl configtest; then systemctl restart apache2; fi' ;;
        php*) echo "systemctl restart $service" ;;
        dovecot) echo 'if doveconf -n >/dev/null; then systemctl restart dovecot; fi' ;;
        fail2ban) echo 'fail2ban-client reload' ;;
        *) echo "systemctl reload $service" ;;
      esac
    done | sort
    echo 'visudo -c'
  } > "$BACKUP/undo.sh"
  chmod 700 "$BACKUP/undo.sh"
}

undo_step() {
  open_backup || return 1
  UNDO+=("$(printf '%q ' "$@")")
  write_undo
}

undo_line() {
  open_backup || return 1
  UNDO+=("$1")
  write_undo
}

touched() {
  TOUCHED[$1]=1
  write_undo
}

keep() {
  local how=back file
  if [ "$1" = in_place ]; then
    how=in_place
    shift
  fi
  for file in "$@"; do
    [ -z "${KEPT[$file]:-}" ] || continue
    open_backup || return 1
    if [ -e "$file" ] || [ -L "$file" ]; then
      if ! mkdir -p "$BACKUP/files${file%/*}" || ! cp -a -- "$file" "$BACKUP/files$file"; then
        warn "no copy of $file could be made, so it stays as it is"
        return 1
      fi
      UNDO+=("$how $(printf '%q' "$file")")
    else
      UNDO+=("gone $(printf '%q' "$file")")
    fi
    KEPT[$file]=$how
  done
  write_undo
}

revert() {
  local file
  for file in "$@"; do
    [ -n "${KEPT[$file]:-}" ] || continue
    if [ "${KEPT[$file]}" = in_place ] && [ -f "$file" ] && [ -f "$BACKUP/files$file" ]; then
      cat -- "$BACKUP/files$file" > "$file"
    elif [ -e "$BACKUP/files$file" ] || [ -L "$BACKUP/files$file" ]; then
      cp -a --remove-destination -- "$BACKUP/files$file" "$file"
    else
      rm -f -- "$file"
    fi
  done
}

revert_under() {
  local file files=()
  for file in "${!KEPT[@]}"; do
    [[ "$file" != "$1"* ]] || files+=("$file")
  done
  revert "${files[@]}"
}

rights() { stat -c '%a %U %G' -- "$1" 2>/dev/null; }

put() {
  local from=$1 to=$2 mode=$3 owner=$4 group=$5 state=changed tmp=""
  if [ ! -f "$from" ]; then
    warn "the package has no ${from#"$SRC"/}, so $to was not written"
    return 1
  fi
  if [ -f "$to" ] && [ ! -L "$to" ] && cmp -s -- "$from" "$to" && [ "$(rights "$to")" = "$mode $owner $group" ]; then
    return 0
  fi
  [ -e "$to" ] || state=new
  CHANGED=1
  if [ "$DRY" -eq 1 ]; then
    would "write $to ($state, $owner:$group $mode)"
    return 0
  fi
  keep "$to" || return 1
  if tmp=$(mktemp "${to%/*}/.rc-XXXXXX") && cat -- "$from" > "$tmp" && chown "$owner:$group" "$tmp" \
      && chmod "$mode" "$tmp" && mv -f -- "$tmp" "$to"; then
    ok "$to ($state, $owner:$group $mode)"
    return 0
  fi
  [ -z "$tmp" ] || rm -f -- "$tmp"
  warn "$to was not written"
  return 1
}

put_text() {
  local tmp rc
  tmp=$(mktemp) || return 1
  cat > "$tmp"
  put "$tmp" "$@"
  rc=$?
  rm -f -- "$tmp"
  return "$rc"
}

rewrite() {
  local file=$1 tmp rc=0
  tmp=$(mktemp) || return 1
  cat > "$tmp"
  if cmp -s -- "$tmp" "$file"; then
    rm -f -- "$tmp"
    return 0
  fi
  CHANGED=1
  if [ ! -s "$tmp" ]; then
    warn "$file was not changed: the new content is empty"
    rc=1
  elif [ "$DRY" -eq 1 ]; then
    would "change $file:"
    diff -- "$file" "$tmp" | sed -n 's/^\([<>]\)/    \1/p' | head -n 40
  elif keep in_place "$file" && cat -- "$tmp" > "$file"; then
    ok "$file (changed)"
  else
    warn "$file was not changed"
    rc=1
  fi
  rm -f -- "$tmp"
  return "$rc"
}

set_rights() {
  local file=$1 mode=$2 owner=$3 group=$4 old_mode old_owner old_group
  read -r old_mode old_owner old_group < <(rights "$file")
  if [ "$old_mode $old_owner $old_group" = "$mode $owner $group" ]; then return 0; fi
  CHANGED=1
  if [ "$DRY" -eq 1 ]; then
    would "set $file to $owner:$group $mode (now $old_owner:$old_group $old_mode)"
  elif chown "$owner:$group" "$file" && chmod "00$mode" "$file"; then
    undo_step chmod "$old_mode" "$file"
    undo_step chown "$old_owner:$old_group" "$file"
    ok "$file ($owner:$group $mode)"
  else
    warn "the rights of $file were not changed"
    return 1
  fi
}

make_dir() {
  local dir=$1 mode=$2 owner=$3 group=$4
  if [ -d "$dir" ]; then
    set_rights "$dir" "$mode" "$owner" "$group"
    return
  fi
  CHANGED=1
  if [ "$DRY" -eq 1 ]; then
    would "create the directory $dir ($owner:$group $mode)"
  elif install -d -o "$owner" -g "$group" -m "$mode" "$dir" && chmod "00$mode" "$dir"; then
    undo_step rmdir --ignore-fail-on-non-empty -- "$dir"
    ok "$dir ($owner:$group $mode)"
  else
    warn "the directory $dir was not created"
    return 1
  fi
}

remove_file() {
  local file=$1
  if [ ! -e "$file" ] && [ ! -L "$file" ]; then return 0; fi
  if [ "$DRY" -eq 1 ]; then
    would "remove $file"
  elif keep "$file" && rm -f -- "$file"; then
    ok "$file removed"
  else
    warn "$file was not removed"
    return 1
  fi
}

run() {
  if [ "$DRY" -eq 1 ]; then
    would "run: $*"
    return 0
  fi
  "$@"
}

have() { type -P "$1" >/dev/null; }

need_packages() {
  local p out missing=()
  for p in "$@"; do
    [ "$(dpkg-query -W -f '${db:Status-Status}' "$p" 2>/dev/null)" = installed ] || missing+=("$p")
  done
  [ "${#missing[@]}" -gt 0 ] || return 0
  if ! ask "  Missing packages: ${missing[*]}. Install them now?"; then
    warn "missing packages: apt install --no-install-recommends ${missing[*]}"
    return 1
  fi
  if [ "$DRY" -eq 1 ]; then
    would "install the packages ${missing[*]}"
    return 1
  fi
  if out=$(DEBIAN_FRONTEND=noninteractive apt-get install -y -q --no-install-recommends "${missing[@]}" 2>&1); then
    ok "installed: ${missing[*]}"
    return 0
  fi
  warn "apt-get install ${missing[*]} failed: $(last_lines 2 "$out")"
  return 1
}

need_user() {
  local name=$1
  shift
  if id -u "$name" >/dev/null 2>&1; then return 0; fi
  if ! run useradd --system --no-create-home --home-dir /nonexistent --shell /usr/sbin/nologin "$@" "$name"; then
    warn "the account $name was not created"
    return 1
  fi
  [ "$DRY" -eq 1 ] || ok "system account $name (no shell, no home directory)"
}

enable_unit() {
  local unit=$1 was
  was=$(systemctl is-enabled "$unit" 2>/dev/null)
  if [ "$DRY" -eq 1 ]; then
    if [ "$was" != enabled ] || ! systemctl is-active --quiet "$unit"; then would "enable and start $unit"; fi
    return 0
  fi
  if ! systemctl enable --now "$unit" >/dev/null 2>&1 || ! systemctl is-active --quiet "$unit"; then
    warn "$unit does not run: systemctl status $unit"
    return 1
  fi
  if [ "$was" != enabled ]; then
    ok "$unit enabled and started"
    undo_step systemctl disable --now "$unit"
  fi
}

db() {
  local client=mariadb
  have mariadb || client=mysql
  "$client" "$@"
}

db_ready() { db -N -B -e 'SELECT 1' >/dev/null 2>&1; }

db_value() { db -N -B -e "$1" 2>/dev/null; }

db_account() { [ "$(db_value "SELECT COUNT(*) FROM mysql.user WHERE User = '$1' AND Host = 'localhost'")" = 1 ]; }

# The second argument may hold a password: it goes to standard input and is never printed.
sql() {
  local out
  if [ "$DRY" -eq 1 ]; then
    would "$1"
    return 0
  fi
  if ! out=$(db 2>&1 <<<"$2"); then
    warn "$1: the database refused (${out:-no message})"
    return 1
  fi
}

sql_file() {
  local file=$1 out
  shift
  if [ "$DRY" -eq 1 ]; then
    would "run $file in the database"
    return 0
  fi
  if ! out=$(db "$@" 2>&1 < "$SRC/$file"); then
    warn "$file: the database refused ($(last_lines 2 "$out"))"
    return 1
  fi
  [ -z "$out" ] || printf '%s\n' "$out"
}

service_account() {
  local name=$1
  ACCOUNT_PASSWORD=$2
  if db_account "$name"; then
    [ -z "$ACCOUNT_PASSWORD" ] || return 0
    ask "  The database account $name exists, but no file holds its password. Set a new one?" || return 1
    ACCOUNT_PASSWORD=$(new_password)
    sql "set a new password for the database account $name" "ALTER USER '$name'@'localhost' IDENTIFIED BY '$ACCOUNT_PASSWORD'"
    return
  fi
  [ -n "$ACCOUNT_PASSWORD" ] || ACCOUNT_PASSWORD=$(new_password)
  sql "create the database account $name" "CREATE USER '$name'@'localhost' IDENTIFIED BY '$ACCOUNT_PASSWORD'" || return 1
  [ "$DRY" -eq 1 ] || ok "database account $name"
}
