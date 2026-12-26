<?php
declare(strict_types=1);

/** The one way to update a database, sql/panel_schema.sql: on 1.4.0, on mail databases of other guides, and run again. */

require __DIR__ . '/lib.php';

$db     = ScratchDb::create();
$schema = repoFile('sql/panel_schema.sql');

/** Columns, indexes and foreign keys, without the collation. */
$layout = static function () use ($db): array {
    $all = static fn(string $sql): array => $db->admin->query($sql)->fetchAll(PDO::FETCH_NUM);
    return [
        'columns' => $all("SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() ORDER BY 1, 2"),
        'indexes' => $all("SELECT TABLE_NAME, INDEX_NAME, NON_UNIQUE, GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() GROUP BY 1, 2, 3 ORDER BY 1, 2"),
        'keys'    => $all("SELECT TABLE_NAME, CONSTRAINT_NAME, DELETE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() ORDER BY 1, 2"),
    ];
};
/** Everything in the database: definitions, rows, procedures, the view. */
$content = static function () use ($db): array {
    $out = ['database' => $db->row("SELECT DEFAULT_COLLATION_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = DATABASE()")];
    foreach ($db->column("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() ORDER BY 1") as $t) {
        $out[$t] = [array_values($db->row("SHOW CREATE TABLE `$t`"))[1], $db->admin->query("SELECT * FROM `$t`")->fetchAll(PDO::FETCH_NUM)];
    }
    foreach (['sp_register_login', 'sp_prune_logs'] as $p) {
        $out[$p] = $db->row("SHOW CREATE PROCEDURE $p")['Create Procedure'] ?? '';
    }
    return $out;
};
$start = static function (string $sql, string $charset = 'utf8mb4') use ($db): void {
    $db->admin->exec("DROP DATABASE `$db->name`");
    $db->admin->exec("CREATE DATABASE `$db->name` CHARACTER SET $charset");
    $db->admin->exec("USE `$db->name`");
    $db->run($sql);
};
$again = static function (string $what) use ($db, $schema, $content): void {
    $before = $content();
    $db->run($schema);
    $after = $content();
    $diff  = array_keys(array_filter($before, static fn($v, $k): bool => $v !== ($after[$k] ?? null), ARRAY_FILTER_USE_BOTH));
    ok($diff === [] && count($before) === count($after), "$what: a second import changes nothing" . ($diff ? ' (changed: ' . implode(', ', $diff) . ')' : ''));
};
$fresh = $layout();
$again('a new database');
eq([$db->setting('registration_mode'), $db->setting('registration_domains')], ['approval', null], 'a new database: registration waits for approval, no domain is open yet');
$db->domain('First.Example');
$db->run($schema);
eq($db->setting('registration_domains'), 'first.example', '... the first import after a domain was added opens that domain');
$db->domain('second.example');
$db->run($schema);
eq($db->setting('registration_domains'), 'first.example', '... a domain added later stays closed');

group('from 1.4.0');
$start(repoFile('tests/probki/baza-1.4.0.sql'));
$db->admin->exec("ALTER DATABASE `$db->name` COLLATE utf8mb4_general_ci");
$users = $db->admin->query('SELECT id, domain_id, password, email, quota_mb, daily_send_limit FROM virtual_users')->fetchAll(PDO::FETCH_NUM);
$alias = $db->admin->query('SELECT * FROM virtual_aliases')->fetchAll(PDO::FETCH_NUM);
$db->run($schema);
eq($layout(), $fresh, 'columns, indexes and foreign keys as in a new database');
eq([$db->admin->query('SELECT id, domain_id, password, email, quota_mb, daily_send_limit FROM virtual_users')->fetchAll(PDO::FETCH_NUM),
    $db->admin->query('SELECT * FROM virtual_aliases')->fetchAll(PDO::FETCH_NUM)], [$users, $alias], count($users) . ' accounts and ' . count($alias) . ' aliases untouched');
