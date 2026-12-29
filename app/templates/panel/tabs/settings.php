<?php
declare(strict_types=1);

use App\Panel\SendLimit;
use App\Panel\Ui;
use App\Support\Html;
use App\Users\Registration;

use function App\I18n\h, App\I18n\html;

/**
 * @var string $csrf
 * @var string $tab
 * @var array<string,mixed> $settings
 * @var string[] $domains
 * @var string[] $openDomains
 */
$cap  = $settings['captcha'];
$kept = h('panel.captcha.kept');
$docs = [
    'recaptcha'    => 'https://www.google.com/recaptcha/admin',
    'recaptcha_v3' => 'https://www.google.com/recaptcha/admin',
    'turnstile'    => 'https://dash.cloudflare.com/?to=/:account/turnstile',
    'hcaptcha'     => 'https://dashboard.hcaptcha.com/sites',
];
?>
<section <?= Ui::tab('settings', $tab) ?>>
    <h2><i class="ri-settings-3-line" aria-hidden="true"></i> <?= h('panel.settings.title') ?></h2>
    <?php include __DIR__ . '/../partials/health_card.php'; ?>
    <form method="POST" data-ajax data-confirm-check="apply_quota_to_all">
        <?= Ui::hidden($csrf, 'settings', 'update_settings') ?>
        <input type="hidden" name="registration_domains_shown" value="1">
        <div class="settings-grid">
            <div class="settings-card">
                <?= Ui::cardHead('ri-user-add-line', 'panel.settings.reg.title') ?>
                <div class="settings-card-body">
                    <p class="card-lead"><?= h('panel.settings.reg.lead') ?></p>
                    <div class="form-group">
                        <span class="label-like" id="reg_mode_label"><?= h('panel.settings.reg.mode') ?></span>
                        <div class="seg" role="radiogroup" aria-labelledby="reg_mode_label" aria-describedby="reg_mode_help">
                            <?php foreach (Registration::MODES as $mode): ?>
                                <input type="radio" class="seg-in" id="reg_mode_<?= $mode ?>" name="registration_mode" value="<?= $mode ?>"<?= $settings['registration_mode'] === $mode ? ' checked' : '' ?>><label for="reg_mode_<?= $mode ?>"><?= h('panel.settings.reg.mode_' . $mode) ?></label>
                            <?php endforeach; ?>
                        </div>
                        <div class="help-text" id="reg_mode_help"><?= html('panel.settings.reg.mode_help') ?></div>
                    </div>
                    <fieldset class="form-group set-list">
                        <legend><?= h('panel.settings.reg.domains') ?></legend>
                        <?php foreach ($domains as $i => $domain): ?>
                            <label class="set-item" for="reg_domain_<?= $i ?>"><input type="checkbox" id="reg_domain_<?= $i ?>" name="registration_domains[]" value="<?= Html::e($domain) ?>"<?= in_array($domain, $openDomains, true) ? ' checked' : '' ?>> <span><?= Html::e($domain) ?></span></label>
                        <?php endforeach; ?>
                        <div class="help-text"><?= h('panel.settings.reg.domains_help') ?></div>
                    </fieldset>
                    <?= Ui::number('registration_max_per_day', 'panel.settings.reg.per_day', $settings['registration_max_per_day'], 0, 100000, 'panel.settings.reg.per_day_help') ?>
                    <div class="form-group">
                        <label for="f_ip_max_accounts"><?= h('panel.settings.reg.per_ip') ?></label>
                        <div class="unit-row">
                            <input type="number" id="f_ip_max_accounts" name="ip_max_accounts" min="1" max="1000" step="1" inputmode="numeric" value="<?= (int) $settings['ip_max_accounts'] ?>">
                            <span class="unit"><?= h('panel.settings.reg.within') ?></span>
                            <input type="number" name="ip_window_hours" min="1" max="8760" step="1" inputmode="numeric" value="<?= (int) $settings['ip_window_hours'] ?>" aria-label="<?= h('panel.settings.reg.window_hours') ?>">
                            <span class="unit"><?= h('panel.settings.reg.hours_short') ?></span>
                        </div>
                    </div>
                    <?= Ui::number('ip_total_limit', 'panel.settings.reg.ip_total', $settings['ip_total_limit'], 1, 100000, 'panel.settings.reg.ip_help') ?>
                    <?= Ui::number('register_min_interval_seconds', 'panel.settings.reg.interval', $settings['register_min_interval_seconds'], 0, 86400, 'panel.settings.reg.interval_help') ?>
                </div>
            </div>

            <div class="settings-card">
                <?= Ui::cardHead('ri-mail-settings-line', 'panel.settings.mail.title') ?>
                <div class="settings-card-body">
                    <p class="card-lead"><?= h('panel.settings.mail.lead') ?></p>
                    <div class="form-group">
                        <label for="set_quota_value"><?= h('panel.settings.quota.label') ?></label>
                        <div class="unit-row">
                            <input type="number" id="set_quota_value" name="mailbox_quota_value" step="0.01" min="0" inputmode="decimal" value="<?= Html::e((string) $settings['mailbox_quota_value']) ?>">
                            <select name="mailbox_quota_unit" aria-label="<?= h('panel.settings.quota.unit') ?>">
                                <?php foreach (['KiB', 'MiB', 'GiB'] as $unit): ?>
                                    <option value="<?= $unit ?>"<?= $settings['mailbox_quota_unit'] === $unit ? ' selected' : '' ?>><?= $unit ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <label class="set-item" for="apply_quota_check"><input type="checkbox" name="apply_quota_to_all" id="apply_quota_check" value="1"> <span><?= h('panel.settings.quota.apply_all') ?></span></label>
                    </div>
                    <?= Ui::number('daily_send_limit', 'panel.settings.send_limit.label', $settings['daily_send_limit'], 0, SendLimit::MAX, 'panel.settings.send_limit.help') ?>
                    <?= Ui::area('reserved_local_parts', 'panel.settings.reserved.label', (string) $settings['reserved_local_parts'], 4, 'panel.settings.reserved.help', ['base' => implode(', ', $settings['reserved_base'])]) ?>
                    <?= Ui::number('deleted_name_hold_days', 'panel.settings.hold.label', $settings['deleted_name_hold_days'], 0, 3650, 'panel.settings.hold.help') ?>
                </div>
            </div>

            <div class="settings-card">
                <?= Ui::cardHead('ri-shield-check-line', 'panel.captcha.title') ?>
                <div class="settings-card-body">
                    <p class="card-lead"><?= h('panel.captcha.lead') ?></p>
                    <?= Ui::toggle('recaptcha_enabled', 'panel.captcha.enabled', (bool) $cap['enabled'], 'panel.captcha.enabled_help') ?>
                    <div class="form-group">
                        <label for="set_captcha_provider"><?= h('panel.captcha.provider') ?></label>
                        <select id="set_captcha_provider" name="captcha_provider" data-captcha-switch>
                            <?php foreach (\App\Security\Captcha::PROVIDERS as $pid => $label): ?>
                                <option value="<?= $pid ?>"<?= $cap['provider'] === $pid ? ' selected' : '' ?>><?= h($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <?php foreach (\App\Security\Captcha::PROVIDERS as $pid => $label):
                        $k = $cap['keys'][$pid]; ?>
                    <div class="captcha-keys" data-captcha-for="<?= $pid ?>"<?= $cap['provider'] === $pid ? '' : ' data-inactive' ?>>
                        <div class="form-group">
                            <label for="set_<?= $pid ?>_site"><?= h('panel.captcha.site_key') ?></label>
                            <input type="text" id="set_<?= $pid ?>_site" name="<?= $pid ?>_site_key" value="<?= Html::e($k['site']) ?>" autocomplete="off" spellcheck="false">
                        </div>
                        <div class="form-group">
                            <label for="set_<?= $pid ?>_secret"><?= h('panel.captcha.secret_key') ?></label>
                            <input type="password" name="<?= $pid ?>_secret_key" value="" id="set_<?= $pid ?>_secret" autocomplete="new-password"
                                   data-placeholder-set="<?= $kept ?>" placeholder="<?= $k['secret_set'] ? $kept : h('panel.captcha.paste_secret') ?>">
                        </div>
                        <?php if ($pid === 'recaptcha_v3'): ?>
                        <div class="form-group">
                            <label for="set_v3_score"><?= h('panel.captcha.min_score') ?></label>
                            <input type="number" id="set_v3_score" name="recaptcha_v3_min_score" min="0" max="1" step="0.01" inputmode="decimal" value="<?= Html::e($cap['min_score']) ?>" aria-describedby="set_v3_score_help">
                            <div class="help-text" id="set_v3_score_help"><?= h('panel.captcha.min_score_help') ?></div>
                        </div>
                        <?php endif; ?>
                        <div class="help-text"><?= strtr(h('panel.captcha.keys_help'), [':link' => '<a href="' . Html::e($docs[$pid]) . '" target="_blank" rel="noopener noreferrer">' . h('panel.captcha.docs.' . $pid) . '</a>']) ?></div>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
        <?= Ui::save('panel.settings.save') ?>
    </form>
    <?php include __DIR__ . '/../partials/texts_card.php'; ?>
    <?php include __DIR__ . '/../partials/lang_card.php'; ?>
    <?php include __DIR__ . '/../partials/retention_card.php'; ?>
</section>
