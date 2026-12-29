<?php
declare(strict_types=1);

require __DIR__ . '/../app/web.php';

use App\Admin\AdminGuard;
use App\Panel\PanelController;
use App\Support\Http;
use App\Support\SecurityHeaders;
use App\Support\Urls;

if (Urls::panelElsewhere()) {
    header('Location: ' . (Urls::panelHidden() ? '..' : Urls::panel()) . '/portal.php');
    exit;
}

SecurityHeaders::sendPanel();
AdminGuard::ensure(Http::wantsJson());

(new PanelController())->handle();
