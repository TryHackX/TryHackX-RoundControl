<?php
declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

use App\Support\Env;
use App\Support\Session;

if (Env::isDev()) {
    ini_set('display_errors', '1');
    error_reporting(E_ALL);
} else {
    ini_set('display_errors', '0');
}

Session::start();

\App\I18n\Lang::init();

if (PHP_SAPI !== 'cli') {
    register_shutdown_function([\App\Admin\LogRetention::class, 'afterResponse']);
}
