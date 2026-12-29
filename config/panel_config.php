<?php

require_once dirname(__DIR__) . '/app/src/Support/Env.php';
\App\Support\Env::load(\App\Support\Env::defaultPath(dirname(__DIR__)));

$panelOptions = [
    'rc_max_recipients'   => ['max_recipients', 0, 100000],
    'rc_sendmail_delay'   => ['sendmail_delay', 0, 86400],
    'rc_login_rate_limit' => ['login_rate_limit', 0, 1000],
    'pwd_min_length'      => ['password_minimum_length', 8, 64],
];

ini_set('mysqlnd.net_read_timeout', '5');
try {
    $panelDb = new PDO(
        (string) \App\Support\Env::get('PANEL_DB_DSN', ''),
        (string) \App\Support\Env::get('PANEL_DB_USER', ''),
        (string) \App\Support\Env::get('PANEL_DB_PASS', ''),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 3]
    );
    foreach ($panelDb->query('SELECT k, v FROM app_settings')->fetchAll(PDO::FETCH_KEY_PAIR) as $panelKey => $panelValue) {
        if (isset($panelOptions[$panelKey]) && is_numeric($panelValue)) {
            [$panelName, $panelMin, $panelMax] = $panelOptions[$panelKey];
            $config[$panelName] = max($panelMin, min($panelMax, (int) $panelValue));
        }
    }
} catch (Throwable $panelError) {
    error_log('mailpanel: Roundcube runs without the panel settings: ' . $panelError->getMessage());
}
ini_restore('mysqlnd.net_read_timeout');
unset($panelDb, $panelOptions, $panelKey, $panelValue, $panelName, $panelMin, $panelMax, $panelError);

$config['identities_level'] = 3;
$config['force_https'] = true;
$config['ip_check'] = false;
