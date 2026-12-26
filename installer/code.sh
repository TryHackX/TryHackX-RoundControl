# shellcheck shell=bash disable=SC2034

CODE_DIRS=(app assets panel plugins/custom_auth)
CODE_FILES=(portal.php .htaccess config/panel_config.php)

section_code() {
  local file news
  need_packages rsync || return 1
  news=$(code_changes)
  if [ -n "$news" ]; then
    CHANGED=1
    if [ "$DRY" -eq 1 ]; then
      would "replace the code of the panel in $RC_DIR ($(grep -c . <<<"$news") differences)"
    else
      replace_code || return 1
    fi
  fi
  for file in "${CODE_FILES[@]}"; do
    put "$SRC/$file" "$RC_DIR/$file" 644 root root
  done
}

package_version() { sed -nE "s/^define\('APP_VERSION', '([^']+)'\);\r?$/\1/p" "$SRC/app/bootstrap.php"; }

code_changes() {
  local dir
  for dir in "${CODE_DIRS[@]}"; do
    if [ -d "$RC_DIR/$dir" ]; then
      rsync -rlpog --checksum --delete --chown=root:root --chmod=D755,F644 --dry-run --itemize-changes "$SRC/$dir/" "$RC_DIR/$dir/"
    else
      echo "new $dir"
    fi
  done
}

replace_code() {
  local dir old=()
  open_backup || return 1
  for dir in "${CODE_DIRS[@]}"; do
    [ ! -e "$RC_DIR/$dir" ] || old+=("$dir")
  done
  if [ "${#old[@]}" -gt 0 ]; then
    if ! (umask 077 && tar -C "$RC_DIR" -czf "$BACKUP/code.tgz" "${old[@]}"); then
      warn "the previous code could not be copied to $BACKUP/code.tgz, so it stays as it is"
      return 1
    fi
    undo_line "tar -C $(printf '%q' "$RC_DIR") -xpzf \"\$here/code.tgz\" && echo 'put back: the code of the panel'"
  fi
  for dir in "${CODE_DIRS[@]}"; do
    undo_step rm -rf "$RC_DIR/$dir"
  done
  for dir in "${CODE_DIRS[@]}"; do
    if ! mkdir -p "$RC_DIR/$dir" \
        || ! rsync -a --checksum --delete --chown=root:root --chmod=D755,F644 "$SRC/$dir/" "$RC_DIR/$dir/"; then
      warn "$RC_DIR/$dir was not copied completely"
      return 1
    fi
  done
  ok "the code of the panel in $RC_DIR (version $(package_version), root:root)"
}
