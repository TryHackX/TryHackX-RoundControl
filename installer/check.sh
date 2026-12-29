# shellcheck shell=bash disable=SC2034

section_check() {
  local out rc
  if [ "$DRY" -eq 1 ]; then return 0; fi
  if [ ! -x "$LOCAL/sbin/mailpanel-check" ]; then
    warn "$LOCAL/sbin/mailpanel-check is missing: run the section helpers first"
    return 1
  fi
  "$LOCAL/sbin/mailpanel-check" run >/dev/null 2>&1
  out=$("$LOCAL/sbin/mailpanel-check" 2>&1)
  rc=$?
  printf '%s\n' "$out"
  case "$rc" in
    0) ok "the self-check found no problem" ;;
    1) warn "the self-check found problems, each with a command that repairs it (list above; also in the panel)" ;;
    *) warn "the self-check did not finish: mailpanel-check" ;;
  esac
}
