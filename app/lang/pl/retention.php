<?php
declare(strict_types=1);

return [
    'panel.retention.title' => 'Przechowywanie dzienników',
    'panel.retention.lead' => 'Stare wpisy znikają same, raz na dobę.',
    'panel.retention.label' => 'Przechowuj wpisy przez',
    'panel.retention.opt_90' => '90 dni',
    'panel.retention.opt_180' => '180 dni (pół roku)',
    'panel.retention.opt_365' => '365 dni (rok)',
    'panel.retention.opt_730' => '730 dni (2 lata)',
    'panel.retention.opt_0' => 'dzienniki bez limitu',
    'panel.retention.rule_logs' => 'Znikają: rejestracje, logowania do panelu i skrzynek, dziennik zmian i historia blokad.',
    'panel.retention.rule_accounts' => 'Istniejące konta zachowują datę założenia, adres przy rejestracji i ostatnie logowanie. Adresy z pierwszego i poprzedniego logowania znikają.',
    'panel.retention.rule_send' => 'Dzienne liczniki wysyłki też znikają po tym czasie, a zakończone blokady portalu 30 dni po końcu.',
    'panel.retention.rule_deleted' => 'Nazwa usuniętego konta zostaje zablokowana tak długo, jak ustawiono w części Skrzynki.',
    'panel.retention.rule_min' => 'Wpisów młodszych niż <b>90 dni</b> nie usunie nikt, także z przejętego panelu: pilnuje tego baza danych.',
    'panel.retention.clean_now' => 'Usuń stare wpisy teraz',
    'panel.retention.cleaning' => 'Usuwanie…',
    'panel.retention.note' => 'Wpisy starsze niż :days dni znikają same. Czas zmienisz na zakładce Ustawienia.',
    'panel.retention.note_never' => 'Wpisy są przechowywane bez limitu czasu. Zmienisz to na zakładce Ustawienia.',
    'panel.retention.last' => 'Ostatnio: :date, usunięte wpisy: :n',
    'panel.retention.last_none' => 'Jeszcze niczego nie usuwano.',

    'msg.retention.bad_value' => 'Wybierz czas z listy.',
    'msg.retention.saved' => 'Czas przechowywania zapisany: :what.',
    'msg.retention.shorter_title' => 'Krótszy czas przechowywania?',
    'msg.retention.shorter_text' => 'Przy najbliższym sprzątaniu, w ciągu doby, znikną na zawsze wpisy starsze niż :days dni. Dziś jest ich: :n.',
    'msg.retention.clean_title' => 'Usunąć stare wpisy?',
    'msg.retention.clean_text' => 'Wpisy starsze niż :days dni znikną na zawsze. Jest ich teraz: :n.',
    'msg.retention.cleaned' => 'Usunięte wpisy: :total (dziennik zmian :audit, logowania do panelu :admin, rejestracje :reg, logowania do skrzynek :user, liczniki wysyłki :send, blokady nazw :del, historia blokad :bans).',

    'audit.retention_set' => 'Czas przechowywania dzienników: :what',
    'audit.retention_auto' => 'Usunięto stare wpisy (ponad :days dni), razem :total: dziennik zmian :audit, logowania do panelu :admin, rejestracje :reg, logowania do skrzynek :user, liczniki wysyłki :send, blokady nazw :del, historia blokad :bans',
    'audit.retention_manual' => 'Usunięto stare wpisy na polecenie (ponad :days dni), razem :total: dziennik zmian :audit, logowania do panelu :admin, rejestracje :reg, logowania do skrzynek :user, liczniki wysyłki :send, blokady nazw :del, historia blokad :bans',
];
