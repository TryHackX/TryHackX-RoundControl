<?php
declare(strict_types=1);

require __DIR__ . '/lib.php';

const CHECKS = 14;

/** Does the .htaccess refuse this path? Its rules read as Apache reads them in a directory context. */
function refused(string $path, bool $rewrite): bool
{
    static $rules = null, $files = null;
    if ($rules === null) {
        $text = (string) preg_replace('/^\s*#.*$/m', '', repoFile('.htaccess'));
        preg_match_all('/^\s*RewriteRule\s+(\S+)\s+-\s+\[([^\]]+)\]/m', $text, $rules, PREG_SET_ORDER);
        preg_match_all('/<FilesMatch\s+"([^"]+)">(.*?)<\/FilesMatch>/s', $text, $files, PREG_SET_ORDER);
    }
    // a directory with a "RewriteEngine On" of its own does not take over the rules of the one above
    for ($dir = dirname($path); $dir !== '.'; $dir = dirname($dir)) {
        $rewrite = $rewrite && !(is_file(ROOT . "/$dir/.htaccess") && str_contains(repoFile("$dir/.htaccess"), 'RewriteEngine On'));
    }
    foreach ($rewrite ? $rules : [] as [, $pattern, $flags]) {
        $flags = explode(',', $flags);
        if (preg_match('~' . str_replace('~', '\~', $pattern) . '~' . (in_array('NC', $flags, true) ? 'i' : ''), $path) === 1) {
            return in_array('F', $flags, true);
        }
    }
    foreach ($files as [, $pattern, $block]) {
        if (str_contains($block, 'Require all denied') && preg_match('~' . str_replace('~', '\~', $pattern) . '~', basename($path)) === 1) {
            return true;
        }
    }
    return false;
}

$repo = [];
$it = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(new RecursiveDirectoryIterator(ROOT, FilesystemIterator::SKIP_DOTS),
    static fn(SplFileInfo $f): bool => $f->getFilename() !== '.git'));
foreach ($it as $f) {
    $repo[] = substr(str_replace('\\', '/', (string) $f), strlen(ROOT) + 1);
}
$public = array_values(preg_grep('~^(portal\.php|panel/[a-z_]+\.php|assets/(?!.*\.htaccess$).*\.[^/.]+|plugins/custom_auth/custom_auth\.php)$~', $repo));
$hidden = array_values(array_filter(array_diff($repo, $public), static fn(string $f): bool => basename($f) !== '.htaccess'));
$left   = ['.env', '.env.bak', '.env.save', '.env.pre-1.4', 'panel.env', 'sql_backup/dump.sql', '_legacy/index.php', 'backup.sql', 'mailserver.sql.bak', 'config/config.inc.php',
           'config.inc.php.bak', 'portal.php~', 'portal.php.old', 'portal.php.orig', 'portal.php.save', '.portal.php.swp', 'server.key', 'fullchain.pem', 'client.cnf',
           'logs/errors.log', 'errors.log', 'temp/session', 'bin/deluser.sh', 'vendor/autoload.php', 'program/include/iniset.php', '.git/config', 'SQL/mysql.initial.sql',
           'INSTALL.SH', 'Scripts/mailpanel-scan.sh', 'composer.json', 'meta.json', 'panel/.env', 'panel/index.php.bak', 'assets/panel/main.js.orig'];
$noRewrite = ['.env', '.env.bak', 'panel.env', 'install.sh', 'backup.sql', 'x.bak', 'server.key', 'errors.log', 'README.md', '.env.example', 'portal.php~'];
$wrong = static fn(array $paths, bool $expected, callable $asked): string => implode(', ', array_filter($paths, static fn(string $p): bool => $asked($p) !== $expected));

group('.htaccess: what the web server must not hand out');
$asked = static fn(string $p): bool => refused($p, true);
ok(count($hidden) > 80 && count($public) > 10, 'repository files read (' . count($hidden) . ' to hide, ' . count($public) . ' public)');
eq($wrong($hidden, true, $asked), '', 'every repository file outside portal.php, panel/ and assets/ is refused, tests and installers too');
eq($wrong($left, true, $asked), '', 'environment files, copies, dumps, keys, logs and Roundcube\'s own directories are refused');
eq($wrong($public, false, $asked), '', 'the portal, the panel and the assets are served');
eq($wrong(['index.php', 'skins/elastic/styles/styles.min.css', 'program/js/app.min.js', '.well-known/acme-challenge/token', 'favicon.ico'], false, $asked), '', 'Roundcube itself and certificate renewal are served');
eq($wrong($noRewrite, true, static fn(string $p): bool => refused($p, false)), '', 'without mod_rewrite the second list still refuses environment files, scripts, dumps and keys');