$want = [
    'registration_mode'         => ['closed', 'allow_registration = 0 decided, registration_enabled = 1 did not'],
    'ip_max_accounts'           => ['2', 'not accounts_per_ip = 7'],
    'admin_lock_threshold'      => ['4', 'not max_login_attempts = 9'],
    'admin_lock_minutes'        => ['20', 'not ban_duration_minutes = 99'],
    'registration_domains'      => ['example.org', 'the domain that was there'],
    'reserved_local_parts'      => ['info,forum,kontakt', 'a list changed by the owner stays'],
    'rc_login_rate_limit'       => ['3', 'the schema leaves it, the release changes it'],
    'default_language'          => ['pl', 'stays'],
    'log_retention_last_run'    => ['1766600000', 'stays'],
    'registration_max_per_day'  => ['20', 'new'],
    'pwd_block_common'          => ['1', 'new'],
];
foreach ($want as $k => [$v, $why]) {
    eq($db->setting($k), $v, "$k ($why)");
}
eq($db->column("SELECT k FROM app_settings WHERE k IN ('allow_registration', 'registration_enabled', 'accounts_per_ip', 'max_login_attempts', 'ban_duration_minutes',
    'smtp_max_per_hour', 'smtp_max_rcpt_per_msg', 'rc_max_group_members', 'rc_max_disclosed_recipients')"), [], 'the older names are gone');
$created = [];
foreach ($db->admin->query('SELECT email, created_at FROM virtual_users')->fetchAll(PDO::FETCH_NUM) as [$e, $c]) {
    $created[strstr($e, '@', true)] = $c;
}
eq($created, ['admin' => null, 'jan' => '2026-02-01 08:00:00', 'an' => '2026-01-10 09:00:00', 'ala' => '2026-05-02 08:00:00', 'bob_k' => '2026-01-11 09:00:00',
    'ewa' => '2026-06-02 09:00:00', 'olek' => '2026-07-02 09:00:00', 'bobxk' => null, 'kasia' => null, 'forum' => '2026-01-12 09:00:00', 'tracker' => null, 'stary' => null],
    'created_at: the last registration or CREATE_USER entry after the last deletion; whole names only (an/jan, bob_k/bobxk)');
eq($db->admin->query('SELECT email, webmail_left FROM deleted_accounts ORDER BY email')->fetchAll(PDO::FETCH_KEY_PAIR),
    ['ala@example.org' => 0, 'dawny@example.org' => 1, 'ewa@example.org' => 0, 'zostaly@example.org' => 1], 'webmail_left: only for deleted names nobody has now');
$again('1.4.0');
$db->grants('panel_grants.sql', 'postlogin_grants.sql');
$st = $db->connect()->query('CALL sp_prune_logs(365, 5)');
eq(array_keys($st->fetch(PDO::FETCH_ASSOC)), ['audit', 'admin_logins', 'registrations', 'user_logins', 'send_counters', 'deleted_accounts', 'ban_history', 'pending_accounts'],
    'the panel account may call sp_prune_logs; ban_history and pending_accounts at the end of the answer');
$st->closeCursor();

group('registration_mode from every pair of the older settings');
foreach ([['1', '0', 'open'], ['0', '1', 'closed'], [null, '1', 'open'], [null, '0', 'closed'], ['true', '1', 'closed']] as [$allow, $enabled, $mode]) {
    $db->exec("DELETE FROM app_settings WHERE k = 'registration_mode'");
    foreach (['allow_registration' => $allow, 'registration_enabled' => $enabled] as $k => $v) {
        if ($v !== null) {
            $db->set([$k => $v]);
        }
    }
    $db->run($schema);
    eq($db->setting('registration_mode'), $mode, 'allow_registration ' . ($allow ?? 'missing') . ', registration_enabled ' . $enabled . " -> $mode");
}

group('a mail database of another guide');
$guide = static fn(string $charset, string $more, string $fk): string =>
    "CREATE TABLE virtual_domains (id INT NOT NULL AUTO_INCREMENT, name VARCHAR(50) NOT NULL, PRIMARY KEY (id)) ENGINE=InnoDB DEFAULT CHARSET=$charset;
     CREATE TABLE virtual_users (id INT NOT NULL AUTO_INCREMENT, domain_id INT NOT NULL, password VARCHAR(106) NOT NULL, email VARCHAR(100) NOT NULL $more, PRIMARY KEY (id), UNIQUE KEY email (email) $fk) ENGINE=InnoDB DEFAULT CHARSET=$charset;
     CREATE TABLE virtual_aliases (id INT NOT NULL AUTO_INCREMENT, domain_id INT NOT NULL, source VARCHAR(100) NOT NULL, destination VARCHAR(100) NOT NULL, PRIMARY KEY (id) $fk) ENGINE=InnoDB DEFAULT CHARSET=$charset;
     INSERT INTO virtual_domains (name) VALUES ('example.org');
     INSERT INTO virtual_users (domain_id, password, email) VALUES (1, '\$6\$abc', 'jan@example.org');
     INSERT INTO virtual_aliases (domain_id, source, destination) VALUES (1, 'info@example.org', 'jan@example.org');";
$cascade = ', FOREIGN KEY (domain_id) REFERENCES virtual_domains (id) ON DELETE CASCADE';
foreach ([
    'utf8mb4 without quota_mb' => ['utf8mb4', '', $cascade, 0],
    'latin1 without quota_mb'  => ['latin1', '', $cascade, 0],
    'latin1 with quota_mb'     => ['latin1', ', quota_mb INT NOT NULL DEFAULT 7', $cascade, 7],
    'utf8mb3, no foreign keys' => ['utf8mb3', '', '', 0],
] as $label => [$charset, $more, $fk, $quota]) {
    $start($guide($charset, $more, $fk), $charset);
    $db->run($schema);
    $u = $db->row('SELECT email, password, quota_mb, daily_send_limit, created_at FROM virtual_users');
    eq($u, ['email' => 'jan@example.org', 'password' => '$6$abc', 'quota_mb' => $quota, 'daily_send_limit' => null, 'created_at' => null], "$label: the account stays, the missing columns are there");
    eq($db->count("SELECT COUNT(DISTINCT REPLACE(TABLE_COLLATION, 'utf8mb3_', 'utf8mb4_')) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE'"), 1, "$label: one collation");
    eq($db->column("SELECT DELETE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE()"), $fk === '' ? [] : ['RESTRICT', 'RESTRICT'], "$label: foreign keys refuse to delete a domain with mailboxes");
    $again($label);
}

group('a domain entered twice');
$start($guide('utf8mb4', '', $cascade) . "INSERT INTO virtual_domains (name) VALUES ('EXAMPLE.org'); INSERT INTO virtual_users (domain_id, password, email) VALUES (2, 'x', 'ola@example.org');");
$rows = [];
foreach (ScratchDb::split($schema) as $stmt) {
    $st = $db->admin->query($stmt);
    if ($st->columnCount() > 0) {
        $rows[] = $st->fetchAll(PDO::FETCH_NUM);
    }
    while ($st->nextRowset()) {
    }
    $st->closeCursor();
}
eq($rows, [[['example.org', 1, 1], ['EXAMPLE.org', 2, 1]]], 'the import goes through and lists both entries with the number of their accounts');
$unique = static fn(): int => $db->count("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'virtual_domains' AND COLUMN_NAME = 'name' AND NON_UNIQUE = 0");
eq([$unique(), $db->count('SELECT COUNT(*) FROM virtual_users'), $db->setting('registration_domains')], [0, 2, 'example.org'], '... no unique key yet, nothing deleted, the domain once in registration_domains');
$db->exec('UPDATE virtual_users SET domain_id = 1');
$db->exec('DELETE FROM virtual_domains WHERE id = 2');
$db->run($schema);
eq($unique(), 1, 'after the second entry is gone, the next import adds the unique key');
foreach (["INSERT INTO virtual_domains (name) VALUES ('Example.ORG')" => 1062, 'DELETE FROM virtual_domains WHERE id = 1' => 1451] as $sql => $code) {
    try {
        $db->admin->exec($sql);
        ok(false, "$sql has to be refused");
    } catch (PDOException $e) {
        eq($e->errorInfo[1] ?? 0, $code, "refused: $sql");
    }
}

finish();
