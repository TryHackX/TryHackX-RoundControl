<?php
declare(strict_types=1);

return [
    'cli.usage' => 'Commands: list, password ADDRESS (or: password ADDRESS -), code-off ADDRESS, unban IP',
    'cli.last_login' => 'last sign-in:',
    'cli.never' => 'never',
    'cli.has_code' => 'code from the phone',
    'cli.unknown_admin' => ':email is not an administrator of the panel. The command list shows them all.',
    'cli.new_password' => 'New password for :email',
    'cli.password_set' => 'The password of :email is changed. Every open panel session of this administrator has ended.',
    'cli.code_off' => ':email now signs in without the code from the phone. Turn it on again on the Security tab.',
    'cli.code_was_off' => ':email has no code from the phone.',
    'cli.bad_ip' => ':ip is not an IP address.',
    'cli.portal_free' => 'Portal: :ip can sign in again.',
    'cli.portal_clean' => 'Portal: :ip was not banned.',
    'cli.firewall_free' => 'Fail2Ban: :ip is not banned in any jail.',
    'cli.firewall_failed' => 'Fail2Ban did not answer. Try as root: fail2ban-client unban :ip',

    'audit.cli_password' => 'New password of administrator :email, set on the server',
    'audit.cli_admin_added' => 'Administrator :email added on the server',
    'audit.cli_code_off' => 'Phone code of administrator :email turned off on the server',
];
