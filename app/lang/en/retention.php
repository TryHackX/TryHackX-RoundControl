<?php
declare(strict_types=1);

return [
    'panel.retention.title' => 'Log retention',
    'panel.retention.lead' => 'Old entries disappear on their own, once a day.',
    'panel.retention.label' => 'Keep entries for',
    'panel.retention.opt_90' => '90 days',
    'panel.retention.opt_180' => '180 days (half a year)',
    'panel.retention.opt_365' => '365 days (a year)',
    'panel.retention.opt_730' => '730 days (2 years)',
    'panel.retention.opt_0' => 'logs without a limit',
    'panel.retention.rule_logs' => 'What disappears: registrations, sign-ins to the panel and mailboxes, the change log and the ban history.',
    'panel.retention.rule_accounts' => 'Existing accounts keep their creation date, registration address and last sign-in. The addresses of the first and the previous sign-in disappear.',
    'panel.retention.rule_send' => 'Daily sending counters disappear after this time too, and finished portal bans 30 days after their end.',
    'panel.retention.rule_deleted' => 'The name of a deleted account stays blocked for as long as set in the Mailboxes part.',
    'panel.retention.rule_min' => 'Entries younger than <b>90 days</b> cannot be removed by anyone, even from a hijacked panel: the database guards this.',
    'panel.retention.clean_now' => 'Remove old entries now',
    'panel.retention.cleaning' => 'Removing…',
    'panel.retention.note' => 'Entries older than :days days disappear on their own. Change the time on the Settings tab.',
    'panel.retention.note_never' => 'Entries are kept without a time limit. Change it on the Settings tab.',
    'panel.retention.last' => 'Last time: :date, entries removed: :n',
    'panel.retention.last_none' => 'Nothing has been removed yet.',

    'msg.retention.bad_value' => 'Choose a time from the list.',
    'msg.retention.saved' => 'Retention time saved: :what.',
    'msg.retention.shorter_title' => 'A shorter retention time?',
    'msg.retention.shorter_text' => 'At the next cleanup, within a day, entries older than :days days disappear for good. Today there are: :n.',
    'msg.retention.clean_title' => 'Remove old entries?',
    'msg.retention.clean_text' => 'Entries older than :days days disappear for good. There are now: :n.',
    'msg.retention.cleaned' => 'Entries removed: :total (change log :audit, panel sign-ins :admin, registrations :reg, mailbox sign-ins :user, sending counters :send, blocked names :del, ban history :bans).',

    'audit.retention_set' => 'Log retention time: :what',
    'audit.retention_auto' => 'Old entries removed (over :days days), :total in all: change log :audit, panel sign-ins :admin, registrations :reg, mailbox sign-ins :user, sending counters :send, blocked names :del, ban history :bans',
    'audit.retention_manual' => 'Old entries removed on request (over :days days), :total in all: change log :audit, panel sign-ins :admin, registrations :reg, mailbox sign-ins :user, sending counters :send, blocked names :del, ban history :bans',
];
