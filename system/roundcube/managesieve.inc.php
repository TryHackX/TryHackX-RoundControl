<?php

// Filters and absence replies in the webmail, carried out by Dovecot (99-roundcontrol-sieve.conf).
// Roundcube reads this file as config/managesieve.inc.php when plugins/managesieve/config.inc.php does not exist.
// The disabled actions are those the server refuses: nothing leaves it on its own but absence replies.
$config['managesieve_host'] = '127.0.0.1:4190';
$config['managesieve_default'] = '';
$config['managesieve_vacation'] = 1;
$config['managesieve_vacation_interval'] = 7;
$config['managesieve_forward'] = 0;
$config['managesieve_raw_editor'] = false;
$config['managesieve_disabled_actions'] = ['redirect', 'copy', 'reject', 'ereject', 'notify'];
