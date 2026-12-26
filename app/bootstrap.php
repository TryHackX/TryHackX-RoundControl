<?php
declare(strict_types=1);

define('APP_VERSION', '1.5.4');
define('APP_ROOT', __DIR__);
define('PROJECT_ROOT', dirname(__DIR__));

spl_autoload_register(static function (string $class): void {
    $prefix = 'App\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $relative = substr($class, strlen($prefix));
    $file     = APP_ROOT . '/src/' . str_replace('\\', '/', $relative) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

require APP_ROOT . '/src/I18n/functions.php';

\App\Support\Env::load(\App\Support\Env::defaultPath(PROJECT_ROOT));

date_default_timezone_set(\App\Support\Env::get('APP_TIMEZONE', 'Europe/Warsaw'));
