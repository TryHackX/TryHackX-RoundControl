<?php
declare(strict_types=1);

namespace App\Portal;

use App\Auth\AuthFlow;
use App\I18n\Lang;
use App\Security\Captcha;
use App\Security\Csrf;
use App\Settings\Settings;
use App\Support\Database;
use App\Support\Env;
use App\Support\Http;
use App\Support\SecurityHeaders;
use App\Support\Urls;
use App\Support\View;
use App\Users\Registration;
use App\Users\UserRepository;
use Throwable;

use function App\I18n\t;

final class PortalPage
{
    private const TPL = APP_ROOT . '/templates/portal';

    public function html(): string
    {
        $page = (string) Http::get('page', '');
        if ($page === 'profile' && !Urls::onPanelHost()) {
            MailSettings::downloadProfile((string) Http::post('email', ''));
        }
        if ($page === 'rules' && Texts::rules() !== '') {
            SecurityHeaders::send();
            return View::render(self::TPL . '/text.php', ['title' => t('portal.rules.title'), 'text' => Texts::rules()]);
        }
        if ($page === 'settings' && !Urls::onPanelHost()) {
            SecurityHeaders::send();
            return View::render(self::TPL . '/mail_settings.php', ['host' => MailSettings::host(), 'csrf' => Csrf::token()]);
        }

        $flow   = new AuthFlow();
        $code   = Urls::onPanelHost() && $flow->valid('code') ? Screens::code($flow->email()) : '';
        $hidden = Urls::onPanelHost() && Urls::panelHidden();
        $cfg    = $hidden ? [] : Captcha::config();
        SecurityHeaders::send(Captcha::cspHostsIn($cfg));
        $users    = new UserRepository(Database::pdo());
        $provider = Captcha::providerOf($cfg);

        return View::render(self::TPL . '/page.php', [
            'panelOnly' => Urls::onPanelHost(),
            'code'      => $code,
            'signIn'    => $hidden ? Urls::signIn() : '',
            'expired'   => $code === '' && Http::get('expired') === '1',
            'enabled'   => !Urls::onPanelHost() && (new Registration(Database::pdo(), $users))->open(),
            'approval'  => Registration::mode() === 'approval',
            'domains'   => $users->registrationDomains(),
            'oneDomain' => count($users->domains()) === 1 ? $users->domains()[0] : '',
            'rules'     => Texts::rules() !== '',
            'csrf'      => Csrf::token(),
            'captcha'   => Captcha::activeIn($cfg) ? [
                'provider' => $provider,
                'siteKey'  => Captcha::siteKeyOf($cfg),
                'script'   => Captcha::scriptUrlIn($cfg, Lang::current()),
                'class'    => Captcha::widgetClassIn($cfg),
                'size'     => Captcha::WIDGET_SIZE[$provider] ?? null,
                'name'     => t(Captcha::PROVIDERS[$provider]),
            ] : null,
            'pwd'       => [
                'min'   => Settings::int('pwd_min_length'),
                'upper' => Settings::bool('pwd_require_upper'),
                'digit' => Settings::bool('pwd_require_digit'),
                'spec'  => Settings::bool('pwd_require_special'),
                'common' => Settings::bool('pwd_block_common'),
            ],
        ]);
    }

    public static function unavailable(Throwable $e): never
    {
        error_log(sprintf('portal: the page is unavailable: [%s] %s in %s:%d', $e::class, Env::isDev() ? $e->getMessage() : (string) $e->getCode(), $e->getFile(), $e->getLine()));
        if (!headers_sent()) {
            http_response_code(503);
            header('Retry-After: 30');
        }
        if (Http::isPost()) {
            Http::json(['ok' => false, 'msg' => t('portal.err.try_later')]);
        }
        SecurityHeaders::send();
        echo View::render(self::TPL . '/unavailable.php');
        exit;
    }
}
