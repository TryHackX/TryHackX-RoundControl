<?php
declare(strict_types=1);

return [
    'cli.usage' => 'Polecenia: list, password ADRES (albo: password ADRES -), code-off ADRES, unban IP',
    'cli.last_login' => 'ostatnie logowanie:',
    'cli.never' => 'nigdy',
    'cli.has_code' => 'kod z telefonu',
    'cli.unknown_admin' => ':email nie jest administratorem panelu. Wszystkich pokazuje polecenie list.',
    'cli.new_password' => 'Nowe hasło dla :email',
    'cli.password_set' => 'Hasło :email jest zmienione. Otwarte sesje panelu tego administratora się zakończyły.',
    'cli.code_off' => ':email loguje się teraz bez kodu z telefonu. Włączysz go znowu w zakładce Bezpieczeństwo.',
    'cli.code_was_off' => ':email nie ma włączonego kodu z telefonu.',
    'cli.bad_ip' => ':ip to nie jest adres IP.',
    'cli.portal_free' => 'Portal: :ip może się znowu logować.',
    'cli.portal_clean' => 'Portal: :ip nie był zablokowany.',
    'cli.firewall_free' => 'Fail2Ban: :ip nie jest zablokowany w żadnym jailu.',
    'cli.firewall_failed' => 'Fail2Ban nie odpowiedział. Spróbuj jako root: fail2ban-client unban :ip',

    'audit.cli_password' => 'Nowe hasło administratora :email, ustawione na serwerze',
    'audit.cli_admin_added' => 'Administrator :email dodany na serwerze',
    'audit.cli_code_off' => 'Kod z telefonu administratora :email wyłączony na serwerze',
];
