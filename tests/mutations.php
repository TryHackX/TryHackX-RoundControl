<?php
declare(strict_types=1);

/**
 * Do the tests notice when a protection disappears? Breaks one place at a time in a copy of the project and runs the
 * suite that should fail. Exit code 1: a break that no suite noticed. Exit code 2: a pattern that is not in its file
 * exactly once, or a suite that fails without any break; then the table below has to follow the code.
 *
 *   php tests/mutations.php                  all of them
 *   php tests/mutations.php csrf sign-up     those with these words in the name
 *   php tests/mutations.php --jobs=4         at most so many at once
 *   php tests/mutations.php --list           names, files and suites
 *
 * Needs the database variables of tests/lib.php.
 */

require __DIR__ . '/lib.php';

const PORTAL  = 'app/src/Portal/PortalController.php';
const LIMITS  = 'app/src/Security/RateLimiter.php';
const NAMES   = 'app/src/Users/NamePolicy.php';
const ACCOUNT = 'app/src/Panel/AccountActions.php';
const USERS   = 'app/src/Panel/UserAdminRepository.php';
const BANS    = 'app/src/Panel/BanActions.php';
const GUARD   = 'app/src/Panel/BanGuard.php';
const SAFETY  = 'app/src/Panel/SecurityActions.php';
const ADMINS  = 'app/src/Admin/AdminRepository.php';
const JAILS   = 'app/src/System/JailConfig.php';
const POLICY  = 'scripts/mailpanel-policy-daily.php';
const SCHEMA  = 'sql/panel_schema.sql';

