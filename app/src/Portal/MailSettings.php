<?php
declare(strict_types=1);

namespace App\Portal;

use App\Security\Csrf;
use App\Support\Http;
use App\Support\Urls;
use App\Users\Accounts;

use function App\I18n\t;

final class MailSettings
{
    public const IMAP_PORT = 993;
    public const SMTP_PORT = 465;
    public const SMTP_ALT  = 587;

    public static function host(): string
    {
        return Urls::mailHost();
    }

    public static function downloadProfile(string $email): never
    {
        $email = Accounts::normalize($email);
        if (!Http::isPost() || !Csrf::check(Http::post('_csrf')) || filter_var($email, FILTER_VALIDATE_EMAIL) === false || strlen($email) > Accounts::MAX_EMAIL) {
            header('Location: portal.php?page=settings');
            exit;
        }
        header('Content-Type: application/x-apple-aspen-config; charset=utf-8');
        header('Content-Disposition: attachment; filename="mail.mobileconfig"');
        header('Cache-Control: no-store');
        echo self::profile($email, self::host());
        exit;
    }

    public static function profile(string $email, string $host): string
    {
        $uuid = static function (string $seed): string {
            $h = strtoupper(hash('sha256', $seed));
            return substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-5' . substr($h, 13, 3) . '-A' . substr($h, 17, 3) . '-' . substr($h, 20, 12);
        };
        $x    = static fn(string $s): string => htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $id   = implode('.', array_reverse(explode('.', $host))) . '.mail';
        $pair = static fn(string $k, string $v): string => "\t\t\t<key>$k</key>\n\t\t\t<string>" . $x($v) . "</string>\n";
        $num  = static fn(string $k, int $v): string => "\t\t\t<key>$k</key>\n\t\t\t<integer>$v</integer>\n";
        $yes  = static fn(string $k): string => "\t\t\t<key>$k</key>\n\t\t\t<true/>\n";

        return '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">' . "\n"
            . "<plist version=\"1.0\">\n<dict>\n\t<key>PayloadContent</key>\n\t<array>\n\t\t<dict>\n"
            . $pair('EmailAccountDescription', $email) . $pair('EmailAccountType', 'EmailTypeIMAP') . $pair('EmailAddress', $email)
            . $pair('IncomingMailServerAuthentication', 'EmailAuthPassword') . $pair('IncomingMailServerHostName', $host)
            . $num('IncomingMailServerPortNumber', self::IMAP_PORT) . $yes('IncomingMailServerUseSSL') . $pair('IncomingMailServerUsername', $email)
            . $pair('OutgoingMailServerAuthentication', 'EmailAuthPassword') . $pair('OutgoingMailServerHostName', $host)
            . $num('OutgoingMailServerPortNumber', self::SMTP_PORT) . $yes('OutgoingMailServerUseSSL') . $pair('OutgoingMailServerUsername', $email)
            . $yes('OutgoingPasswordSameAsIncomingPassword')
            . $pair('PayloadIdentifier', $id . '.account') . $pair('PayloadType', 'com.apple.mail.managed')
            . $pair('PayloadUUID', $uuid('account|' . $email . '|' . $host)) . $num('PayloadVersion', 1)
            . "\t\t</dict>\n\t</array>\n"
            . "\t<key>PayloadDisplayName</key>\n\t<string>" . $x(t('portal.settings.profile_name', ['email' => $email])) . "</string>\n"
            . "\t<key>PayloadIdentifier</key>\n\t<string>" . $x($id) . "</string>\n"
            . "\t<key>PayloadType</key>\n\t<string>Configuration</string>\n"
            . "\t<key>PayloadUUID</key>\n\t<string>" . $uuid('profile|' . $email . '|' . $host) . "</string>\n"
            . "\t<key>PayloadVersion</key>\n\t<integer>1</integer>\n</dict>\n</plist>\n";
    }
}
