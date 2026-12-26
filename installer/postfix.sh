# shellcheck shell=bash disable=SC2034

FROM_CHECK='{ inet:127.0.0.1:8892, connect_timeout=5s, command_timeout=10s, content_timeout=30s, default_action=accept }'
SENDER_MAP=mysql-sender-login-maps.cf

section_postfix() {
  local out service services=()
  if [ "$MAIL_PLANNED" -eq 1 ]; then
    would "add the rules for senders and the daily limit to the new mail server"
    return 0
  fi
  if ! have postconf; then
    warn "Postfix was not found: apt install postfix postfix-mysql"
    return 1
  fi
  if ! out=$(postfix check 2>&1); then
    warn "postfix check reports an error before any change, so nothing was changed: $(last_lines 2 "$out")"
    return 1
  fi
  mapfile -t services < <(sending_services)
  if [ "${#services[@]}" -eq 0 ]; then
    warn "$ETC/postfix/master.cf has neither submission (587) nor submissions (465), so there is no place for the rules of senders"
    return 1
  fi
  CHANGED=0
  daily_limit || return 1
  sender_map || return 1
  from_check || return 1
  foreign_senders "${services[@]}"
  wire_postfix "${services[@]}" || return 1
  [ "$DRY" -eq 1 ] || postfix_state "${services[@]}"
}

sending_services() {
  postconf -M 2>/dev/null | awk '$2 == "inet" && $1 ~ /(^|:)(submission|submissions|smtps|587|465)$/ { print $1 }'
}

daily_limit() {
  local file="$ETC/mailpanel-policy.cf" password=""
  password=$(file_kv "$file" password)
  if [ -n "$password" ] && ! valid_secret "$password"; then
    note "the password in $file has characters that are not allowed here, so it gets a new one"
    password=""
  fi
  service_account mailpolicy "$password" || return 1
  if [ ! -f "$file" ] || [ "$(file_kv "$file" password)" != "$ACCOUNT_PASSWORD" ]; then
    put_text "$file" 640 root nogroup < <(fill "$SRC/system/mailpanel-policy.cf.example" HASLO_MAILPOLICY "$ACCOUNT_PASSWORD") || return 1
  else
    set_rights "$file" 640 root nogroup || return 1
  fi
  if [[ "$(db_value "SHOW GRANTS FOR 'mailpolicy'@'localhost'")" != *policy_settings* ]]; then
    sql "let mailpolicy count sent messages" "GRANT SELECT (email, daily_send_limit) ON mailserver.virtual_users TO 'mailpolicy'@'localhost';
GRANT SELECT ON mailserver.policy_settings TO 'mailpolicy'@'localhost';
GRANT SELECT, INSERT, UPDATE ON mailserver.send_counters TO 'mailpolicy'@'localhost';" || return 1
  fi
  put "$SRC/scripts/$POLICY_SCRIPT" "$LOCAL/bin/$POLICY_SCRIPT" 755 root root || return 1
  service_rights now
  [ "$DRY" -eq 0 ] || return 0
  if ! MYSQL_PWD="$ACCOUNT_PASSWORD" db -u mailpolicy -h 127.0.0.1 -N -B -e 'SELECT COUNT(*) FROM policy_settings' mailserver >/dev/null 2>&1; then
    warn "the account mailpolicy cannot read the database, so the daily limit would not be enforced (password in $file?)"
    return 1
  fi
}