/** name => [file, what stands there, what comes instead, suites] */
$table = [
    // sessions, tokens, headers
    'csrf: forms of the panel'              => ['app/src/Panel/PanelController.php', "if (!Csrf::check(Http::post('_csrf'))) {", 'if (false) {', 'http_security'],
    'csrf: signing out'                     => ['panel/logout.php', "if (Http::isPost() && Csrf::check(Http::post('_csrf'))) {", 'if (true) {', 'http_security'],
    'csrf: forms of the portal'             => [PORTAL, "if (!Csrf::check(Http::post('_csrf'))) {", 'if (false) {', 'http_login'],
    'headers: panel'                        => ['app/src/Support/SecurityHeaders.php', "public static function sendPanel(): void\n    {\n", "public static function sendPanel(): void\n    {\n        return;\n", 'http_security'],
    'headers: inline scripts on the portal' => ['app/src/Support/SecurityHeaders.php', "\"script-src 'self'\" . \$list('script')", "\"script-src 'self' 'unsafe-inline' 'unsafe-eval'\" . \$list('script')", 'http_security'],
    'session: the same id after signing in' => [PORTAL, "        Session::regenerate();\n        Csrf::rotate();\n        \$_SESSION['admin_id']", "        Csrf::rotate();\n        \$_SESSION['admin_id']", 'http_security'],
    'session: cookie readable by scripts'   => ['app/src/Support/Session.php', "'httponly' => true,\n            'samesite' => 'Lax',\n        ]);\n        session_start();", "'httponly' => false,\n            'samesite' => 'None',\n        ]);\n        session_start();", 'http_security'],
    'session: no end when idle'             => ['app/src/Admin/AdminGuard.php', '$now - $last > self::IDLE_SECONDS || ', '', 'db_admin'],
    'session: survives a new password'      => ['app/src/Admin/AdminGuard.php', "return \$row !== null && hash_equals(\$fp, hash('sha256', (string) \$row['pwd_hash']));", 'return $row !== null;', 'db_admin'],
    'session: the portal page for a script' => ['panel/index.php', 'AdminGuard::ensure(Http::wantsJson());', 'AdminGuard::ensure();', 'http_login'],
    'password questions without an end'     => ['app/src/Panel/Reauth.php', 'if ($fails >= self::LIMIT) {', 'if (false) {', 'http_panel'],

    // signing in
    'sign-in: tile after a new password'    => [PORTAL, "if (\$row === null || !hash_equals(\$this->flow->adminFp(), hash('sha256', (string) \$row['pwd_hash']))) {", 'if ($row === null) {', 'http_security'],
    'sign-in: tile from another address'    => ['app/src/Auth/AuthFlow.php', " || (\$stage !== 'password' && (\$flow['ip'] ?? '') !== Ip::raw())", '', 'security'],
    'sign-in: no CAPTCHA'                   => [PORTAL, "if (!Ip::isTrusted(Ip::raw()) && \$this->captchaFailed('login')) {", 'if (false) {', 'http_captcha'],
    'sign-in: no limit per account'         => [LIMITS, "\$rules = [['email = ? AND ip = ?', [\$email, \$key], \$this->pairLimit()]];", '$rules = [];', 'db_login'],
    'sign-in: no limit per client'          => [LIMITS, "\$rules[] = ['ip = ?', [\$key], \$this->clientLimit()];", '', 'db_login'],
    'sign-in: no limit per IPv6 network'    => [LIMITS, "\$rules[] = ['ip BETWEEN ? AND ? AND LENGTH(ip) = 16', Ip::keyRange(\$ipBin, self::NETWORK_BITS), max(self::NETWORK_LOGINS, \$this->clientLimit())];", '', 'db_login'],
    'sign-in: password checked when locked' => [PORTAL, "\$attempt = \$this->limiter->begin(\$kind, \$email, \$ipBin);\n        if (\$attempt['blocked'] !== null) {", "\$attempt = \$this->limiter->begin(\$kind, \$email, \$ipBin);\n        if (false) {", 'db_login'],
    'sign-in: huge passwords are hashed'    => [PORTAL, 'if (strlen($password) > 4 * Password::MAX_LENGTH) {', 'if (false) {', 'db_login'],
    'sign-in: quick for unknown names'      => ['app/src/Auth/AdminAuthenticator.php', "Password::verifyAdmin(\$password, \$row !== null ? (string) \$row['pwd_hash'] : self::DUMMY_HASH)", "\$row !== null && Password::verifyAdmin(\$password, (string) \$row['pwd_hash'])", 'db_login'],
    'sign-in: portal ban ignored'           => [PORTAL, "if (!Ip::isTrusted(Ip::raw()) && \$this->limiter->ipBlockedUntil(Ip::bin()) !== null) {\n                if (", "if (false) {\n                if (", 'db_login'],
    'sign-in: nothing for Fail2Ban'         => [PORTAL, "        AuthLog::failure(\$kind, \$email);\n", '', 'http_addresses'],
    'sign-in: mailboxes at the panel host'  => [PORTAL, "        if (Urls::onPanelHost()) {\n            \$this->refused(\$kind, \$email);\n        }\n", '', 'http_addresses'],
    'entry: the link works again'           => [ADMINS, 'SET entry_hash = NULL, entry_until = NULL WHERE', 'SET last_login = NOW() WHERE', 'http_addresses'],
    'entry: the link has no end'            => [ADMINS, ' AND entry_until > NOW()', '', 'http_addresses'],
    'entry: the link after a new password'  => [ADMINS, 'SET pwd_hash = ?, entry_hash = NULL WHERE', 'SET pwd_hash = ? WHERE', 'http_addresses'],
    'entry: the link from a banned address' => [PORTAL, "if (!Ip::isTrusted(Ip::raw()) && \$this->limiter->ipBlockedUntil(Ip::bin()) !== null) {\n            return null;", "if (false) {\n            return null;", 'http_addresses'],
    'entry: the panel shows itself'         => ['app/src/Portal/PanelEntry.php', "if (empty(\$_SESSION['admin_id']) && Urls::panelHidden() && !(new AuthFlow())->valid('code')) {", 'if (false) {', 'http_addresses'],
    'entry: the webmail names the panel'    => ['panel/index.php', "(Urls::panelHidden() ? '..' : Urls::panel())", 'Urls::panel()', 'http_addresses'],
    'code: not asked for'                   => [PORTAL, "if (!\$this->admins->hasCode(\$admin['id'])) {", 'if (true) {', 'http_code'],
    'code: works twice'                     => ['app/src/Security/Totp.php', ' && $step > $lastStep', '', 'http_code'],
    'code: no limit per administrator'      => [LIMITS, "\$rules[] = ['email = ?', [\$email], self::CODES_PER_ADMIN];", '', 'http_code'],
    'code: backup codes work twice'         => [ADMINS, "->execute([json_encode(\$rest), \$id]);", "->execute([json_encode(\$left), \$id]);", 'http_code'],
    'code: backup codes in plain text'      => [ADMINS, "(string) Crypt::mac(\$id . '|' . Totp::normalizeBackup(\$c))", 'Totp::normalizeBackup($c)', 'http_code'],

    // signing up
    'sign-up: no CAPTCHA'                   => [PORTAL, "if (\$this->captchaFailed('register')) {", 'if (false) {', 'db_registration'],
    'sign-up: open when closed'             => ['app/src/Users/Registration.php', "return self::mode() !== 'closed' && \$this->users->registrationDomains() !== [];", 'return true;', 'db_registration'],
    'sign-up: accounts without approval'    => [PORTAL, "\$waiting = Settings::text('registration_mode') === 'approval';", '$waiting = false;', 'db_registration'],
    'sign-up: no limit per period'          => [LIMITS, 'if ($max > 0 && $count >= $max) {', 'if (false) {', 'db_registration'],
    'sign-up: no minimum interval'          => [LIMITS, 'if ($gap > 0 && $age !== null && $age < $gap) {', 'if (false) {', 'db_registration'],
    'sign-up: no limit for all time'        => [LIMITS, 'if ($total > 0 && $this->newAccounts(Ip::keyRange($ipBin), 0)[0] >= $total) {', 'if (false) {', 'db_registration'],
    'sign-up: no limit per IPv6 network'    => [LIMITS, 'if (strlen($ipBin) === 16 && $this->newAccounts(', 'if (false && $this->newAccounts(', 'db_registration'],
    'sign-up: no limit per day'             => [LIMITS, 'if ($day > 0 && $this->newAccounts(null, 24)[0] >= $day) {', 'if (false) {', 'db_registration'],
    'sign-up: two at once pass the limits'  => [LIMITS, "return \$this->lock('reg_all', 5);", 'return true;', 'db_registration'],
    'sign-up: names can be listed'          => [LIMITS, "                if ((int) \$s->fetchColumn() >= \$limit) {\n                    return false;\n                }\n", '', 'db_registration'],
    'sign-up: weak passwords'               => [PORTAL, '$problem = Password::problem($pass, $email);', '$problem = null;', 'db_registration'],
    'name: of a deleted account'            => [NAMES, "if ((\$deleted = \$this->users->deletedAt(\$email, Settings::int('deleted_name_hold_days'))) !== null) {", 'if (($deleted = null) !== null) {', 'db_registration'],
    'name: old messages on the disk'        => [NAMES, 'if ($this->users->filesLeft($email)) {', 'if (false) {', 'db_registration'],
    'name: old contacts in the webmail'     => [NAMES, 'if ($this->users->webmailLeft($email)) {', 'if (false) {', 'db_registration'],
    'name: already forwarded'               => [NAMES, 'if (($from = $this->users->aliasesFrom($email)) !== []) {', 'if (($from = []) !== []) {', 'db_registration'],
    'name: somebody forwards to it'         => [NAMES, 'if (($to = $this->users->aliasesPointingTo($email)) !== []) {', 'if (($to = []) !== []) {', 'db_registration'],
    'name: waits for approval'              => [NAMES, 'if ($this->users->pending($email)) {', 'if (false) {', 'db_registration'],
    'name: of an administrator'             => [NAMES, 'if ((new AdminRepository($this->pdo))->findByEmail($email) !== null) {', 'if (false) {', 'db_registration'],

    // accounts in the panel
    'account: number and address differ'    => [ACCOUNT, "if (\$stored === null || Accounts::normalize(\$stored) !== Accounts::normalize((string) (\$_POST[\$emailField] ?? ''))) {", 'if ($stored === null) {', 'db_accounts'],
    'account: weak password'                => [ACCOUNT, "\$pass = \$this->postedPassword('nu_password', 'nu_password2', \$email);", "\$pass = (string) (\$_POST['nu_password'] ?? '');", 'db_accounts'],
    'account: any domain'                   => [ACCOUNT, "        \$problem = Accounts::addressProblem(\$local, \$domain, \$this->names->domains());\n        if (\$problem !== null) {\n            \$this->r->error", "        \$problem = Accounts::addressProblem(\$local, \$domain, [\$domain]);\n        if (\$problem !== null) {\n            \$this->r->error", 'db_accounts'],
    'account: new password without asking'  => [ACCOUNT, "if (\$this->reauth->confirm((string) (\$_POST[Reauth::FIELD] ?? ''), Lang::site('audit.reauth_what_reset', ['email' => \$email, 'id' => \$id])) === null) {", 'if (false) {', 'db_accounts'],
    'account: deleted without asking'       => [ACCOUNT, "if (\$this->reauth->confirm((string) (\$_POST[Reauth::FIELD] ?? ''), Lang::site('audit.reauth_what_delete', ['email' => \$email, 'id' => \$id])) === null) {", 'if (false) {', 'db_accounts'],
    'account: higher send limit unasked'    => [ACCOUNT, 'return !SendLimit::looser($new ?? $global, $old ?? $global)', 'return true || !SendLimit::looser($new ?? $global, $old ?? $global)', 'db_accounts'],
    'account: programs stay connected'      => [ACCOUNT, '$cut = Mailboxes::disconnect($email);', '$cut = true;', 'db_accounts'],
    'account: gets the old mailbox'         => [ACCOUNT, "if (!\$this->limitAllowed(\$limit, null, \$email) || !\$this->clearOldMailbox(\$email)) {", 'if (!$this->limitAllowed($limit, null, $email)) {', 'db_accounts'],
    'account: forwards stay after deleting' => [USERS, "                \$names->deleteAlias((int) \$alias);\n", '', 'db_accounts'],
    'account: history stays after deleting' => [USERS, "foreach (['user_login_events', 'send_counters'] as \$table) {", "foreach (['send_counters'] as \$table) {", 'db_accounts'],
    'account: address of the former owner'  => [USERS, "AND re.created_at > COALESCE((SELECT d.deleted_at FROM deleted_accounts d WHERE d.email = re.email), '1000-01-01')", '', 'db_accounts'],
    'account: quota of admin@ overwritten'  => [USERS, "UPDATE virtual_users SET quota_mb = ? WHERE email NOT LIKE 'admin@%'", 'UPDATE virtual_users SET quota_mb = ?', 'db_settings'],
    'account: yesterday counted as today'   => [USERS, 'AND day = CURDATE()', 'AND day = CURDATE() - INTERVAL 1 DAY', 'http_lists'],
    'account: no addresses shown'           => [ACCOUNT, "\$this->users->ipFlags((int) (\$_POST['id'] ?? \$_GET['id'] ?? 0))", '[]', 'http_lists'],

    // settings that weaken the protection
    'settings: weaker without asking'       => ['app/src/Panel/SettingsActions.php', "if (!\$this->reauth->required(\$reason, Lang::site('audit.reauth_what_' . \$what))) {", 'if (false) {', 'db_settings'],
    'settings: lock rules'                  => [SAFETY, "if (\$looser && !\$this->reauth->required('lock_rules'", "if (false && !\$this->reauth->required('lock_rules'", 'db_settings'],
    'settings: password rules'              => [SAFETY, "if (\$looser && !\$this->reauth->required('password_rules'", "if (false && !\$this->reauth->required('password_rules'", 'db_settings'],
    'settings: alarms'                      => [SAFETY, "if (\$weaker && !\$this->reauth->required('notify'", "if (false && !\$this->reauth->required('notify'", 'db_settings'],
    'settings: trusted addresses'           => [SAFETY, "if (\$new !== Settings::text('trusted_ips') && !\$this->reauth->required('trusted'", "if (false && !\$this->reauth->required('trusted'", 'db_settings'],
    'settings: CAPTCHA without keys'        => ['app/src/Panel/SettingsActions.php', 'if (!Captcha::activeIn($next)) {', 'if (false) {', 'http_captcha'],
    'settings: saved though Postfix failed' => [SAFETY, "\$saved = \$res['ok'] || \$res['code'] === Postfix::SAVED_NOT_RELOADED;", '$saved = true;', 'db_settings'],
    'settings: secret in the audit log'     => ['app/src/Panel/Changes.php', "preg_match(self::SECRET, \$key) === 1", 'false', 'db_settings'],

    // bans, Fail2Ban
    'ban: trusted address'                  => [GUARD, "return Ip::isTrusted(\$ip) ? t('msg.bans.trusted') : null;", 'return null;', 'db_bans'],
    'ban: own address'                      => [GUARD, 'if (Ip::same($ip, Ip::raw())) {', 'if (false) {', 'db_bans'],
    'ban: address of the server'            => [GUARD, "        if (self::isServer(\$ip)) {\n            return t('msg.bans.server');\n        }\n", '', 'db_bans'],
    'ban: from the scanner, unchecked'      => ['app/src/Panel/ScanActions.php', "        if (\$why !== null) {\n            \$this->r->error = \$why;\n            return;\n        }\n", '', 'db_bans'],
    'ban: for good without asking'          => [BANS, "return \$this->reauth->required('long_ban', Lang::site('audit.reauth_what_ban', ['ip' => \$ip]));", 'return true;', 'db_bans'],
    'ban: moved although the new one failed' => [BANS, "\$this->r->error = t('msg.f2b.move_failed');\n            return;", "\$this->r->error = t('msg.f2b.move_failed');", 'db_bans'],
    'ban: moved, the old one stays unsaid'  => [BANS, 'if (!Fail2ban::unban($from, $ip)) {', 'if (false) {', 'db_bans'],
    'ban: end times not read'               => ['app/src/System/Fail2ban.php', ' = ((\d{4})-\d{2}-\d{2} \d{2}:\d{2}:\d{2})$/', ' = ((\d{4})/\d{2}/\d{2} \d{2}:\d{2}:\d{2})$/', 'system'],
    'ban: silence read as "nobody"'         => ['app/src/System/Fail2ban.php', "        \$jails = self::jails();\n        if (\$jails === null) {\n            return null;\n        }\n", "        \$jails = self::jails() ?? [];\n", 'system'],
    'ban: a PHP warning'                    => ['app/src/Panel/TempBans.php', "        if (\$bin === null || \$seconds < self::MIN_SECONDS", "        \$x = \$noSuchVariable;\n        if (\$bin === null || \$seconds < self::MIN_SECONDS", 'db_bans'],
    'fail2ban: two jails swapped'           => [JAILS, "'dovecot'  => 'dovecot',\n        'postfix'  => 'postfix-sasl',", "'dovecot'  => 'postfix-sasl',\n        'postfix'  => 'dovecot',", 'db_fail2ban'],
    'fail2ban: a line lost'                 => [JAILS, "\$lines[\$i] = \$key . ' = ' . \$new;", 'unset($lines[$i]);', 'db_fail2ban'],
    'fail2ban: the whole Internet ignored'  => [JAILS, 'if (!in_array($entry, $known, true) && !self::ignoreEntryOk($entry)) {', 'if (false) {', 'db_fail2ban'],
    'scanner: trusted addresses listed'     => ['app/src/Panel/ScanActions.php', "if (\$row['c'] < 1 || BanGuard::skipped(\$row['ip'])) {", "if (\$row['c'] < 1) {", 'http_lists'],
    'quota: not read from Dovecot'          => ['app/src/System/Mailboxes.php', "str_contains(\$line, 'Type=STORAGE')", "str_contains(\$line, 'Type=SPACE')", 'system'],

    // raw text in HTML and in files
    'html: audit log'                       => ['app/templates/panel/partials/audit_rows.php', "<td><?= Html::e(\$r['details']) ?></td>", "<td><?= \$r['details'] ?></td>", 'http_lists'],
    'html: sign-ups'                        => ['app/templates/panel/partials/reg_rows.php', "<td><?= Html::e(\$r['email']) ?></td>", "<td><?= \$r['email'] ?></td>", 'http_lists'],
    'html: sign-ins of administrators'      => ['app/templates/panel/partials/admin_rows.php', "<strong><?= Html::e(\$r['username']) ?></strong>", "<strong><?= \$r['username'] ?></strong>", 'http_lists'],
    'html: reasons of bans'                 => ['app/templates/panel/partials/ban_rows.php', "<td><?= Html::e(\$b['reason']) ?></td>", "<td><?= \$b['reason'] ?></td>", 'http_lists'],
    'html: address on the password screen'  => ['app/src/Portal/Screens.php', "        \$e       = Html::e(\$email);\n", "        \$e       = \$email;\n", 'security'],
    'page: a PHP warning on the server'     => ['app/templates/portal/page.php', '<main class="scene">', '<?php echo $noSuchVariable; ?><main class="scene">', 'http_login'],
    'csv: formulas run in a spreadsheet'    => ['app/src/Panel/LogActions.php', "return \$text !== '' && str_contains(\"=+-@\\t\", \$text[0]) ? \"'\" . \$text : \$text;", 'return $text;', 'http_lists'],
    'lists: the search counts everything'   => ['app/src/Panel/LogActions.php', "\$this->logs->count(\$list, \$q['search'])", '$this->logs->count($list)', 'http_lists'],

    // logs and their cleaning
    'cleaning: twice a day'                 => ['app/src/Admin/LogRetention.php', "        if (\$st->rowCount() !== 1) {\n            return false;\n        }\n", '', 'db_retention'],
    'cleaning: contacts of the new owner'   => ['app/src/Admin/LogRetention.php', '$names->exists((string) $email) || ', '', 'db_retention'],
    'cleaning: less than 90 days'           => [SCHEMA, 'GREATEST(p_days, 90)', 'p_days', 'db_retention'],
    'cleaning: sign-ups of living accounts' => [SCHEMA, "              AND (status <> 'success' OR email NOT IN (SELECT email FROM virtual_users))\n", '', 'db_retention'],
    'cleaning: names with files on disk'    => [SCHEMA, ' AND files_left = 0 AND webmail_left = 0', '', 'db_accounts'],
    'rights: the panel writes aliases'      => ['sql/panel_grants.sql', 'GRANT SELECT, DELETE                 ON mailserver.virtual_aliases', 'GRANT SELECT, DELETE, INSERT, UPDATE ON mailserver.virtual_aliases', 'db_schema'],

    // languages
    'language: a wrong key in a condition'  => ['app/src/Panel/LanguageAdmin.php', "t(\$enable ? 'msg.lang.enabled'", "t(\$enable ? 'msg.lang.enabledd'", 'i18n'],
    'language: a wrong key in a template'   => ['app/templates/panel/partials/lang_rows.php', "\$r['enabled'] ? 'panel.lang.turn_off'", "\$r['enabled'] ? 'panel.lang.turn_offf'", 'i18n'],
    'language: a text missing in English'   => ['app/lang/en/portal.php', "    'portal.login.next' => 'Next',\n", '', 'i18n'],
    'language: the default one deleted'     => ['app/src/Panel/LanguageAdmin.php', "return self::fail(t('msg.lang.default_no_delete'));", '', 'http_languages'],
    'language: scripts in a stored package' => ['app/src/I18n/Lang.php', ' && isset($ref[$k]) && self::sanitizeValue($v) !== null) {', ' && isset($ref[$k])) {', 'http_languages'],

    // the webmail plugin
    'webmail: guests are let in'            => ['plugins/custom_auth/custom_auth.php', "        header('Location: ' . self::PORTAL);\n        exit;\n", "        return \$args;\n", 'roundcube_plugin'],
    'webmail: weak passwords'               => ['plugins/custom_auth/custom_auth.php', "            \$args['action'] = 'plugin.password';\n", '', 'roundcube_plugin'],
    'webmail: the portal session goes over' => ['app/src/Auth/RoundcubeImapAuthenticator.php', "            session_id('');\n", '', 'roundcube_auth'],
    'webmail: a plugin cannot refuse'       => ['app/src/Auth/RoundcubeImapAuthenticator.php', "if (!empty(\$auth['abort']) || empty(\$auth['valid'])) {", 'if (false) {', 'roundcube_auth'],

    // scripts of the server
    'policy: the limit is only counted'     => [POLICY, 'cnt = IF(cnt + VALUES(cnt) <= ?, cnt + VALUES(cnt), cnt)', 'cnt = cnt + IF(? > 0, VALUES(cnt), 0)', 'db_policy'],
    'policy: a mail for every refusal'      => [POLICY, '$notice = $first->rowCount() === 1 ?', '$notice = true ?', 'db_policy'],
    'policy: a PHP deprecation'             => [POLICY, "\$db    = null;\n\$attrs = [];\n", "\$db    = null;\n\$attrs = [];\nstrlen(null);\n", 'db_policy'],
    'sign-in script does not go on'         => ['scripts/dovecot-postlogin.sh', "\nexec \"\$@\"\n", "\n", 'scripts_postlogin'],
    'deleting destroys the mailbox'         => ['scripts/mailpanel-delete-user.sh', 'if ! mv -T -- "$REAL" "$DEST"; then', 'if ! rm -rf -- "$REAL"; then', 'scripts_mailbox'],
    'sudo: a backslash in the address'      => ['system/sudoers.d/mailpanel', '(banip|unbanip) [0-9A-Fa-f.:]+$', '(banip|unbanip) [0-9A-Fa-f.\:]+$', 'sudoers'],
    'sudo: rules that lock everyone out stay' => ['installer/helpers.sh', "  revert \"\$to\"\n  warn \"together with", '  warn "together with', 'scripts_install_sudoers'],
    'web: .env can be downloaded'           => ['.htaccess', "RewriteRule (^|/)\\.env - [F,NC]\nRewriteRule \\.env\$ - [F,NC]\n", "RewriteRule (^|/)\\.env - [L]\nRewriteRule \\.env\$ - [L]\n", 'scripts_htaccess'],
    'web: application files can be read'    => ['.htaccess', "RewriteRule ^/?(app|scripts|system|sql|sql_backup|_legacy|plugins\\/[^/]+\\/config)(\\/|\$) - [F,NC]\n", '', 'scripts_htaccess'],
];

