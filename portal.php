<?php
declare(strict_types=1);

require __DIR__ . '/app/web.php';

use App\Portal\PanelEntry;
use App\Portal\PortalController;
use App\Portal\PortalPage;
use App\Support\Http;
use App\Support\SecurityHeaders;
use App\Support\Urls;

SecurityHeaders::send();
try {
    if (Urls::onPanelHost()) {
        PanelEntry::guard();
    }
    if (Http::isPost() && isset($_POST['ajax_action'])) {
        Http::json((new PortalController())->handle((string) $_POST['ajax_action']));
    }
    if (!Http::isPost() && !empty($_SESSION['admin_id']) && Http::get('webmail') !== '1' && Http::get('page') === null && !Urls::panelElsewhere()) {
        header('Location: panel/index.php');
        exit;
    }
    echo (new PortalPage())->html();
} catch (Throwable $e) {
    PortalPage::unavailable($e);
}