group('.htaccess: the same through a real Apache');
$apache  = '/usr/sbin/apache2';
$modules = '/usr/lib/apache2/modules';
if (PHP_OS_FAMILY === 'Windows' || !is_file($apache) || !is_dir($modules) || !function_exists('curl_init')) {
    skip('no Apache here', 8);
    finish(CHECKS);
}
chmod(tmpDir(), 0711);
$www = tmpDir('www');
foreach (array_unique(array_merge($repo, $left, $noRewrite, ['index.php', '.well-known/acme-challenge/token'])) as $p) {
    putFile("$www/$p", basename($p) === '.htaccess' ? repoFile($p) : 'x');
}
runProc(['chmod', '-R', 'a+rX', $www]);

/** Starts Apache on the copy (in a session of its own: at the end it signals its whole process group). */
$start = static function (array $load) use ($apache, $modules, $www): Client {
    $dir  = tmpDir('apache' . count($load));
    $port = freePort();
    $conf = "ServerRoot \"$dir\"\nPidFile \"$dir/pid\"\nErrorLog \"$dir/error.log\"\nListen 127.0.0.1:$port\nServerName localhost\n"
        . (isRoot() ? "User www-data\nGroup www-data\n" : '');
    foreach ($load as $m) {
        $conf .= "LoadModule {$m}_module $modules/mod_$m.so\n";
    }
    putFile("$dir/httpd.conf", $conf . "TypesConfig /etc/mime.types\nDocumentRoot \"$www\"\nDirectoryIndex index.php\n<Directory \"$www\">\nAllowOverride All\nRequire all granted\n</Directory>\n");
    $p = proc_open(['setsid', $apache, '-f', "$dir/httpd.conf", '-DFOREGROUND'], [['file', '/dev/null', 'r'], ['file', "$dir/out", 'w'], ['redirect', 1]], $pipes);
    atExit(static function () use ($p): void {
        proc_terminate($p);
        proc_close($p);
    });
    for ($i = 0; $i < 100 && ($fp = @fsockopen('127.0.0.1', $port)) === false; $i++) {
        usleep(50000);
    }
    if ($fp === false) {
        throw new RuntimeException('Apache did not start: ' . file_get_contents("$dir/out") . @file_get_contents("$dir/error.log"));
    }
    fclose($fp);
    return new Client("http://127.0.0.1:$port");
};
$refuses = static fn(Client $c): callable => static fn(string $path): bool => $c->req('GET', '/' . implode('/', array_map('rawurlencode', explode('/', $path))))['code'] === 403;
$server  = $start(['mpm_prefork', 'authz_core', 'rewrite', 'dir', 'mime', 'headers', 'expires', 'autoindex']);
$asked   = $refuses($server);
eq($wrong($hidden, true, $asked), '', 'every repository file outside portal.php, panel/ and assets/ is refused');
eq($wrong($left, true, $asked), '', 'environment files, copies, dumps, keys, logs and Roundcube\'s own directories are refused');
eq($wrong($public, false, $asked), '', 'the portal, the panel and the assets are served');
eq($wrong(['index.php', '.well-known/acme-challenge/token'], false, $asked), '', 'Roundcube itself and certificate renewal are served');
eq($wrong(array_map(static fn(string $f): string => str_replace('assets/panel/', 'assets/panel/v-0123abcd/', $f), panelScripts()), false, $asked), '', 'the panel\'s script modules under their versioned folder');
$r = $server->req('GET', '/panel');
eq([$r['code'], preg_replace('~^https?://[^/]+~', '', (string) Client::header($r, 'Location')), $server->req('GET', '/panel/')['code']], [301, '/panel/', 200], '/panel and /panel/ open the panel');
$asked = $refuses($start(['mpm_prefork', 'authz_core', 'dir', 'mime']));
eq($wrong($noRewrite, true, $asked), '', 'without mod_rewrite: environment files, scripts, dumps and keys are refused');
eq($wrong(preg_grep('~^app/~', $hidden), true, $asked), '', 'without mod_rewrite: app/ is closed by its own .htaccess');

finish(CHECKS);
