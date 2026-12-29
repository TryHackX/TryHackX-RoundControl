<?php
declare(strict_types=1);

namespace App\Auth;

use Throwable;

final class RoundcubeImapAuthenticator implements ImapAuthenticator
{
    public function authenticate(string $email, string $password): LoginResult
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        if (session_id() !== '') {
            session_id('');
        }

        require_once PROJECT_ROOT . '/program/include/iniset.php';
        $rcmail = \rcmail::get_instance();

        try {
            if ($rcmail->session !== null) {
                $rcmail->kill_session();
            }
        } catch (Throwable $e) {
            error_log('portal: kill_session() before the sign-in failed: ' . $e->getMessage());
        }

        try {
            $rcmail->load_language(\App\I18n\Lang::current());
        } catch (Throwable $e) {
            error_log('portal: setting the Roundcube language failed: ' . $e->getMessage());
        }

        $auth = $rcmail->plugins->exec_hook('authenticate', [
            'host'        => $rcmail->autoselect_host(),
            'user'        => $email,
            'pass'        => $password,
            'valid'       => true,
            'cookiecheck' => true,
        ]);
        if (!empty($auth['abort']) || empty($auth['valid'])) {
            return LoginResult::BadCredentials;
        }

        if (!$rcmail->login($auth['user'], $auth['pass'], $auth['host'], $auth['cookiecheck'])) {
            return match ($rcmail->login_error()) {
                \rcmail::ERROR_STORAGE, \rcmail::ERROR_INVALID_HOST => LoginResult::Unavailable,
                \rcmail::ERROR_RATE_LIMIT => LoginResult::Locked,
                default => LoginResult::BadCredentials,
            };
        }

        $rcmail->session->remove('temp');
        $rcmail->session->regenerate_id(false);
        $rcmail->session->set_auth_cookie();
        $rcmail->log_login();
        $rcmail->plugins->exec_hook('login_after', ['_task' => 'mail']);

        return LoginResult::Ok;
    }
}
