<?php
declare(strict_types=1);

require __DIR__ . '/../app/web.php';

use App\Security\Csrf;
use App\Support\Http;
use App\Support\SecurityHeaders;
use App\Support\Session;

SecurityHeaders::sendPanel();

if (Http::isPost() && Csrf::check(Http::post('_csrf'))) {
    Session::destroy();
    header('Location: ../portal.php');
    exit;
}

header('Location: index.php');
exit;