/* ---------------------------------------------------------------- */

Suite::$tool     = 0;
Suite::$finished = true;

$jobs = max(1, intdiv(cpus(), 2));
$list = false;
$want = [];
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--jobs=(\d+)$/D', $a, $m) === 1) {
        $jobs = max(1, (int) $m[1]);
    } elseif ($a === '--list') {
        $list = true;
    } elseif (str_starts_with($a, '-')) {
        stop("unknown option $a\nUsage: php tests/mutations.php [--jobs=N] [--list] [word ...]");
    } else {
        $want[] = strtolower($a);
    }
}
$chosen = array_filter($table, static fn(string $name): bool => $want === []
    || array_filter($want, static fn(string $w): bool => str_contains(strtolower($name), $w)) !== [], ARRAY_FILTER_USE_KEY);
if ($chosen === []) {
    stop('no break with ' . implode(', ', $want) . ' in its name');
}
if ($list) {
    foreach ($chosen as $name => [$file, , , $suites]) {
        printf("%-42s %-44s %s\n", $name, $file, $suites);
    }
    exit;
}

$wrong = [];
foreach ($chosen as $name => [$file, $old, , $suites]) {
    $n = is_file(ROOT . "/$file") ? substr_count(repoFile($file), $old) : 0;
    if ($n !== 1) {
        $wrong[] = "$name: the pattern is " . ($n === 0 ? 'not' : "$n times") . " in $file";
    }
    foreach (explode(' ', $suites) as $s) {
        if (!is_file(__DIR__ . "/{$s}_test.php")) {
            $wrong[] = "$name: there is no suite $s";
        }
    }
}
if ($wrong !== []) {
    stop(implode("\n", $wrong));
}

