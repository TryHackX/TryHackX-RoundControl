<?php
declare(strict_types=1);

require __DIR__ . '/lib.php';

$sys     = new FakeSystem(tmpDir('system'));
$site    = Demo::serve([], ROOT, $sys->prepend());
$db      = $site->db;
$setting = static fn(string $k): string => (string) $db->setting($k);
$csp     = static fn(): string => (string) Client::header($site->client()->page('/portal.php'), 'Content-Security-Policy');

group('CAPTCHA w ustawieniach — sekret nigdy nie wraca, włączenie bez kluczy odrzucone, CSP tylko dostawcy');
$p    = $site->admin();
$form = ['update_settings' => '1', 'mailbox_quota_value' => '2', 'mailbox_quota_unit' => 'GiB', 'registration_mode' => 'open', 'daily_send_limit' => '40'];
$save = static fn(array $post): array => $p->panel($post);
$r = $save($form + ['recaptcha_enabled' => '1', 'captcha_provider' => 'turnstile', 'turnstile_site_key' => ''])['json'] ?? [];
ok(($r['ok'] ?? true) === false && says($r['error'] ?? '', 'msg.captcha.no_keys') && ($r['values']['recaptcha_enabled'] ?? true) === false,
    'włączenie Turnstile bez kluczy: odmowa z wyjaśnieniem, pole odznaczone');
ok($setting('recaptcha_enabled') === '0' && $setting('captcha_provider') === 'turnstile', '... w bazie CAPTCHA wyłączona, dostawca zapamiętany');
$secret = '0x4AAAAAAA-SECRET-' . bin2hex(random_bytes(4));
$on     = $form + ['recaptcha_enabled' => '1', 'captcha_provider' => 'turnstile', 'turnstile_site_key' => '0x4AAAAAAA-site', 'turnstile_secret_key' => ''];
$r = $save(['turnstile_secret_key' => $secret] + $on);
$j = $r['json'] ?? [];
ok(($j['ok'] ?? false) === true && ($j['values']['recaptcha_enabled'] ?? false) === true && ($j['values']['turnstile_secret_key'] ?? null) === ''
    && ($j['data']['captcha_secret_set']['turnstile'] ?? false) === true, 'Turnstile z kluczami: włączona; sekret w odpowiedzi pusty, tylko "zapisany"');
ok(!str_contains($r['body'], $secret) && $setting('turnstile_secret') === $secret, '... sekret zapisany w bazie, nie ma go w odpowiedzi');
eq($db->count('SELECT COUNT(*) FROM admin_audit_logs WHERE details LIKE ?', ["%$secret%"]), 0, '... nor in the audit log');
$pg = $p->page('/panel/index.php');
ok(!str_contains($pg['body'], $secret) && str_contains($pg['body'], 'value="0x4AAAAAAA-site"'), 'strona panelu: klucz witryny widoczny, sekretu brak');
$r = $save($on)['json'] ?? [];
ok(($r['ok'] ?? false) === true && $setting('turnstile_secret') === $secret, 'puste pole sekretu = zostaw zapisany');
$r = $save(['turnstile_site_key' => 'x"><script>'] + $on)['json'] ?? [];
ok(($r['ok'] ?? true) === false && $setting('turnstile_site_key') === '0x4AAAAAAA-site', 'klucz witryny z HTML: odrzucony, stary zostaje');
$policy = $csp();
ok(str_contains($policy, 'https://challenges.cloudflare.com') && !str_contains($policy, 'google.com') && !str_contains($policy, 'hcaptcha'),
    'portal z Turnstile: CSP dopuszcza tylko Cloudflare (' . $policy . ')');
ok(!preg_match("~script-src[^;]*'unsafe-~", $policy), '... and still no inline scripts');
$an = $site->client();
$pp = $an->page('/portal.php');
ok(str_contains($pp['body'], 'class="cf-turnstile" data-sitekey="0x4AAAAAAA-site"') && !str_contains($pp['body'], 'g-recaptcha')
    && str_contains($pp['body'], 'data-captcha="turnstile"') && str_contains($pp['body'], 'challenges.cloudflare.com/turnstile/v0/api.js'),
    'portal: widżet i skrypt Turnstile, bez reCAPTCHA');

group('CAPTCHA przy logowaniu: bez ważnego tokenu dalej się nie da');
$sys->calls('captcha');
$ask = static fn(array $more = []): array => $an->portal('check_identity', ['email' => 'jan@example.test'] + $more);
$r = $ask();
ok(empty($r['ok']) && says($r['msg'] ?? '', 'portal.err.captcha') && $sys->calls('captcha') === [], 'portal: bez tokenu CAPTCHA odmowa (fail-closed, bez pytania dostawcy)');
$r = $ask(['cf-turnstile-response' => 'token-1']);
ok(empty($r['ok']) && count($sys->calls('captcha')) === 1, 'the provider does not answer: refused');
$sys->state('captcha_answer', ['success' => false, 'error-codes' => ['invalid-input-response']]);
ok(empty($ask(['cf-turnstile-response' => 'token-2'])['ok']), 'the provider says no: refused');
$sys->state('captcha_answer', ['success' => true]);
$sys->calls('captcha');
ok(!empty($ask(['cf-turnstile-response' => 'token-3'])['ok']), 'the provider says yes: on to the password');
$q = $sys->calls('captcha')[0] ?? [];
eq([$q['secret'] ?? '', $q['response'] ?? '', $q['remoteip'] ?? ''], [$secret, 'token-3', '127.0.0.1'], '... asked with the stored secret, this token and the client\'s address');
$sys->state('captcha_answer', ['success' => false, 'error-codes' => ['invalid-input-secret']]);
$ask(['cf-turnstile-response' => 'token-4']);
eq(json_decode($setting('captcha_secret_error'), true)['provider'] ?? '', 'turnstile', 'the provider rejects the secret: remembered for the administrator');

group('CAPTCHA: wyłączenie');
$off = $form + ['captcha_provider' => 'recaptcha'];
$r = $save($off)['json'] ?? [];
ok(($r['ok'] ?? true) === false && ($r['reauth'] ?? false) === true && $setting('recaptcha_enabled') === '1', 'switching it off asks for the administrator\'s password first');
$r = $save($off + ['admin_confirm_password' => Demo::ADMIN_PASSWORD])['json'] ?? [];
ok(($r['ok'] ?? false) === true && $setting('recaptcha_enabled') === '0' && $setting('captcha_provider') === 'recaptcha', 'wyłączenie i powrót do reCAPTCHA v2');
$policy = $csp();
ok(!str_contains($policy, 'cloudflare') && !str_contains($policy, 'google'), 'bez CAPTCHA: CSP bez obcych hostów');

finish();
