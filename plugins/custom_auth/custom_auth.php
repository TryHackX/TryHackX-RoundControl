<?php

class custom_auth extends rcube_plugin
{
    private const PORTAL = '/portal.php?webmail=1';

    public function init()
    {
        $this->add_hook('startup', [$this, 'startup_handler']);
        $this->add_hook('unauthenticated', [$this, 'to_portal']);
        $this->add_hook('logout_after', [$this, 'to_portal']);
    }

    public function startup_handler($args)
    {
        $rcmail = rcmail::get_instance();

        if ($rcmail->user && $rcmail->user->ID) {
            return $args['action'] === 'plugin.password-save' ? $this->check_password($rcmail, $args) : $args;
        }

        if (!empty($rcmail->output->ajax_call) || !empty($_REQUEST['_framed'])) {
            $rcmail->output->command('session_error', self::PORTAL);
            $rcmail->output->send('iframe');
            exit;
        }

        $this->to_portal();
    }

    public function to_portal()
    {
        header('Location: ' . self::PORTAL);
        exit;
    }

    private function check_password(rcmail $rcmail, array $args): array
    {
        try {
            require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
            $lang = substr((string) $rcmail->user->language, 0, 2);
            \App\I18n\Lang::force(in_array($lang, \App\I18n\Lang::enabled(), true) ? $lang : null);
            $problem = \App\Security\Password::problem(
                (string) rcube_utils::get_input_string('_newpasswd', rcube_utils::INPUT_POST, true),
                (string) $rcmail->user->get_username()
            );
        } catch (Throwable $e) {
            rcube::raise_error(['code' => 600, 'message' => 'custom_auth: the password rules were not checked: ' . $e->getMessage()], true, false);
            return $args;
        }
        if ($problem !== null) {
            $rcmail->output->show_message(\App\Security\Password::problemText($problem), 'error');
            $args['action'] = 'plugin.password';
        }
        return $args;
    }
}