sender_map() {
  local target="$ETC/postfix/$SENDER_MAP" from key value values=()
  from=$(postconf -h virtual_mailbox_maps 2>/dev/null | tr -s ', ' '\n' | sed -nE 's#^(proxy:)?mysql:(/.+)$#\2#p' | head -n 1)
  [ ! -f "$target" ] || from=$target
  if [ -z "$from" ] || [ ! -f "$from" ]; then
    warn "virtual_mailbox_maps of Postfix names no MySQL file, so the list of allowed senders cannot be made from it: see system/postfix/$SENDER_MAP.example"
    return 1
  fi
  for key in user password hosts dbname; do
    value=$(file_kv "$from" "$key")
    if [ -z "$value" ]; then
      warn "$from has no line \"$key = ...\", so the list of allowed senders was not made"
      return 1
    fi
    values+=("$value")
  done
  put_text "$target" 640 root postfix < <(MAP_USER="${values[0]}" MAP_PASSWORD="${values[1]}" MAP_HOSTS="${values[2]}" MAP_DBNAME="${values[3]}" awk '
    /^(user|password|hosts|dbname) = / { print $1 " = " ENVIRON["MAP_" toupper($1)]; next }
    { print }' "$SRC/system/postfix/$SENDER_MAP.example")
}

from_check() {
  local unit=mailpanel-from-check.service before=$CHANGED
  need_packages python3-milter || return 1
  need_user mailfrom || return 1
  CHANGED=0
  put "$SRC/scripts/mailpanel-from-check.py" "$LOCAL/bin/mailpanel-from-check.py" 755 root root || return 1
  put "$SRC/system/systemd/$unit" "$ETC/systemd/system/$unit" 644 root root || return 1
  if [ "$DRY" -eq 0 ] && [ "$CHANGED" -eq 1 ]; then
    systemctl daemon-reload
    if systemctl is-active --quiet "$unit"; then systemctl restart "$unit"; fi
  fi
  CHANGED=$((CHANGED | before))
  enable_unit "$unit" || return 1
  [ "$DRY" -eq 0 ] || return 0
  for _ in 1 2 3 4 5 6 7 8 9 10; do
    if "$LOCAL/bin/mailpanel-from-check.py" --probe >/dev/null 2>&1; then return 0; fi
    sleep 0.5
  done
  warn "mailpanel-from-check does not refuse a foreign From address: journalctl -u $unit"
  return 1
}

foreign_senders() {
  local count login from bare owners list=""
  if ! have journalctl || [ "$(service_option "$1" smtpd_sender_login_maps)" = "mysql:$ETC/postfix/$SENDER_MAP" ]; then return 0; fi
  while read -r count login from; do
    [[ "$login$from" =~ ^[A-Za-z0-9@._+=/-]+$ ]] || continue
    bare="${from%%[+@]*}@${from##*@}"
    owners=$(db_value "SELECT LOWER(email) FROM mailserver.virtual_users WHERE email IN ('$from', '$bare')
      UNION SELECT LOWER(destination) FROM mailserver.virtual_aliases WHERE source IN ('$from', '$bare')")
    grep -qxF -- "${login,,}" <<<"$owners" || list+="    $login sent as $from ($count times)"$'\n'
  done < <(journalctl -u 'postfix*' --since '-30 days' -o cat --no-pager -q 2>/dev/null | awk '
    / client=.*sasl_username=/ { user = $0; sub(/.*sasl_username=/, "", user); sub(/[, ].*/, "", user); login[$1] = user }
    / from=</ && ($1 in login) { split($0, part, /[<>]/); if (part[2] != "") print login[$1], part[2] }' | sort | uniq -c | sort -rn 2>/dev/null | head -n 50)
  [ -n "$list" ] || return 0
  note "In the last 30 days these accounts sent with an address that is not theirs. From now on Postfix refuses that:"
  printf '%s' "$list"
  note "If one of them is a program of yours, make its address an alias of the account it signs in to."
}

service_option() { postconf -P "$1/inet/$2" 2>/dev/null | sed -E 's/^[^=]*= ?//'; }

main_option() {
  local name=$1 value=$2 now
  now=$(postconf -h "$name" 2>/dev/null)
  [ "$now" != "$value" ] || return 0
  CHANGED=1
  run postconf -e "$name = $value"
}

set_option() {
  local service=$1 name=$2 value=$3 needed=${4:-} now
  now=$(service_option "$service" "$name")
  if [ -n "$now" ]; then
    if [ "$now" = "$value" ] || [[ -n "$needed" && "$now" == *"$needed"* ]] || [ -z "$needed" ]; then return 0; fi
    warn "$service in master.cf has its own $name ($now). Add this to it: $needed"
    return 0
  fi
  CHANGED=1
  run postconf -P -e "$service/inet/$name=$value"
}

wire_postfix() {
  local service value out
  if [ "$DRY" -eq 0 ]; then keep "$ETC/postfix/main.cf" "$ETC/postfix/master.cf" || return 1; fi
  value=$(postconf -h mua_data_restrictions 2>/dev/null)
  case "$value" in
    *unix:private/policy-daily*) ;;
    "") main_option mua_data_restrictions "reject_unauth_pipelining, check_policy_service unix:private/policy-daily" ;;
    *) main_option mua_data_restrictions "$value, check_policy_service unix:private/policy-daily" ;;
  esac
  value=$(postconf -h mua_sender_restrictions 2>/dev/null)
  case "$value" in
    *sender_login_mismatch*) ;;
    "") main_option mua_sender_restrictions "reject_non_fqdn_sender, reject_authenticated_sender_login_mismatch" ;;
    *) main_option mua_sender_restrictions "reject_authenticated_sender_login_mismatch, $value" ;;
  esac
  value=$(postconf -h mua_milters 2>/dev/null)
  if [[ "$value" != *127.0.0.1:8892* ]]; then
    [ -n "$value" ] || value=$(postconf -h smtpd_milters 2>/dev/null)
    main_option mua_milters "$FROM_CHECK${value:+, $value}"
  fi
  main_option smtpd_policy_service_default_action DUNNO
  value="nobody argv=/usr/bin/php $LOCAL/bin/$POLICY_SCRIPT"
  if [[ "$(postconf -M policy-daily/unix 2>/dev/null)" != *"user=$value" ]]; then
    CHANGED=1
    run postconf -M -e "policy-daily/unix=policy-daily unix - n n - 0 spawn user=$value"
  fi
  for service in "$@"; do
    # shellcheck disable=SC2016
    set_option "$service" smtpd_data_restrictions '$mua_data_restrictions' unix:private/policy-daily
    set_option "$service" smtpd_recipient_limit 50
    set_option "$service" smtpd_sender_login_maps "mysql:$ETC/postfix/$SENDER_MAP" "$SENDER_MAP"
    # shellcheck disable=SC2016
    set_option "$service" smtpd_sender_restrictions '$mua_sender_restrictions' reject_authenticated_sender_login_mismatch
    # shellcheck disable=SC2016
    set_option "$service" smtpd_milters '$mua_milters' 127.0.0.1:8892
  done
  if [ "$DRY" -eq 1 ] || [ "$CHANGED" -eq 0 ]; then return 0; fi
  touched postfix
  if ! out=$(postfix check 2>&1) || ! systemctl reload postfix; then
    revert "$ETC/postfix/main.cf" "$ETC/postfix/master.cf"
    systemctl reload postfix
    warn "Postfix does not accept the new settings, so the previous main.cf and master.cf are back: $(last_lines 2 "$out")"
    return 1
  fi
  ok "Postfix: new settings, checked and reloaded"
}

postfix_state() {
  local service part missing=()
  [[ "$(postconf -h mua_data_restrictions)" == *unix:private/policy-daily* ]] || missing+=("mua_data_restrictions without the daily limit")
  [ "$(postconf -h smtpd_policy_service_default_action)" = DUNNO ] || missing+=("smtpd_policy_service_default_action is not DUNNO")
  [ -n "$(postconf -M policy-daily/unix 2>/dev/null)" ] || missing+=("the service policy-daily is not in master.cf")
  for service in "$@"; do
    for part in smtpd_data_restrictions smtpd_recipient_limit smtpd_sender_login_maps smtpd_sender_restrictions smtpd_milters; do
      [ -n "$(service_option "$service" "$part")" ] || missing+=("$service without $part")
    done
  done
  if [ "${#missing[@]}" -eq 0 ]; then
    ok "$*: own address as the sender (envelope and From), the daily limit, at most $(service_option "$1" smtpd_recipient_limit) recipients in one message"
  else
    warn "Postfix is not complete: $(printf '%s; ' "${missing[@]}")"
  fi
}
