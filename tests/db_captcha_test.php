<?php
declare(strict_types=1);

/** Saving CAPTCHA keys: a protection that works is never replaced by one that does not. */

require __DIR__ . '/lib.php';

const ADMIN_PASSWORD = 'Admin-Pass-12345!';

$db = ScratchDb::create();
$db->grants();
$db->administrator('boss@example.test', ADMIN_PASSWORD);
$db->set(['default_language' => 'pl', 'registration_mode' => 'closed']);
bootApp($db->env(['APP_ENV' => 'prod']));
$sys = new FakeSystem(tmpDir('system'));
$sys->install();
asAdmin($db, 'boss@example.test');
$base = ['update_settings' => '1', 'mailbox_quota_value' => '1', 'mailbox_quota_unit' => 'GiB', 'daily_send_limit' => '50', 'registration_mode' => 'closed'];
$now  = static fn(): array => array_map(static fn(string $k): ?string => $db->setting($k), ['recaptcha_enabled' => 'recaptcha_enabled', 'captcha_provider' => 'captcha_provider',
    'turnstile_site_key' => 'turnstile_site_key', 'turnstile_secret' => 'turnstile_secret', 'recaptcha_site_key' => 'recaptcha_site_key', 'recaptcha_secret' => 'recaptcha_secret']);

group('dostawca odrzuca nowy sekret: zostaje poprzedni i ochrona działa');
$db->set(['recaptcha_enabled' => '1', 'captcha_provider' => 'turnstile', 'turnstile_site_key' => 'SITE', 'turnstile_secret' => 'DOBRY']);
$sys->state('captcha_answer', ['success' => false, 'error-codes' => ['invalid-input-secret']]);
$o = panel($base + ['recaptcha_enabled' => '1', 'captcha_provider' => 'turnstile', 'turnstile_site_key' => 'SITE', 'turnstile_secret_key' => 'ZLY']);
eq($db->setting('turnstile_secret'), 'DOBRY', 'poprzedni sekret zostaje');
$r = portal('check_identity', ['email' => 'boss@example.test', 'cf-turnstile-response' => 'tok'], '203.0.113.60');

group('zmiana dostawcy bez kluczy: poprzedni działa dalej');
$db->set(['recaptcha_enabled' => '1', 'captcha_provider' => 'recaptcha', 'recaptcha_site_key' => 'RSITE', 'recaptcha_secret' => 'RSECRET', 'turnstile_site_key' => '', 'turnstile_secret' => '']);
$o = panel($base + ['recaptcha_enabled' => '1', 'captcha_provider' => 'turnstile', 'turnstile_site_key' => '', 'recaptcha_site_key' => 'RSITE']);
eq([$db->setting('recaptcha_enabled'), $db->setting('captcha_provider'), $o->values['captcha_provider'] ?? ''], ['1', 'recaptcha', 'recaptcha'], 'reCAPTCHA dalej dziala, formularz dostaje starego dostawce');

group('wyczyszczony klucz witryny: poprzedni zostaje');
$o = panel($base + ['recaptcha_enabled' => '1', 'captcha_provider' => 'recaptcha', 'recaptcha_site_key' => '']);
eq([$db->setting('recaptcha_enabled'), $db->setting('recaptcha_site_key')], ['1', 'RSITE'], 'stary klucz zostaje');

finish();
