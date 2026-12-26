<?php
declare(strict_types=1);

namespace App\Portal;

use App\Auth\AuthFlow;
use App\Support\Http;
use App\Support\Urls;

final class PanelEntry
{
    public static function guard(): void
    {
        $token = Http::isPost() ? null : Http::get('enter');
        if ($token !== null) {
            self::go((new PortalController())->enter($token) ?? Urls::signIn(true));
        }
        if (empty($_SESSION['admin_id']) && Urls::panelHidden() && !(new AuthFlow())->valid('code')) {
            self::go(Urls::signIn(Http::isPost()));
        }
    }

    private static function go(string $url): never
    {
        if (Http::isPost() && Http::wantsJson()) {
            Http::json(['ok' => true, 'redirect' => $url]);
        }
        header('Location: ' . $url);
        exit;
    }
}