$t0   = microtime(true);
$from = array_values(array_diff(scandir(ROOT) ?: [], ['.', '..', '.git']));
/** The copy of a slot: made once, every break is taken back after its suites. */
$tree = static function (int $slot) use ($from): string {
    $dir = tmpDir("tree$slot");
    return is_file("$dir/portal.php") ? $dir : copyRepo($dir, $from);
};

$needed = array_unique(array_merge(...array_map(static fn(array $m): array => explode(' ', $m[3]), array_values($chosen))));
$broken = [];
$check  = static function (string $suite, int $slot) use ($tree, &$broken): Generator {
    $r = yield [$suite, $tree($slot)];
    if ($r['state'] !== 'ok') {
        $broken[] = "$suite: $r[state] without any break: " . ($r['fails'][0] ?? $r['notes'][0] ?? '');
    }
};
sideBySide(array_map(static fn(string $s): callable => static fn(int $slot): Generator => $check($s, $slot), array_values($needed)), $jobs);
if ($broken !== []) {
    stop(implode("\n", $broken));
}
printf("%d suites pass without a break (%.0f s)\n\n", count($needed), microtime(true) - $t0);

$survived = $useless = [];
$break = static function (string $name, int $slot) use ($chosen, $tree, &$survived, &$useless): Generator {
    [$file, $old, $new, $suites] = $chosen[$name];
    $path = $tree($slot) . "/$file";
    $text = (string) file_get_contents($path);
    file_put_contents($path, str_replace($old, $new, $text));
    $seen = '';
    if (str_ends_with($file, '.php') && ($lint = runPhp(['-l', $path]))[0] !== 0) {
        $useless[] = "$name: the broken file does not even parse: $lint[1]";
        $suites    = '';
    }
    foreach (array_filter(explode(' ', $suites)) as $s) {
        $r = yield [$s, $tree($slot)];
        if ($r['state'] === 'FAILED') {
            $seen = "$s: " . $r['fails'][0];
            break;
        }
    }
    file_put_contents($path, $text);
    if ($seen === '' && $suites !== '') {
        $survived[] = $name;
    }
    printf("%-10s %-42s %s\n", $seen === '' ? 'NOT SEEN' : 'seen', $name, substr($seen, 0, 150));
};
sideBySide(array_map(static fn(string $n): callable => static fn(int $slot): Generator => $break($n, $slot), array_keys($chosen)), $jobs);

printf("\n%d breaks, %d seen, %d not seen, %.0f s\n", count($chosen), count($chosen) - count($survived) - count($useless), count($survived), microtime(true) - $t0);
if ($useless !== []) {
    stop(implode("\n", $useless));
}
if ($survived !== []) {
    echo 'No suite noticed: ', implode('; ', $survived), "\n";
    Suite::$tool = 1;
}
exit;

function stop(string $why): never
{
    fwrite(STDERR, "$why\n");
    Suite::$tool = 2;
    exit;
}
